<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskDueSoonNotification;
use App\Services\NotificationPreferences;
use App\Services\Notify\NotifyClient;
use App\Support\TeamMembers;
use App\Support\Today;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Notifies a task's assignee when the task is due within the next two days
 * and hasn't been completed yet. Intended to run daily (see
 * routes/console.php).
 *
 * One reminder per assignee, per task, per due date (EA-3 E-05): a re-run, a
 * missed schedule catching up or a few seconds of start-time jitter never
 * repeats it or drops it, and moving the due date earns a new one. The email
 * (Dot.Notify, keyed on the due date) follows the same rule. Assignees who are
 * no longer on the task's team are skipped (E-03).
 */
class CheckTasksDueSoon extends Command
{
    protected $signature = 'tasks:check-due-soon';

    protected $description = 'Notify task assignees about tasks due within the next two days.';

    public function handle(): int
    {
        // A day wider than the window each way: every team's today is somewhere inside this, and each task is checked
        // against its own team's calendar below. A range on the column (not whereDate) so its index can be used.
        $windowStart = Today::date()->subDay()->startOfDay();
        $windowEnd = Today::date()->addDays(4)->startOfDay();

        // whereHas('taskList') leaves out tasks on archived boards; archived and
        // deleted tasks are already excluded by the model's scopes.
        $tasks = Task::query()
            ->whereHas('taskList')
            ->whereNotNull('assignee_id')
            ->where('due_date', '>=', $windowStart->format('Y-m-d H:i:s'))
            ->where('due_date', '<', $windowEnd->format('Y-m-d H:i:s'))
            ->where('status', '!=', 'done')
            ->with(['assignee', 'taskList.team'])
            ->get();

        $members = TeamMembers::pairs($tasks->map(fn (Task $task) => $task->taskList->team_id), $tasks->pluck('assignee_id'));
        $sent = $this->alreadySent($tasks->pluck('assignee_id')->unique()->all());

        $notified = 0;

        foreach ($tasks as $task) {
            $assignee = $task->assignee;
            if (! $assignee || ! isset($members[$task->taskList->team_id.':'.$assignee->id])) {
                continue;
            }

            Today::use($task->taskList->team?->timezone);
            if ($task->due_date->lt(Today::date()) || $task->due_date->gt(Today::date()->addDays(2))) {
                continue;
            }

            $key = self::key($assignee->id, $task->id, $task->due_date->toDateString());
            if (isset($sent[$key]) || isset($sent[self::key($assignee->id, $task->id, '')])) {
                continue;
            }

            $assignee->notify(new TaskDueSoonNotification($task));
            if (app(NotificationPreferences::class)->wants($assignee, 'due_soon', 'email')) {
                app(NotifyClient::class)->taskDueSoon($task, $assignee);
            }
            $sent[$key] = true;
            $notified++;
        }

        Today::use(null);

        $this->info("Sent {$notified} task due-soon notification(s).");

        return self::SUCCESS;
    }

    /**
     * Every due-soon reminder these people already have, in one query. The task and due date are read in PHP rather
     * than through a JSON-path query, so it works the same on every database driver. Reminders made before the due
     * date was recorded count for their task only if they are less than 20 hours old (the old 24-hour rule, minus
     * the jitter that dropped reminders).
     *
     * @param  list<int>  $userIds
     * @return array<string, true>
     */
    private function alreadySent(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $sent = [];
        $legacyCutoff = Carbon::now()->subHours(20);

        DatabaseNotification::query()
            ->where('type', TaskDueSoonNotification::class)
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $userIds)
            // A due date is at most three days out when its reminder goes, so older rows cannot match one in the window.
            ->where('created_at', '>=', Carbon::now()->subDays(5))
            ->get(['notifiable_id', 'data', 'created_at'])
            ->each(function (DatabaseNotification $n) use (&$sent, $legacyCutoff) {
                $taskId = $n->data['task_id'] ?? null;
                if ($taskId === null) {
                    return;
                }
                $due = (string) ($n->data['due_date'] ?? '');
                if ($due === '' && $n->created_at->lt($legacyCutoff)) {
                    return;
                }
                $sent[self::key((int) $n->notifiable_id, (int) $taskId, $due)] = true;
            });

        return $sent;
    }

    private static function key(int $userId, int $taskId, string $due): string
    {
        return $userId.':'.$taskId.':'.$due;
    }
}
