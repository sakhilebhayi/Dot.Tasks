<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Models\Team;
use App\Support\TaskLink;
use App\Support\Today;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Business workspace, W4: tells InfoDot, for each company linked to it, which tasks need attention now (overdue, or due today), so the
 * company's workspace on InfoDot can show them. Each report is the company's whole current set ("complete"), so a task that was done or
 * moved simply drops out on the next run, and a company with nothing due still reports, which tells InfoDot that Dot.Tasks is alive.
 *
 * A task with an assignee who signed in through InfoDot is shown to that person only; one assigned to anyone else is shown to the
 * company's owners and admins; an unassigned one to everyone in the company. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'tasks:report-activity';

    protected $description = 'Send each linked company\'s overdue and due-today tasks to its InfoDot workspace.';

    /** InfoDot takes at most this many items in one report; the most overdue go first. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team)->all(),
                        'complete' => true,
                    ]);
                } catch (ConnectUnavailable|\Throwable) {
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Tasks on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function items(Team $team): Collection
    {
        $today = Today::date()->startOfDay();

        return Task::query()
            ->whereHas('taskList', fn ($list) => $list->where('team_id', $team->id))
            ->where('status', '!=', 'done')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $today)
            ->with('assignee:id,infodot_user_uuid')
            ->orderBy('due_date')->orderBy('id')
            ->limit(self::LIMIT)->get()
            ->map(function (Task $task) use ($today) {
                $overdue = $task->due_date->lt($today);
                $person = $task->assignee?->infodot_user_uuid;
                $assigned = $task->assignee !== null;
                $audience = $person !== null && $assigned ? 'person' : ($assigned ? 'approvers' : 'everyone');

                return array_filter([
                    'id' => 'task-'.$task->id,
                    'title' => mb_substr((string) $task->title, 0, 160),
                    'what' => $overdue ? 'Overdue since '.$task->due_date->format('j M') : 'Due today',
                    'url' => TaskLink::to($task),
                    'at' => ($overdue ? $task->due_date->copy()->addDay()->startOfDay() : $today)->toIso8601String(),
                    'priority' => $overdue ? 'high' : 'normal',
                    'audience' => $audience,
                    'person' => $audience === 'person' ? $person : null,
                ], fn ($v) => $v !== null);
            })->values();
    }
}
