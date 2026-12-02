<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Renderless;

/**
 * EA-5 (P-03): what the 20-second check asks instead of reloading the whole view. One small query says whether
 * anything on this business's tasks changed (a task added, edited, moved, archived or deleted); only then does the
 * page reload itself. It renders nothing, so asking is cheap even with many people on one board.
 */
trait ReportsBoardStamp
{
    #[Renderless]
    public function boardStamp(): string
    {
        $teamId = auth()->user()?->currentTeam?->id;

        if ($teamId === null) {
            return '';
        }

        $row = DB::table('tasks')
            ->join('task_lists', 'task_lists.id', '=', 'tasks.task_list_id')
            ->where('task_lists.team_id', $teamId)
            ->selectRaw('count(*) as total, max(tasks.updated_at) as changed, max(tasks.deleted_at) as removed')
            ->first();

        return md5(implode('|', [$row->total, $row->changed, $row->removed]));
    }
}
