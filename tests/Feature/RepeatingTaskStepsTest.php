<?php

namespace Tests\Feature;

use App\Livewire\Tasks\ManageTemplates;
use App\Models\Task;
use App\Services\TaskStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/**
 * T7 F10: the next occurrence of a repeating task comes with the series' subtasks and checklist,
 * open and unticked, so a repeating template keeps its steps after the first round.
 */
class RepeatingTaskStepsTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function finish(Task $task): Task
    {
        app(TaskStatusService::class)->move($task->fresh(), 'done');

        return Task::where('recurrence_source_id', $task->id)->sole();
    }

    public function test_an_official_repeating_template_keeps_its_steps_every_round(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');
        $f = $this->teamFixture();

        Livewire::actingAs($f->editor)->test(ManageTemplates::class)->set('board', (string) $f->list->id)
            ->call('useOfficial', 'weekly-staff-meeting');
        $first = Task::where('title', 'Run the weekly staff meeting')->sole();

        $first->subtasks->first()->update(['status' => 'done', 'completed_at' => now()]);
        $first->checklistItems->first()->update(['done_at' => now(), 'done_by' => $f->editor->id]);

        $second = $this->finish($first);

        $this->assertSame('2026-12-21', $second->due_date->toDateString());
        $this->assertSame(['Send the agenda', 'Run the meeting', 'Share the actions'], $second->subtasks->pluck('title')->all());
        $this->assertSame(['todo'], $second->subtasks->pluck('status')->unique()->values()->all());
        $this->assertTrue($second->subtasks->every(fn (Task $s) => $s->completed_at === null && $s->task_list_id === $f->list->id && $s->recurrence_type === null));
        $this->assertSame($first->checklistItems->pluck('title')->all(), $second->checklistItems->pluck('title')->all());
        $this->assertTrue($second->checklistItems->every(fn ($line) => $line->done_at === null && $line->done_by === null));

        // The round just finished keeps its own steps as they were.
        $this->assertCount(3, $first->fresh()->subtasks);
        $this->assertNotNull($first->fresh()->checklistItems->first()->done_at);

        $third = $this->finish($second);
        $this->assertSame('2026-12-28', $third->due_date->toDateString());
        $this->assertCount(3, $third->subtasks);
        $this->assertCount(2, $third->checklistItems);
        $this->assertSame(3 * 3 + 3, Task::count() - 1, 'three rounds of one task and three steps, beside the fixture task');
    }

    public function test_steps_come_from_the_series_and_skip_removed_steps_and_people_who_left(): void
    {
        $f = $this->teamFixture();
        $series = $f->list->tasks()->create([
            'title' => 'Check the plant', 'status' => 'todo', 'due_date' => '2026-08-10',
            'recurrence_type' => 'weekly', 'recurrence_interval' => 1, 'recurrence_anchor' => 'due_date',
        ]);
        $kept = $f->list->tasks()->create(['parent_id' => $series->id, 'title' => 'Walk the line', 'status' => 'todo', 'priority' => 'high', 'assignee_id' => $f->editor->id, 'sort_order' => 1]);
        $f->list->tasks()->create(['parent_id' => $series->id, 'title' => 'Read the meters', 'status' => 'todo', 'assignee_id' => $f->outsider->id, 'sort_order' => 2]);
        $f->list->tasks()->create(['parent_id' => $series->id, 'title' => 'Old step', 'status' => 'todo', 'sort_order' => 3])->delete();
        $series->checklistItems()->create(['title' => 'Guards in place', 'sort_order' => 1]);

        $second = $this->finish($series);

        $this->assertSame(['Walk the line', 'Read the meters'], $second->subtasks->pluck('title')->all());
        $this->assertSame([$f->editor->id, null], $second->subtasks->pluck('assignee_id')->all());
        $this->assertSame('high', $second->subtasks->first()->priority);

        // A step added to one round stays with that round; the next comes from the series.
        $f->list->tasks()->create(['parent_id' => $second->id, 'title' => 'One-off extra', 'status' => 'todo', 'sort_order' => 9]);
        $kept->update(['title' => 'Walk the whole line']);

        $third = $this->finish($second);
        $this->assertSame(['Walk the whole line', 'Read the meters'], $third->subtasks->pluck('title')->all());
        $this->assertSame(['Guards in place'], $third->checklistItems->pluck('title')->all());
    }

    public function test_a_repeating_task_without_steps_makes_an_occurrence_without_steps(): void
    {
        $f = $this->teamFixture();
        $series = $f->list->tasks()->create([
            'title' => 'Water the plants', 'status' => 'todo', 'due_date' => '2026-08-10',
            'recurrence_type' => 'daily', 'recurrence_interval' => 1, 'recurrence_anchor' => 'due_date',
        ]);

        $next = $this->finish($series);

        $this->assertCount(0, $next->subtasks);
        $this->assertCount(0, $next->checklistItems);
    }
}
