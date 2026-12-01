<?php

namespace App\Listeners;

use App\Models\Task;
use App\Services\TaskHistory;
use Laravel\Jetstream\Events\TeamMemberRemoved;

/**
 * EA-3 E-03: someone who leaves a team (removed here, or detached by the InfoDot sync) stops holding that team's
 * open tasks, so reminders and rule notices with task titles stop reaching them. Each change goes in the task's
 * history. Finished, archived and deleted tasks keep their record of who did them.
 * Registered by Laravel's listener discovery (app/Listeners), not by hand.
 */
class UnassignDepartedMember
{
    public function __construct(private readonly TaskHistory $history) {}

    public function handle(TeamMemberRemoved $event): void
    {
        $team = $event->team;
        $user = $event->user;

        if ($user->ownsTeam($team)) {
            return; // an owner never leaves their own team
        }

        $tasks = Task::query()
            ->where('assignee_id', $user->id)
            ->where('status', '!=', 'done')
            ->whereHas('taskList', fn ($list) => $list->where('team_id', $team->id))
            ->get();

        foreach ($tasks as $task) {
            $task->update(['assignee_id' => null]);
            $this->history->record($task, 'people', 'Left it unassigned: '.$user->name.' left the team');
        }
    }
}
