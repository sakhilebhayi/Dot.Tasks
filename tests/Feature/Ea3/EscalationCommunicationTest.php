<?php

namespace Tests\Feature\Ea3;

use App\Livewire\NotificationSettings;
use App\Livewire\Tasks\EscalationQueue;
use App\Models\TaskEscalationProposal;
use App\Models\TaskList;
use App\Models\User;
use App\Services\NotificationPreferences;
use App\Services\Notify\NotifyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-3 F-01, E-04, E-06, E-09: the escalation queue says when it is paused and emails only members who want it. */
class EscalationCommunicationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: User, 2: TaskEscalationProposal} */
    private function proposalFor(bool $assigneeOnTeam = true): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $assignee = User::factory()->create();
        if ($assigneeOnTeam) {
            $owner->currentTeam->users()->attach($assignee, ['role' => 'editor']);
        }
        $list = TaskList::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Board']);
        $task = $list->tasks()->create(['title' => 'Very overdue', 'status' => 'todo', 'due_date' => now()->subDays(8), 'assignee_id' => $assignee->id]);
        $proposal = TaskEscalationProposal::create(['task_id' => $task->id, 'status' => 'pending', 'reason' => 'Overdue by 8 days.']);

        return [$owner, $assignee, $proposal];
    }

    public function test_the_queue_says_suggestions_are_paused_under_the_cron_order(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();

        config(['dot_cron.essential_only' => true]);
        Livewire::actingAs($owner)->test(EscalationQueue::class)->assertSee('Automatic escalation suggestions are paused');

        config(['dot_cron.essential_only' => false]);
        Livewire::actingAs($owner)->test(EscalationQueue::class)->assertDontSee('Automatic escalation suggestions are paused');
    }

    public function test_the_escalation_email_goes_to_a_member_assignee(): void
    {
        [$owner, $assignee, $proposal] = $this->proposalFor();
        $this->mock(NotifyClient::class)->shouldReceive('taskEscalated')->once()->withArgs(fn ($task, $p, $to) => $to->is($assignee));

        Livewire::actingAs($owner)->test(EscalationQueue::class)->call('approve', $proposal->id);
    }

    public function test_no_escalation_email_to_someone_who_left_the_team(): void
    {
        [$owner, , $proposal] = $this->proposalFor(assigneeOnTeam: false);
        $this->mock(NotifyClient::class)->shouldNotReceive('taskEscalated');

        Livewire::actingAs($owner)->test(EscalationQueue::class)->call('approve', $proposal->id);
        $this->assertSame('approved', $proposal->fresh()->status);
    }

    public function test_the_escalation_email_respects_the_new_preference(): void
    {
        [$owner, $assignee, $proposal] = $this->proposalFor();
        $prefs = app(NotificationPreferences::class);
        $this->assertTrue($prefs->wants($assignee, 'escalated', 'email'), 'On by default.');

        Livewire::actingAs($assignee)->test(NotificationSettings::class)
            ->assertSee('A task of mine is escalated')
            ->call('toggle', 'escalated', 'email');
        $this->assertFalse($prefs->wants($assignee->fresh(), 'escalated', 'email'));

        $this->mock(NotifyClient::class)->shouldNotReceive('taskEscalated');
        Livewire::actingAs($owner)->test(EscalationQueue::class)->call('approve', $proposal->id);
    }

    public function test_the_escalated_preference_has_no_in_app_switch(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(NotificationSettings::class)->call('toggle', 'escalated', 'app')->assertStatus(422);
    }
}
