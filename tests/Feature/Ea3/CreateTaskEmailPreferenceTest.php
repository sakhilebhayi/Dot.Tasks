<?php

namespace Tests\Feature\Ea3;

use App\Livewire\Tasks\CreateTask;
use App\Models\TaskList;
use App\Models\User;
use App\Services\NotificationPreferences;
use App\Services\Notify\NotifyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-3 E-02: creating a task with an assignee honours that person's "assigned" email switch. */
class CreateTaskEmailPreferenceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: User, 2: TaskList} */
    private function fixture(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $member = User::factory()->create();
        $owner->currentTeam->users()->attach($member, ['role' => 'editor']);
        $list = TaskList::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Board']);

        return [$owner, $member, $list];
    }

    public function test_no_assignment_email_when_the_assignee_turned_it_off(): void
    {
        [$owner, $member, $list] = $this->fixture();
        app(NotificationPreferences::class)->set($member, 'assigned', 'email', false);
        $this->mock(NotifyClient::class)->shouldNotReceive('taskAssigned');

        Livewire::actingAs($owner)->test(CreateTask::class, ['taskList' => $list])
            ->set('title', 'Quiet one')->set('assigneeId', $member->id)->call('save')->assertHasNoErrors();

        $this->assertSame(1, $member->notifications()->count(), 'The in-app notice still arrives.');
    }

    public function test_the_assignment_email_goes_by_default(): void
    {
        [$owner, $member, $list] = $this->fixture();
        $this->mock(NotifyClient::class)->shouldReceive('taskAssigned')->once();

        Livewire::actingAs($owner)->test(CreateTask::class, ['taskList' => $list])
            ->set('title', 'Loud one')->set('assigneeId', $member->id)->call('save')->assertHasNoErrors();
    }
}
