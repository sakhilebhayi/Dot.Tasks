<?php

namespace App\Services\InfoDot;

use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Support\Today;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Illuminate\Database\Eloquent\Builder;

/**
 * GET /api/connect/v1/summary in Dot.Tasks (R-81): counts of a business's shared work, for the person the pass names, so
 * another Dot service (Dot.Brains) can say "four tasks are overdue" without reading a single task. Totals only: never a
 * title, a name or a date of any one task. Only for a person in the business; a pass for a platform acting as itself
 * gets nothing, because no connection asks for one.
 */
class TasksSummary implements SummaryProvider
{
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        if (! $pass->isForPerson() || $pass->companyUuid !== $companyUuid) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();

        if ($team === null || $person === null || ! $person->belongsToTeam($team)) {
            return null;
        }

        $today = Today::date();
        $shared = fn (): Builder => Task::query()->forTeamUnscoped($team->id);
        $open = fn (): Builder => $shared()->where('tasks.status', '!=', 'done');

        return [
            'open' => $open()->count(),
            'overdue' => $open()->whereNotNull('tasks.due_date')->whereDate('tasks.due_date', '<', $today)->count(),
            'due_today' => $open()->whereDate('tasks.due_date', $today)->count(),
            'due_in_the_next_7_days' => $open()->whereDate('tasks.due_date', '>', $today)->whereDate('tasks.due_date', '<=', $today->copy()->addDays(7))->count(),
            'open_with_nobody_assigned' => $open()->whereNull('tasks.assignee_id')->count(),
            'open_for_this_person' => $open()->where('tasks.assignee_id', $person->id)->count(),
            'done_in_the_last_30_days' => $shared()->where('tasks.status', 'done')->where('tasks.completed_at', '>=', now()->subDays(30))->count(),
        ];
    }
}
