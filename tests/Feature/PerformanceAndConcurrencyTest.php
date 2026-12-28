<?php

namespace Tests\Feature;

use App\Events\TaskEscalated;
use App\Livewire\Tasks\EscalationQueue;
use App\Livewire\Tasks\MyDay;
use App\Livewire\Tasks\TaskBoard;
use App\Livewire\Tasks\TaskTable;
use App\Models\Task;
use App\Models\TaskEscalationProposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-5: a board loads what it shows, the live check is one small question, the list sends one option per select, and
 * two people deciding the same escalation decide it once.
 */
class PerformanceAndConcurrencyTest extends TestCase
{
    use CreatesTeamFixtures;
    use KnowsTheDatabase;
    use RefreshDatabase;

    private function fill(object $f, int $count): void
    {
        $column = $f->list->columnFor('todo');
        foreach (range(1, $count) as $i) {
            $f->list->tasks()->create(['title' => "Row {$i}.", 'status' => 'todo', 'status_id' => $column->id, 'sort_order' => $i]);
        }
    }

    public function test_a_long_column_loads_only_the_cards_it_shows_but_reports_the_true_count(): void
    {
        $f = $this->teamFixture();
        $this->fill($f, 250);

        DB::enableQueryLog();
        $board = Livewire::actingAs($f->owner)->test(TaskBoard::class, ['taskList' => $f->list]);
        $loaded = collect(DB::getQueryLog())->filter(fn ($q) => str_contains(self::plainSql($q['query']), 'from "tasks"') && str_contains($q['query'], 'limit 101'));
        DB::disableQueryLog();

        $this->assertCount(4, $loaded, 'one bounded query for each of the four columns, not one for every task on the board');
        $board->assertSee('Show more, 151 left'); // 251 tasks with the fixture's own task, 100 shown
        $this->assertStringContainsString('<span class="count">251</span>', $board->html());
    }

    public function test_cards_count_their_subtasks_in_the_query_without_loading_them(): void
    {
        $f = $this->teamFixture();
        $f->task->subtasks()->create(['task_list_id' => $f->list->id, 'title' => 'a', 'status' => 'done']);
        $f->task->subtasks()->create(['task_list_id' => $f->list->id, 'title' => 'b', 'status' => 'todo']);

        $board = Livewire::actingAs($f->owner)->test(TaskBoard::class, ['taskList' => $f->list]);

        $board->assertSee('1/2 subtasks');
        $loaded = collect($board->instance()->tasksByStatus)->flatten(1)->firstWhere('id', $f->task->id);
        $this->assertFalse($loaded->relationLoaded('subtasks'));
    }

    public function test_the_archived_list_shows_the_newest_and_says_how_many_there_are(): void
    {
        $f = $this->teamFixture();
        $this->fill($f, 205);
        Task::where('task_list_id', $f->list->id)->update(['archived_at' => now()]);

        Livewire::actingAs($f->owner)->test(TaskBoard::class, ['taskList' => $f->list, 'show' => 'archived'])
            ->assertSee('Showing the newest 200 of 206 archived tasks.');
    }

    public function test_the_live_check_is_a_small_question_that_changes_only_when_the_tasks_do(): void
    {
        $f = $this->teamFixture();
        $board = Livewire::actingAs($f->owner)->test(TaskBoard::class, ['taskList' => $f->list]);

        $first = $board->instance()->boardStamp();
        $this->assertSame($first, $board->instance()->boardStamp(), 'nothing changed, so the answer is the same');

        $this->travel(2)->minutes();
        $f->task->update(['title' => 'Changed']);
        $this->assertNotSame($first, $board->instance()->boardStamp());

        $second = $board->instance()->boardStamp();
        $f->list->tasks()->create(['title' => 'New', 'status' => 'todo']);
        $this->assertNotSame($second, $board->instance()->boardStamp());

        $this->assertTrue(method_exists(MyDay::class, 'boardStamp'));
    }

    public function test_the_list_sends_one_option_per_select_and_the_full_lists_once(): void
    {
        $f = $this->teamFixture();
        $this->fill($f, 10);

        $html = Livewire::actingAs($f->owner)->test(TaskTable::class, ['taskList' => $f->list])->html();

        $this->assertSame(3, substr_count($html, '<template data-lazy-options='), 'status, person and priority, written once each');
        $this->assertGreaterThanOrEqual(10, substr_count($html, 'data-lazy="status"'));
        $this->assertSame(1, substr_count($html, '>Review</option>'), 'the other columns are written once, not in every row');
    }

    public function test_two_admins_deciding_the_same_escalation_decide_it_once(): void
    {
        Event::fake();
        $f = $this->teamFixture();
        $task = $f->list->tasks()->create(['title' => 'Late', 'status' => 'todo', 'due_date' => now()->subDays(9)]);
        $proposal = TaskEscalationProposal::create(['task_id' => $task->id, 'status' => 'pending', 'reason' => 'Overdue']);

        $first = Livewire::actingAs($f->owner)->test(EscalationQueue::class);
        $second = Livewire::actingAs($f->owner)->test(EscalationQueue::class);

        $first->call('approve', $proposal->id);
        $second->call('approve', $proposal->id);

        Event::assertDispatchedTimes(TaskEscalated::class, 1);
        $this->assertSame('approved', $proposal->fresh()->status);

        $other = TaskEscalationProposal::create(['task_id' => $task->id, 'status' => 'pending', 'reason' => 'again']);
        $a = Livewire::actingAs($f->owner)->test(EscalationQueue::class)->set('rejectReason', 'No')->call('confirmReject', $other->id);
        $this->assertSame('rejected', $other->fresh()->status);
        $reviewedAt = $other->fresh()->reviewed_at;
        Livewire::actingAs($f->owner)->test(EscalationQueue::class)->set('rejectReason', 'Changed my mind')->call('confirmReject', $other->id);
        $this->assertSame('No', $other->fresh()->rejected_reason, 'a decision already made is not overwritten');
        $this->assertEquals($reviewedAt, $other->fresh()->reviewed_at);
    }
}
