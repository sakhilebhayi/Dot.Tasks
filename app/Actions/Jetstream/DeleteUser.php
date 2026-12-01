<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Models\User;
use App\Services\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * Deleting an account removes the person, not the company's work (EA-1, S-01). Boards they made on teams they do not
 * own pass to that team's owner; their own private Inboxes go; their comments stay as "Former member" (the foreign keys
 * clear the author). Teams they own are deleted as before. Each team they belonged to gets an audit row.
 */
class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams) {}

    /**
     * Delete the given user.
     */
    public function delete(User $user): void
    {
        $files = [];

        DB::transaction(function () use ($user, &$files) {
            $files = $this->handOverWork($user);
            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->delete();
        });

        // After the commit: a row can come back from a rollback, and a file cannot.
        Storage::disk('local')->delete($files);
    }

    /**
     * Shared boards go to the team owner and each team is told; private Inboxes are deleted.
     *
     * @return list<string> the files on the deleted Inboxes, removed once the deletion has committed
     */
    protected function handOverWork(User $user): array
    {
        $owned = $user->ownedTeams()->pluck('id')->all();

        DB::table('task_activities')->where('user_id', $user->id)->update(['by_former_member' => true]);

        $inboxes = DB::table('task_lists')->where('owner_id', $user->id)->where('is_inbox', true)->whereNotIn('team_id', $owned)->pluck('id');
        $files = DB::table('task_attachments')
            ->whereIn('task_id', DB::table('tasks')->whereIn('task_list_id', $inboxes)->select('id'))
            ->pluck('path')->all();
        DB::table('task_lists')->whereIn('id', $inboxes)->delete();

        $teams = Team::query()
            ->whereNotIn('id', $owned)
            ->where(fn ($query) => $query
                ->whereIn('id', $user->teams()->pluck('teams.id'))
                ->orWhereIn('id', DB::table('task_lists')->where('owner_id', $user->id)->select('team_id')))
            ->get();

        foreach ($teams as $team) {
            $boards = DB::table('task_lists')->where('team_id', $team->id)->where('owner_id', $user->id)->update(['owner_id' => $team->user_id]);

            AuditLog::record($team, 'member', $boards > 0
                ? "{$user->name}'s account was deleted; {$boards} ".str('board')->plural($boards).' passed to the team owner and their comments were kept'
                : "{$user->name}'s account was deleted; their comments were kept");
        }

        return $files;
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }
}
