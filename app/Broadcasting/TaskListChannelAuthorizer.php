<?php

namespace App\Broadcasting;

use App\Models\TaskList;
use App\Models\User;

/**
 * Authorization for the 'task-list.{taskListId}' private channel, factored
 * out of routes/channels.php so it can be unit tested directly -- the
 * "null" broadcast driver (what this app's tests force via phpunit.xml)
 * never actually invokes a channel's callback via the /broadcasting/auth
 * HTTP endpoint, so that endpoint can't be used to verify this logic.
 *
 * Asks TaskListPolicy::view() itself (EA-1, S-08), so a private Inbox is
 * open to its owner only and a shared board to its team, exactly as the
 * board page is.
 */
class TaskListChannelAuthorizer
{
    public static function authorize(User $user, int $taskListId): bool
    {
        $taskList = TaskList::find($taskListId);

        if (! $taskList) {
            return false;
        }

        return $user->can('view', $taskList);
    }
}
