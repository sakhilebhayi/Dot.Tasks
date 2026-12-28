<?php

namespace Tests\Feature\Ea3;

use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Actions\Jetstream\RemoveTeamMember;
use App\Console\Commands\CheckTasksDueSoon;
use App\Models\TaskList;
use App\Models\Team;
use App\Models\User;
use App\Notifications\TaskDueSoonNotification;
use App\Services\Notify\NotifyClient;
use App\Services\TaskRecurrenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/** EA-3 E-03 and E-05: people who leave a team stop holding its tasks; due-soon reminders go once per due date. */
class DepartedMembersTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    /** @return array{0: User, 1: User, 2: TaskList} */
    private function team(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $member = User::factory()->withPersonalTeam()->create();
        $owner->currentTeam->users()->attach($member, ['role' => 'editor']);
        $list = TaskList::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Board']);

        return [$owner, $member, $list];
    }

    public function test_removing_a_member_unassigns_their_open_tasks_and_records_it(): void
    {
        [$owner, $member, $list] = $this->team();
        $open = $list->tasks()->create(['title' => 'Open', 'status' => 'todo', 'assignee_id' => $member->id]);
        $done = $list->tasks()->create(['title' => 'Done', 'status' => 'done', 'assignee_id' => $member->id]);
        $elsewhere = TaskList::create(['team_id' => $member->personalTeam()->id, 'owner_id' => $member->id, 'name' => 'Mine'])
            ->tasks()->create(['title' => 'Their own', 'status' => 'todo', 'assignee_id' => $member->id]);

        $this->actingAs($owner);
        app(RemoveTeamMember::class)->remove($owner, $owner->currentTeam, $member);

        $this->assertNull($open->fresh()->assignee_id);
        $this->assertSame($member->id, $done->fresh()->assignee_id, 'Finished work keeps who did it.');
        $this->assertSame($member->id, $elsewhere->fresh()->assignee_id, 'Other teams are untouched.');
        $this->assertDatabaseHas('task_activities', ['task_id' => $open->id, 'summary' => 'Left it unassigned: '.$member->name.' left the team']);
    }

    public function test_the_infodot_sync_detach_unassigns_too(): void
    {
        [$owner, $member, $list] = $this->team();
        $owner->currentTeam->forceFill(['infodot_team_uuid' => '11111111-1111-4111-8111-111111111111'])->save();
        $open = $list->tasks()->create(['title' => 'Open', 'status' => 'todo', 'assignee_id' => $member->id]);

        (new SyncTeamsFromInfoDot)($member, ['teams' => []]);

        $this->assertFalse($member->fresh()->belongsToTeam($owner->currentTeam));
        $this->assertNull($open->fresh()->assignee_id);
    }

    public function test_due_soon_skips_an_assignee_who_is_no_longer_on_the_team(): void
    {
        Notification::fake();
        [, $member, $list] = $this->team();
        $list->tasks()->create(['title' => 'Due', 'status' => 'todo', 'assignee_id' => $member->id, 'due_date' => now()->addDay()]);
        // Left behind the listener's back (a raw detach), as old data could be.
        DB::table('team_user')->where('user_id', $member->id)->delete();

        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_due_soon_still_reaches_the_team_owner(): void
    {
        Notification::fake();
        [$owner, , $list] = $this->team();
        $list->tasks()->create(['title' => 'Due', 'status' => 'todo', 'assignee_id' => $owner->id, 'due_date' => now()->addDay()]);

        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();

        Notification::assertSentTo($owner, TaskDueSoonNotification::class);
    }

    public function test_a_recurring_task_does_not_hand_the_next_occurrence_to_someone_who_left(): void
    {
        [$owner, $member, $list] = $this->team();
        $task = $list->tasks()->create(['title' => 'Weekly', 'status' => 'done', 'assignee_id' => $member->id, 'due_date' => now(), 'recurrence_type' => 'weekly', 'recurrence_interval' => 1]);
        DB::table('team_user')->where('user_id', $member->id)->delete();

        $next = app(TaskRecurrenceService::class)->spawnNextOccurrence($task->fresh());

        $this->assertNotNull($next);
        $this->assertNull($next->assignee_id);
    }

    public function test_a_recurring_task_keeps_a_member_assignee(): void
    {
        [, $member, $list] = $this->team();
        $task = $list->tasks()->create(['title' => 'Weekly', 'status' => 'done', 'assignee_id' => $member->id, 'due_date' => now(), 'recurrence_type' => 'weekly', 'recurrence_interval' => 1]);

        $this->assertSame($member->id, app(TaskRecurrenceService::class)->spawnNextOccurrence($task->fresh())->assignee_id);
    }

    public function test_due_soon_goes_once_per_due_date_whatever_the_hour(): void
    {
        [, $member, $list] = $this->team();
        $notify = $this->mock(NotifyClient::class);
        $notify->shouldReceive('taskDueSoon')->twice();
        $task = $list->tasks()->create(['title' => 'Due', 'status' => 'todo', 'assignee_id' => $member->id, 'due_date' => now()->addDays(2)]);

        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();
        // The next day's run starts a few seconds early: still the same due date, so nothing new (and nothing dropped).
        $this->travel(23)->hours();
        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();
        $this->assertSame(1, $member->notifications()->count());

        // The date moves: a new reminder for the new date.
        $task->update(['due_date' => now()->addDay()]);
        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();
        $this->assertSame(2, $member->notifications()->count());
        $this->assertSame([$task->fresh()->due_date->toDateString()], $member->notifications()->latest()->limit(1)->get()->map(fn ($n) => $n->data['due_date'])->all());
    }

    public function test_the_due_soon_check_reads_existing_reminders_in_one_query(): void
    {
        [, $member, $list] = $this->team();
        foreach (range(1, 5) as $i) {
            $list->tasks()->create(['title' => "Due {$i}", 'status' => 'todo', 'assignee_id' => $member->id, 'due_date' => now()->addDay()]);
        }
        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();

        DB::enableQueryLog();
        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();
        $reads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains(self::plainSql($q['query']), 'from "notifications"'))->count();

        $this->assertSame(1, $reads);
    }

    public function test_a_legacy_reminder_without_a_due_date_still_counts_for_a_day(): void
    {
        [, $member, $list] = $this->team();
        $task = $list->tasks()->create(['title' => 'Due', 'status' => 'todo', 'assignee_id' => $member->id, 'due_date' => now()->addDay()]);
        $member->notifications()->create([
            'id' => (string) Str::uuid(), 'type' => TaskDueSoonNotification::class,
            'data' => ['task_id' => $task->id, 'title' => 'Task due soon'],
        ]);

        $this->artisan(CheckTasksDueSoon::class)->assertSuccessful();

        $this->assertSame(1, $member->notifications()->count());
    }
}
