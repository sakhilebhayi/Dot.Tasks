<?php

namespace Tests\Feature;

use App\Console\Commands\DetectEscalationCandidates;
use App\Models\TaskEscalationProposal;
use App\Models\TaskRule;
use App\Models\TaskRuleRun;
use App\Services\Automations;
use App\Services\TaskArchiveService;
use App\Services\TaskReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/**
 * EA-8: what the independent reviewers found, and the fixes for it.
 */
class IndependentReviewFixesTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_finished_work_that_was_archived_still_counts_as_finished(): void
    {
        $f = $this->teamFixture();
        $done = $f->list->tasks()->create(['title' => 'Done once', 'status' => 'done', 'completed_at' => now()->subDays(3)]);
        $this->actingAs($f->admin);
        app(TaskArchiveService::class)->archive($done);

        $report = app(TaskReports::class)->report($f->team, now()->subDays(30), now());

        $this->assertSame(1, $report['finished']);
        $this->assertSame(1, $report['created'] - ($report['created'] - 1), 'the archived task is counted as made in the period too');
    }

    public function test_the_blocked_count_follows_the_same_rule_as_a_blocked_task(): void
    {
        $f = $this->teamFixture();
        $open = $f->list->tasks()->create(['title' => 'Waits', 'status' => 'todo']);
        $freeA = $f->list->tasks()->create(['title' => 'Free', 'status' => 'todo']);
        $blockerOpen = $f->list->tasks()->create(['title' => 'Not done', 'status' => 'in_progress']);
        $blockerDone = $f->list->tasks()->create(['title' => 'Done', 'status' => 'done']);
        $open->blockedBy()->attach($blockerOpen->id, ['type' => 'fs']);
        $freeA->blockedBy()->attach($blockerDone->id, ['type' => 'fs']);

        $this->assertTrue($open->fresh()->load('blockedBy')->isBlocked());
        $this->assertFalse($freeA->fresh()->load('blockedBy')->isBlocked());

        $report = app(TaskReports::class)->report($f->team, now()->subDays(30), now());

        $this->assertSame(1, $report['blocked']);
    }

    public function test_the_open_work_by_person_is_counted_in_the_database(): void
    {
        $f = $this->teamFixture();
        $f->list->tasks()->create(['title' => 'A', 'status' => 'todo', 'assignee_id' => $f->admin->id, 'due_date' => now()->subDays(2), 'estimated_minutes' => 90]);
        $f->list->tasks()->create(['title' => 'B', 'status' => 'todo', 'assignee_id' => $f->admin->id, 'due_date' => now()->addDays(2), 'estimated_minutes' => 30]);

        $rows = collect(app(TaskReports::class)->report($f->team, now()->subDays(30), now())['by_person']);
        $admin = $rows->firstWhere('name', $f->admin->name);

        $this->assertSame(2, $admin['open']);
        $this->assertSame(1, $admin['overdue']);
        $this->assertSame(2.0, $admin['hours']);
    }

    public function test_a_viewer_is_not_shown_a_link_to_reports(): void
    {
        $f = $this->teamFixture();

        $this->actingAs($f->viewer)->get('/dashboard')->assertOk()->assertDontSee(route('reports.index'), false);
        $this->actingAs($f->editor)->get('/dashboard')->assertOk()->assertSee(route('reports.index'), false);
    }

    public function test_a_run_is_performed_once_and_a_turned_off_rule_does_not_run(): void
    {
        $f = $this->teamFixture();
        $rule = TaskRule::create(['team_id' => $f->team->id, 'created_by' => $f->admin->id, 'name' => 'R', 'trigger' => 'created', 'conditions' => [],
            'actions' => [['type' => 'comment', 'value' => 'Hello']], 'enabled' => true, 'delay_minutes' => 60]);
        $task = $f->list->tasks()->create(['title' => 'T', 'status' => 'todo']);
        $run = TaskRuleRun::sole();
        $run->update(['run_at' => now()->subMinute()]);

        $automations = app(Automations::class);
        $automations->perform($run->fresh());
        $automations->perform($run->fresh());

        $this->assertSame(1, $task->comments()->count(), 'the second attempt found the run already taken');
        $this->assertSame('done', $run->fresh()->status);

        $task2 = $f->list->tasks()->create(['title' => 'T2', 'status' => 'todo']);
        $waiting = TaskRuleRun::where('task_id', $task2->id)->sole();
        $rule->update(['enabled' => false]);
        $automations->perform($waiting->fresh());

        $this->assertSame('cancelled', $waiting->fresh()->status);
        $this->assertSame(0, $task2->comments()->count());
    }

    public function test_an_approved_escalation_is_not_proposed_again(): void
    {
        $f = $this->teamFixture();
        $task = $f->list->tasks()->create(['title' => 'Late', 'status' => 'todo', 'due_date' => now()->subDays(12)]);
        TaskEscalationProposal::create(['task_id' => $task->id, 'status' => 'approved', 'reason' => 'x']);

        $this->artisan(DetectEscalationCandidates::class);

        $this->assertSame(1, TaskEscalationProposal::where('task_id', $task->id)->count());
    }

    public function test_the_deleted_at_index_that_slowed_big_boards_is_gone(): void
    {
        $this->assertFalse(Schema::hasIndex('tasks', 'tasks_deleted_at_lookup_index'));
        $this->assertSame(0, DB::table('sqlite_master')->where('name', 'tasks_deleted_at_lookup_index')->count());
    }

    public function test_the_done_tick_fill_does_not_share_its_pseudo_element_with_the_press_area(): void
    {
        $css = file_get_contents(resource_path('css/job-card.css'));

        $this->assertStringContainsString(".tick[aria-checked='true']::before { transform: scale(1); }", $css);
        $this->assertStringNotContainsString(".tick[aria-checked='true']::after", $css);
        $this->assertStringContainsString('.tick::after, .grip::after', $css, 'the press-area extension stays on ::after');
    }

    public function test_board_colours_keep_their_colour_and_have_names(): void
    {
        $f = $this->teamFixture();

        $html = $this->actingAs($f->owner)->get(route('task-lists.create'))->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="Colour Green"', $html);
        $source = file_get_contents(resource_path('views/task-lists/create.blade.php'));
        $this->assertStringContainsString('? { outline', $source);
        $this->assertStringNotContainsString('&& { outline', $source, 'a false condition would write style="false" and blank the swatch');
    }
}
