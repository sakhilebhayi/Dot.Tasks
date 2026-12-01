<?php

namespace App\Support;

use App\Models\Task;
use App\Models\TaskList;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Where a notification or email about a task leads: its board with the task open (TaskDetail reads ?task=). Built
 * with route(), so it follows the address the page was asked on, and APP_URL for scheduled runs (EA-3 E-12).
 */
final class TaskLink
{
    public static function to(Task $task): string
    {
        return self::forIds($task->task_list_id, $task->id);
    }

    public static function forIds(TaskList|int $list, int $taskId): string
    {
        return route('task-lists.show', ['taskList' => $list, 'task' => $taskId]);
    }

    /** The link for a stored notification, worked out when it is shown, so older rows open the task too. */
    public static function forNotification(DatabaseNotification $notification): string
    {
        $listId = $notification->data['task_list_id'] ?? null;
        $taskId = $notification->data['task_id'] ?? null;

        if (is_numeric($listId) && is_numeric($taskId)) {
            return self::forIds((int) $listId, (int) $taskId);
        }

        return route('notifications.index');
    }
}
