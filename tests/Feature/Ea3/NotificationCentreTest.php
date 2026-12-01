<?php

namespace Tests\Feature\Ea3;

use App\Livewire\NotificationBell;
use App\Livewire\Tasks\TaskDetail;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-3 E-12 and E-13: the notification centre marks read, refreshes, opens the task, and forgets old rows. */
class NotificationCentreTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: TaskList, 2: Task} */
    private function withNotifications(int $count = 2): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $list = TaskList::create(['team_id' => $user->currentTeam->id, 'owner_id' => $user->id, 'name' => 'Board']);
        $task = $list->tasks()->create(['title' => 'The task', 'status' => 'todo']);
        foreach (range(1, $count) as $i) {
            $user->notify(new TaskAssignedNotification($task));
        }

        return [$user, $list, $task];
    }

    public function test_the_full_page_marks_one_read_and_all_read(): void
    {
        [$user] = $this->withNotifications(3);
        $first = $user->notifications()->first();

        $this->actingAs($user)->get(route('notifications.index'))->assertOk()->assertSee('Mark all read')->assertSee('Mark read');

        $this->post(route('notifications.read', $first->id))->assertRedirect();
        $this->assertNotNull($first->fresh()->read_at);
        $this->assertSame(2, $user->unreadNotifications()->count());

        $this->post(route('notifications.read-all'))->assertRedirect();
        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->get(route('notifications.index'))->assertDontSee('Mark all read');
    }

    public function test_nobody_can_touch_someone_elses_notification(): void
    {
        [$user] = $this->withNotifications(1);
        $other = User::factory()->withPersonalTeam()->create();
        $id = $user->notifications()->value('id');

        $this->actingAs($other)->post(route('notifications.read', $id))->assertNotFound();
        $this->actingAs($other)->get(route('notifications.open', $id))->assertNotFound();
        $this->assertNull($user->notifications()->first()->read_at);
    }

    public function test_opening_a_notification_marks_it_read_and_goes_to_the_task(): void
    {
        [$user, $list, $task] = $this->withNotifications(1);
        $n = $user->notifications()->first();

        $this->assertSame(route('task-lists.show', ['taskList' => $list, 'task' => $task->id]), $n->data['url']);
        $this->actingAs($user)->get(route('notifications.open', $n->id))
            ->assertRedirect(route('task-lists.show', ['taskList' => $list, 'task' => $task->id]));
        $this->assertNotNull($n->fresh()->read_at);
    }

    public function test_the_task_link_opens_the_task_panel_and_ignores_a_task_one_cannot_see(): void
    {
        [$user, , $task] = $this->withNotifications(1);
        $stranger = User::factory()->withPersonalTeam()->create();

        Livewire::withQueryParams(['task' => (string) $task->id])->actingAs($user)->test(TaskDetail::class)
            ->assertSet('task.id', $task->id);

        Livewire::withQueryParams(['task' => (string) $task->id])->actingAs($stranger)->test(TaskDetail::class)
            ->assertSet('task', null);
        Livewire::withQueryParams(['task' => 'abc'])->actingAs($user)->test(TaskDetail::class)->assertSet('task', null);
    }

    public function test_the_refresh_event_no_longer_marks_everything_read(): void
    {
        [$user] = $this->withNotifications(2);

        Livewire::actingAs($user)->test(NotificationBell::class)
            ->dispatch('notifications-refresh')
            ->assertSeeHtml('wire:poll.60s.visible');

        $this->assertSame(2, $user->unreadNotifications()->count());
    }

    public function test_the_badge_follows_new_notifications_on_refresh(): void
    {
        [$user, , $task] = $this->withNotifications(1);
        $bell = Livewire::actingAs($user)->test(NotificationBell::class)->assertSee('Notifications, 1 unread', false);

        $user->notify(new TaskAssignedNotification($task));

        $bell->call('refreshCount')->assertSee('Notifications, 2 unread', false);
    }

    public function test_old_notifications_are_pruned_by_age_and_read_state(): void
    {
        $user = User::factory()->create();
        $make = function (int $daysOld, bool $read) use ($user): string {
            $id = (string) Str::uuid();
            DatabaseNotification::forceCreate([
                'id' => $id, 'type' => TaskAssignedNotification::class, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                'data' => ['title' => 'x'], 'read_at' => $read ? now()->subDays($daysOld) : null,
                'created_at' => now()->subDays($daysOld), 'updated_at' => now()->subDays($daysOld),
            ]);

            return $id;
        };
        $readOld = $make(91, true);
        $readRecent = $make(89, true);
        $unreadOld = $make(181, false);
        $unreadMid = $make(120, false);

        $this->artisan('tasks:prune-notifications', ['--dry-run' => true])->expectsOutputToContain('2 notification(s) would be deleted')->assertSuccessful();
        $this->assertSame(4, DatabaseNotification::count());

        $this->artisan('tasks:prune-notifications')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$readRecent, $unreadMid], DatabaseNotification::pluck('id')->all());
        $this->assertNotContains($readOld, DatabaseNotification::pluck('id')->all());
        $this->assertNotContains($unreadOld, DatabaseNotification::pluck('id')->all());
    }
}
