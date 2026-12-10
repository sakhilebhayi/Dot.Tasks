<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Models\Team;
use App\Support\TaskLink;
use App\Support\Today;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;

/**
 * Business workspace, W4: tells InfoDot, for each company linked to it, which tasks need attention now (overdue, or due today), so the
 * company's workspace on InfoDot can show them. Each report is the company's whole current set ("complete"), so a task that was done or
 * moved simply drops out on the next run, and a company with nothing due still reports, which tells InfoDot that Dot.Tasks is alive.
 *
 * A task with an assignee who signed in through InfoDot is shown to that person only; one assigned to anyone else is shown to the
 * company's owners and admins; an unassigned one to everyone in the company. Nothing runs while Dot Connect is off.
 *
 * Digital office, O3: each item also says its kind (overdue or due today) and due date, and each report carries the company's figures for
 * its card on InfoDot: overdue, due today, in progress, done this week and open tasks with nobody assigned. Task lists are company-wide,
 * so the figures are for everyone in the company.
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
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable) {
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Tasks on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its card on InfoDot. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $today = Today::date()->startOfDay();
        $tasks = fn () => Task::query()->whereHas('taskList', fn ($list) => $list->where('team_id', $team->id));
        $open = fn () => $tasks()->where('status', '!=', 'done');
        $url = route('dashboard');

        $overdue = $open()->whereNotNull('due_date')->whereDate('due_date', '<', $today)->count();
        $dueToday = $open()->whereDate('due_date', $today)->count();
        $doing = $open()->where('status', 'in_progress')->count();
        $done = $tasks()->where('status', 'done')->where('completed_at', '>=', $today->copy()->startOfWeek())->count();
        $nobody = $open()->whereNull('assignee_id')->count();

        return [
            ['label' => 'Overdue', 'count' => $overdue, 'tone' => $overdue > 0 ? 'attention' : 'normal', 'url' => $url],
            ['label' => 'Due today', 'count' => $dueToday, 'tone' => $dueToday > 0 ? 'warning' : 'normal', 'url' => $url],
            ['label' => 'In progress', 'count' => $doing, 'tone' => 'normal', 'url' => $url],
            ['label' => 'Done this week', 'count' => $done, 'tone' => $done > 0 ? 'good' : 'normal', 'url' => $url],
            ['label' => 'Nobody assigned', 'count' => $nobody, 'tone' => $nobody > 0 ? 'warning' : 'normal', 'url' => $url],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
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
                    'kind' => $overdue ? 'overdue' : 'due_today',
                    'due' => $task->due_date->toDateString(),
                    'url' => TaskLink::to($task),
                    'at' => ($overdue ? $task->due_date->copy()->addDay()->startOfDay() : $today)->toIso8601String(),
                    'priority' => $overdue ? 'high' : 'normal',
                    'audience' => $audience,
                    'person' => $audience === 'person' ? $person : null,
                ], fn ($v) => $v !== null);
            })->values()->all();
    }
}
