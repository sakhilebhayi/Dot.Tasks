<?php

namespace Tests\Feature;

use App\Livewire\Profile\DeleteUserForm;
use App\Models\AiBreakdownLog;
use App\Models\AuditEvent;
use App\Models\TaskComment;
use App\Models\User;
use App\Services\InboxLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/** EA-1 S-06: self-deletion for InfoDot accounts, a personal data export, AI-log retention and an honest policy. */
class PersonalDataRightsTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_an_account_that_signs_in_through_infodot_confirms_deletion_with_its_email(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['email' => 'nia@example.test']);
        $user->forceFill(['infodot_user_uuid' => 'uuid-1'])->save();

        $this->actingAs($user)->get('/user/profile')->assertOk()->assertSee('type your email address to confirm');

        Livewire::actingAs($user)->test(DeleteUserForm::class)
            ->set('confirmEmail', 'someone@else.test')->call('deleteUser')->assertHasErrors('confirmEmail');
        $this->assertNotNull($user->fresh());

        Livewire::actingAs($user)->test(DeleteUserForm::class)
            ->set('confirmEmail', ' NIA@example.test ')->call('deleteUser')->assertHasNoErrors();
        $this->assertNull($user->fresh());
    }

    public function test_an_account_with_a_local_password_still_confirms_with_it(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(DeleteUserForm::class)
            ->set('confirmEmail', $user->email)->call('deleteUser')->assertHasErrors('password');
        $this->assertNotNull($user->fresh());

        Livewire::actingAs($user)->test(DeleteUserForm::class)->set('password', 'password')->call('deleteUser')->assertHasNoErrors();
        $this->assertNull($user->fresh());
    }

    public function test_wrong_confirmations_are_limited(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['infodot_user_uuid' => 'uuid-2'])->save();
        $form = Livewire::actingAs($user)->test(DeleteUserForm::class);

        for ($i = 0; $i < 5; $i++) {
            $form->set('confirmEmail', 'wrong@example.test')->call('deleteUser');
        }
        $form->set('confirmEmail', $user->email)->call('deleteUser')->assertHasErrors('confirmEmail');

        $this->assertNotNull($user->fresh());
    }

    public function test_the_data_export_holds_only_the_signed_in_persons_data_and_is_audited(): void
    {
        $f = $this->teamFixture();
        $mine = $f->list->tasks()->create(['title' => 'Mine to do', 'status' => 'todo', 'assignee_id' => $f->editor->id]);
        $f->list->tasks()->create(['title' => 'Someone elses', 'status' => 'todo', 'assignee_id' => $f->admin->id]);
        app(InboxLists::class)->for($f->admin, $f->team)->tasks()->create(['title' => 'Admin private', 'status' => 'todo', 'creator_id' => $f->admin->id]);
        TaskComment::create(['task_id' => $mine->id, 'user_id' => $f->editor->id, 'body' => 'My words']);
        TaskComment::create(['task_id' => $mine->id, 'user_id' => $f->admin->id, 'body' => 'Admin words']);

        $response = $this->actingAs($f->editor)->get(route('profile.data-export'))->assertOk();

        $this->assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        $data = $response->json();
        $this->assertSame($f->editor->email, $data['profile']['email']);
        $this->assertSame(['Mine to do'], array_column($data['tasks'], 'title'));
        $this->assertSame(['My words'], array_column($data['comments'], 'body'));
        $this->assertContains(['team' => $f->team->name, 'role' => 'editor', 'personal' => true], $data['memberships']);
        $this->assertStringNotContainsString('Admin', json_encode($data['tasks']).json_encode($data['comments']));
        $this->assertArrayNotHasKey('password', $data['profile']);
        $this->assertTrue(AuditEvent::where('what', 'like', '%downloaded their personal data%')->exists());
    }

    public function test_the_data_export_needs_a_signed_in_person(): void
    {
        $this->get(route('profile.data-export'))->assertRedirect('/login');
    }

    public function test_ai_call_records_are_pruned_after_the_retention_period(): void
    {
        $f = $this->teamFixture();
        Carbon::setTestNow('2026-01-01 09:00:00');
        $old = AiBreakdownLog::create(['task_id' => $f->task->id, 'user_id' => $f->editor->id, 'prompt' => 'old', 'tokens_used' => 1]);
        Carbon::setTestNow('2026-07-01 09:00:00');
        $recent = AiBreakdownLog::create(['task_id' => $f->task->id, 'user_id' => $f->editor->id, 'prompt' => 'recent', 'tokens_used' => 1]);

        $this->artisan('model:prune', ['--model' => [AiBreakdownLog::class]])->assertSuccessful();
        Carbon::setTestNow();

        $this->assertNull($old->fresh(), 'older than 180 days');
        $this->assertNotNull($recent->fresh());
    }

    public function test_the_privacy_policy_names_the_ai_provider_and_drops_the_mock_claim(): void
    {
        $policy = (string) file_get_contents(resource_path('markdown/policy.md'));

        $this->assertStringNotContainsString('mock', $policy);
        $this->assertStringContainsString('Anthropic', $policy);
        $this->assertStringContainsString('section 72', $policy);
        $this->assertStringContainsString('Download my data', $policy);
        $this->assertStringContainsString('180 days', $policy);
    }
}
