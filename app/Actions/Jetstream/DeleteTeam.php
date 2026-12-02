<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Services\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesTeams;

class DeleteTeam implements DeletesTeams
{
    /**
     * Delete the given team. Its boards, tasks and attachment rows go through the foreign keys; the files themselves
     * are removed once that has committed (a row can come back from a rollback, a file cannot).
     */
    public function delete(Team $team): void
    {
        // EA-4 (A-04): the record of a company outlives it (the audit rows keep its id and name).
        AuditLog::record($team, 'removed', 'Deleted the team "'.$team->name.'"');

        $team->purge();

        $folder = "task-files/{$team->id}";
        DB::afterCommit(fn () => Storage::disk('local')->deleteDirectory($folder));
    }
}
