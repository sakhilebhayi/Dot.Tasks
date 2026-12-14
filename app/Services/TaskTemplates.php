<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\TaskTemplate;
use App\Models\Team;
use App\Models\User;
use App\Support\OfficialTaskTemplates;
use App\Support\Today;
use Illuminate\Support\Facades\DB;

/** Make a template from a task, make a task from a template, and offer a team some to start from. Callers authorize first. */
class TaskTemplates
{
    public function __construct(private readonly TaskHistory $history) {}

    public function fromTask(Task $task, string $name, User $by): TaskTemplate
    {
        $team = $task->taskList->team;

        return TaskTemplate::create([
            'team_id' => $team->id,
            'created_by' => $by->id,
            'name' => $name,
            'title' => $task->title,
            'description' => $task->description,
            'priority' => $task->priority ?? 'medium',
            'assignee_id' => $task->assignee_id,
            'due_in_days' => $task->due_date && $task->created_at ? max(0, (int) $task->created_at->startOfDay()->diffInDays($task->due_date, false)) : null,
            'estimated_minutes' => $task->estimated_minutes,
            'subtasks' => $task->subtasks->pluck('title')->all(),
            'checklist' => $task->checklistItems->pluck('title')->all(),
            'label_ids' => $task->labels->pluck('id')->all(),
            'recurrence' => $this->recurrenceOf($task),
            'sort_order' => (int) TaskTemplate::where('team_id', $team->id)->max('sort_order') + 1,
        ]);
    }

    public function apply(TaskTemplate $template, TaskList $board, User $by, ?string $title = null): Task
    {
        return DB::transaction(function () use ($template, $board, $by, $title) {
            $team = $board->team;
            $assignee = $template->assignee_id && $team->hasUser(User::find($template->assignee_id) ?? new User) ? $template->assignee_id : null;

            $task = Task::create([
                'task_list_id' => $board->id,
                'creator_id' => $by->id,
                'title' => $title ?: $template->title,
                'description' => $template->description,
                'status' => 'todo',
                'priority' => $template->priority,
                'due_date' => $template->due_in_days === null ? null : Today::date()->addDays($template->due_in_days),
                'estimated_minutes' => $template->estimated_minutes,
                'sort_order' => (int) $board->tasks()->where('status', 'todo')->max('sort_order') + 1,
            ]);

            foreach (array_values($template->subtasks ?? []) as $order => $subtask) {
                Task::create(['task_list_id' => $board->id, 'parent_id' => $task->id, 'creator_id' => $by->id, 'title' => $subtask, 'status' => 'todo', 'priority' => 'medium', 'sort_order' => $order + 1]);
            }

            foreach (array_values($template->checklist ?? []) as $order => $line) {
                $task->checklistItems()->create(['title' => $line, 'sort_order' => $order + 1]);
            }

            $task->labels()->sync($team->labels()->whereIn('id', $template->label_ids ?? [])->pluck('id'));
            if (is_array($template->recurrence) && isset($template->recurrence['kind'], $template->recurrence['every'])) {
                app(RecurrenceEditor::class)->set($task, OfficialTaskTemplates::rule($template->recurrence));
                $task->refresh();
            }

            $this->history->record($task, 'created', 'Made it from the template '.$template->name);

            if ($assignee) {
                app(TaskEditor::class)->assign($task, User::find($assignee), $by);
            }

            return $task;
        });
    }

    /** Adds what the team does not have yet, so asking twice changes nothing. */
    public function addStarters(Team $team, User $by): int
    {
        $have = TaskTemplate::where('team_id', $team->id)->pluck('name');
        $order = (int) TaskTemplate::where('team_id', $team->id)->max('sort_order');
        $added = 0;

        foreach (OfficialTaskTemplates::all() as $official) {
            if (! $official['starter'] || $have->contains($official['name'])) {
                continue;
            }

            TaskTemplate::create($this->valuesOf($official) + ['team_id' => $team->id, 'created_by' => $by->id, 'sort_order' => ++$order]);
            $added++;
        }

        return $added;
    }

    /** An official template as an unsaved one, so it is used exactly as a team's own would be, without copying it. */
    public function official(string $key): ?TaskTemplate
    {
        $official = OfficialTaskTemplates::find($key);

        return $official === null ? null : new TaskTemplate($this->valuesOf($official));
    }

    /**
     * Copy an official template into the team's own, to change it. A name the team already uses gets " (copy)",
     * " (copy 2)" and so on, so nothing the team wrote is touched.
     */
    public function copyOfficial(string $key, Team $team, User $by): ?TaskTemplate
    {
        $official = OfficialTaskTemplates::find($key);
        if ($official === null) {
            return null;
        }

        $taken = TaskTemplate::where('team_id', $team->id)->pluck('name');
        $name = $official['name'];
        for ($n = 1; $taken->contains($name); $n++) {
            $name = mb_substr($official['name'], 0, 100).($n === 1 ? ' (copy)' : ' (copy '.$n.')');
        }

        return TaskTemplate::create(['name' => $name] + $this->valuesOf($official) + [
            'team_id' => $team->id, 'created_by' => $by->id,
            'sort_order' => (int) TaskTemplate::where('team_id', $team->id)->max('sort_order') + 1,
        ]);
    }

    /** @param  array{name: string, title: string, description: string|null, priority: string, due_in_days: int|null, subtasks: list<string>, checklist: list<string>, recurrence: array{kind: string, every: int}|null}  $official */
    private function valuesOf(array $official): array
    {
        return [
            'name' => $official['name'], 'title' => $official['title'], 'description' => $official['description'], 'priority' => $official['priority'],
            'due_in_days' => $official['due_in_days'], 'subtasks' => $official['subtasks'], 'checklist' => $official['checklist'], 'recurrence' => $official['recurrence'],
        ];
    }

    /** The repeat rule of a recurring task, in the shape a template keeps: twelve-monthly reads back as yearly. */
    private function recurrenceOf(Task $task): ?array
    {
        if (! $task->isRecurring() || ! in_array($task->recurrence_type, ['daily', 'weekly', 'monthly'], true)) {
            return null;
        }

        $every = max(1, (int) $task->recurrence_interval);
        if ($task->recurrence_type === 'monthly' && $every % 12 === 0) {
            return ['kind' => 'yearly', 'every' => intdiv($every, 12)];
        }

        return ['kind' => $task->recurrence_type, 'every' => $every];
    }
}
