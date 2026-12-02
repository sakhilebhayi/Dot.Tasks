<?php

namespace Tests\Feature;

use App\Livewire\Tasks\MyDay;
use App\Livewire\Tasks\TaskDetail;
use App\Livewire\Tasks\TaskTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/**
 * EA-6: what a keyboard or screen-reader user can rely on from the server's side. (Focus, trapping and Escape are
 * browser behaviour: resources/js/dialogs.js, checked in a browser.)
 */
class AccessibilityBehaviourTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_each_page_is_titled_with_its_own_name(): void
    {
        $f = $this->teamFixture();

        $this->actingAs($f->owner)->get('/audit')->assertOk()->assertSee('<title>Audit log · Dot.Tasks</title>', false);
        $this->actingAs($f->owner)->get('/reports')->assertOk()->assertDontSee('<title>Dot.Tasks</title>', false);
    }

    public function test_the_task_panel_is_named_for_its_task_and_says_when_it_has_saved(): void
    {
        $f = $this->teamFixture();

        Livewire::actingAs($f->owner)->test(TaskDetail::class)
            ->call('openTask', $f->task->id)
            ->assertSee('aria-label="Task: Fixture task"', false)
            ->assertSee('data-saved', false)
            ->call('saveField', 'title', 'Renamed')
            ->assertDispatched('panel-saved');
    }

    public function test_sortable_list_headers_say_which_way_they_are_sorted(): void
    {
        $f = $this->teamFixture();

        Livewire::actingAs($f->owner)->test(TaskTable::class, ['taskList' => $f->list])
            ->call('sortOn', 'priority')
            ->assertSee('aria-sort="ascending"', false)
            ->call('sortOn', 'priority')
            ->assertSee('aria-sort="descending"', false);
    }

    public function test_an_account_that_signs_in_through_infodot_has_no_password_or_two_factor_panel(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => 'uuid-9']);

        $this->actingAs($user)->get('/user/profile')->assertOk()
            ->assertSee('managed there')
            ->assertDontSee('Update Password')
            ->assertDontSee('Two Factor Authentication');
    }

    public function test_my_day_names_what_is_missing_in_each_empty_section(): void
    {
        $f = $this->teamFixture();

        $html = Livewire::actingAs($f->owner)->test(MyDay::class)->html();

        $this->assertStringNotContainsString('Nothing here.', $html);
        $this->assertStringContainsString('Nothing is overdue.', $html);
    }

    public function test_every_dialog_the_app_opens_is_one_the_shared_script_manages(): void
    {
        // The script finds dialogs by role and modal flag, and closes them through the veil that sits before them.
        foreach (['task-detail', 'create-task', 'quick-add', 'board-columns', 'find-tasks'] as $view) {
            $source = file_get_contents(resource_path("views/livewire/tasks/{$view}.blade.php"));
            $this->assertStringContainsString('role="dialog" aria-modal="true"', $source, $view);
            $this->assertMatchesRegularExpression('/<div class="veil[^"]*"[^>]*><\/div>\s*<div class="(dialog|sheet)/', $source, $view.' needs its veil right before the dialog');
        }
    }
}
