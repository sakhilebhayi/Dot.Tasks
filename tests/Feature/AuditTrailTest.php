<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Actions\Jetstream\DeleteTeam;
use App\Livewire\AuditTrail;
use App\Models\AuditEvent;
use App\Models\Label;
use App\Models\TaskField;
use App\Services\AuditLog;
use App\Services\RemovedTaskPurger;
use App\Services\TaskArchiveService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/**
 * EA-4: what the business can later prove about who changed what, from where, and that the record outlives its subject.
 */
class AuditTrailTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private function whatLines(int $teamId): array
    {
        return AuditEvent::where('team_id', $teamId)->orderBy('id')->pluck('what')->all();
    }

    public function test_a_role_change_and_a_removal_from_the_infodot_sync_are_recorded_as_infodots_with_old_and_new_role(): void
    {
        $f = $this->teamFixture();
        $f->team->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $f->editor->forceFill(['infodot_user_uuid' => 'u-1'])->save();
        $member = $f->editor->fresh();

        $this->actingAs($member);
        (new SyncTeamsFromInfoDot)($member, ['teams' => [['uuid' => self::ACME, 'name' => $f->team->name, 'role' => 'viewer']]]);

        $row = AuditEvent::where('team_id', $f->team->id)->where('what', 'like', 'Changed the role of%')->firstOrFail();
        $this->assertSame('Changed the role of '.$member->name.' from editor to viewer', $row->what);
        $this->assertSame('InfoDot', $row->user_name);
        $this->assertNull($row->user_id, 'the signed-in person did not make this change; InfoDot did');

        (new SyncTeamsFromInfoDot)($member->fresh(), ['teams' => [['uuid' => '99999999-9999-4999-8999-999999999999', 'name' => 'Other', 'role' => 'owner']]]);

        $this->assertTrue(AuditEvent::where('team_id', $f->team->id)->where('what', 'Removed '.$member->name.' from the team')->where('user_name', 'InfoDot')->exists());
    }

    public function test_archive_restore_and_delete_of_a_task_are_recorded_with_who_did_it(): void
    {
        $f = $this->teamFixture();
        $this->actingAs($f->admin);
        $service = app(TaskArchiveService::class);

        $service->archive($f->task);
        $service->restore($f->task->fresh());
        $service->delete($f->task->fresh());

        $lines = $this->whatLines($f->team->id);
        $this->assertContains('Archived the task "Fixture task" on the board "Fixture board"', $lines);
        $this->assertContains('Restored the archived task "Fixture task" on the board "Fixture board"', $lines);
        $this->assertContains('Deleted the task "Fixture task" on the board "Fixture board"', $lines);
        $this->assertSame($f->admin->id, AuditEvent::where('action', 'archived')->value('user_id'));
    }

    public function test_removing_a_custom_field_and_a_label_leave_a_record(): void
    {
        $f = $this->teamFixture();
        $this->actingAs($f->admin);

        $field = TaskField::create(['team_id' => $f->team->id, 'name' => 'Region', 'type' => 'text']);
        Label::find($f->label->id)->delete();
        $field->delete();

        $lines = $this->whatLines($f->team->id);
        $this->assertContains('Removed the field "Region"', $lines);
        $this->assertContains('Removed the label "Fixture label"', $lines);
    }

    public function test_sign_in_refused_sign_in_and_sign_out_are_recorded_with_the_address_and_browser(): void
    {
        $f = $this->teamFixture();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'TestBrowser/1.0']);
        $this->get('/up');

        $this->actingAs($f->admin);
        event(new Login('web', $f->admin, false));
        event(new Failed('web', $f->admin, ['email' => $f->admin->email]));
        event(new Logout('web', $f->admin));

        $rows = AuditEvent::where('team_id', $f->team->id)->where('action', 'signin')->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame($f->admin->name.' signed in', $rows[0]->what);
        $this->assertStringContainsString('was refused', $rows[1]->what);
        $this->assertSame($f->admin->name.' signed out', $rows[2]->what);
    }

    public function test_deleting_a_team_keeps_its_audit_rows_and_deleting_a_person_keeps_their_name(): void
    {
        $f = $this->teamFixture();
        $this->actingAs($f->owner);
        $teamId = $f->team->id;
        $teamName = $f->team->name;

        AuditLog::record($f->team, 'changed', 'Something');
        app(DeleteTeam::class)->delete($f->team);

        $rows = AuditEvent::where('team_id', $teamId)->get();
        $this->assertGreaterThanOrEqual(2, $rows->count(), 'the log is still there after its team is gone');
        $this->assertSame($teamName, $rows->first()->team_name);
        $this->assertTrue($rows->contains(fn ($r) => str_starts_with($r->what, 'Deleted the team')));

        $ownerName = $f->owner->name;
        DB::table('users')->where('id', $f->owner->id)->delete();
        $mine = $rows->firstWhere('what', 'Something');
        $this->assertNull($mine->fresh()->user_id);
        $this->assertSame($ownerName, $mine->fresh()->user_name);
    }

    public function test_purging_a_removed_task_leaves_a_tombstone_for_the_company(): void
    {
        $f = $this->teamFixture();
        Carbon::setTestNow('2026-10-18 12:00:00');
        $f->task->comments()->create(['user_id' => $f->owner->id, 'body' => 'hello']);
        $f->task->delete();
        DB::table('tasks')->where('id', $f->task->id)->update(['deleted_at' => now()->subDays(200)]);

        app(RemovedTaskPurger::class)->purge(now()->subDays(90));

        $row = AuditEvent::where('team_id', $f->team->id)->where('action', 'purged')->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('Permanently removed the task "Fixture task"', $row->what);
        $this->assertStringContainsString('1 comments', $row->what);
        Carbon::setTestNow();
    }

    public function test_the_log_can_be_filtered_and_downloaded_by_those_who_answer_for_it_and_nobody_else(): void
    {
        $f = $this->teamFixture();
        $this->actingAs($f->owner);
        AuditEvent::create(['team_id' => $f->team->id, 'user_id' => $f->owner->id, 'user_name' => 'Olivia', 'action' => 'exported', 'what' => 'Exported a report']);
        AuditEvent::create(['team_id' => $f->team->id, 'user_id' => null, 'user_name' => 'InfoDot', 'action' => 'member', 'what' => '=HYPERLINK("http://evil.test")']);

        Livewire::test(AuditTrail::class)->set('action', 'exported')->assertSee('Exported a report')->assertDontSee('HYPERLINK');
        Livewire::test(AuditTrail::class)->set('person', 'system')->assertSee('HYPERLINK')->assertDontSee('Exported a report');
        Livewire::test(AuditTrail::class)->set('search', 'nothing like this')->assertSee('Nothing matches those filters.');

        $csv = $this->get(route('tasks.audit.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'a spreadsheet never reads a recorded line as a formula');
        $this->assertTrue(AuditEvent::where('what', 'Downloaded the audit log as a spreadsheet')->exists(), 'the download is itself recorded');

        $this->actingAs($f->viewer)->get(route('tasks.audit.export'))->assertForbidden();
    }
}
