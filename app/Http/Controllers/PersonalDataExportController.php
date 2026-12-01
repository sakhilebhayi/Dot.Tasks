<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\Team;
use App\Services\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Download my data" (EA-1, S-06; POPIA s23): what this app holds about the signed-in person, as JSON. Their profile,
 * the teams they are in and their role, the tasks they made or hold in those teams (never someone else's Inbox), their
 * own comments and their notification choices. Nothing about anyone else. Each download is written to the audit log.
 */
class PersonalDataExportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $teams = $user->allTeams();
        $teamIds = $teams->pluck('id')->all();

        $tasks = Task::query()
            ->where(fn ($query) => $query->where('creator_id', $user->id)->orWhere('assignee_id', $user->id))
            ->whereHas('taskList', fn ($list) => $list->whereIn('team_id', $teamIds)
                ->where(fn ($mine) => $mine->where('is_inbox', false)->orWhere('owner_id', $user->id)))
            ->with('taskList:id,team_id,name,is_inbox')
            ->orderBy('id')
            ->get();

        $comments = TaskComment::where('user_id', $user->id)->orderBy('id')->get(['id', 'task_id', 'parent_id', 'body', 'internal', 'created_at']);

        if ($user->currentTeam) {
            AuditLog::record($user->currentTeam, 'exported', $user->name.' downloaded their personal data');
        }

        return response()->json([
            'exported_at' => now()->toIso8601String(),
            'profile' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'signs_in_through_infodot' => filled($user->infodot_user_uuid),
                'two_factor_enabled' => filled($user->two_factor_confirmed_at),
            ],
            'notification_settings' => $user->notification_settings ?? [],
            'memberships' => $teams->map(fn (Team $team) => [
                'team' => $team->name,
                'role' => $user->ownsTeam($team) ? 'owner' : $user->teamRole($team)?->key,
                'personal' => (bool) $team->personal_team,
            ])->values(),
            'tasks' => $tasks->map(fn (Task $task) => [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'status' => $task->status,
                'priority' => $task->priority,
                'due_date' => $task->due_date?->toDateString(),
                'board' => $task->taskList?->is_inbox ? 'Inbox' : $task->taskList?->name,
                'team' => $teams->firstWhere('id', $task->taskList?->team_id)?->name,
                'you_created_it' => $task->creator_id === $user->id,
                'assigned_to_you' => $task->assignee_id === $user->id,
                'created_at' => $task->created_at?->toIso8601String(),
            ])->values(),
            'comments' => $comments->map(fn (TaskComment $comment) => [
                'id' => $comment->id,
                'task_id' => $comment->task_id,
                'reply_to' => $comment->parent_id,
                'body' => $comment->body,
                'internal' => $comment->internal,
                'created_at' => $comment->created_at?->toIso8601String(),
            ])->values(),
        ], 200, [
            'Content-Disposition' => 'attachment; filename="dot-tasks-my-data-'.now()->toDateString().'.json"',
            'Cache-Control' => 'no-store, private',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
