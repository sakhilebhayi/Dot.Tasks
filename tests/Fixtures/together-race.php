<?php

/*
 * For the MariaDB rehearsal: six processes do the same kind of thing at the same moment. A repeating task finished six times comes again once, one
 * run of a rule acts once, work from InfoDot makes one board and one task per step, and putting columns or a day in order loses nothing and
 * answers nobody with an error. SQLite has one writer at a time, so the test suite cannot show this. It commits rows: never for a real database.
 *
 *   php tests/Fixtures/together-race.php                          (starts the processes and counts)
 *   php tests/Fixtures/together-race.php <what> <id> <n> <start>  (one of them)
 */

use App\Models\DayPlan;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskList;
use App\Models\TaskRule;
use App\Models\TaskRuleRun;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\Automations;
use App\Services\BoardColumnEditor;
use App\Services\DayPlanner;
use App\Services\InfoDot\TasksWorkReceiver;
use App\Services\TaskStatusService;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'null', 'mail.default' => 'array', 'cache.default' => 'array', 'broadcasting.default' => 'null']);

if (isset($argv[1])) {
    $n = (int) $argv[3];
    $board = TaskList::withoutGlobalScopes()->findOrFail((int) $argv[2]);
    $owner = User::findOrFail($board->owner_id);
    Auth::setUser($owner);
    $tasks = Task::withoutGlobalScopes()->where('task_list_id', $board->id)->orderBy('id')->get();
    $order = fn (string $source): WorkOrder => new WorkOrder($source, (string) $board->team->infodot_team_uuid, (string) $owner->infodot_user_uuid, 'Step', null, null, null, ['One', 'Two'], null, 'Race');
    $pass = new Pass('infodot', Pass::SERVICE, ['work'], null, null, null, null, 'race', time() + 60);
    $run = match ($argv[1]) {
        'finish' => fn () => app(TaskStatusService::class)->move($tasks->firstWhere('title', 'Repeats'), 'done'),
        'rule' => fn () => app(Automations::class)->perform(TaskRuleRun::where('task_id', $tasks[0]->id)->sole()),
        'steps' => fn () => app(TasksWorkReceiver::class)->create($order("step:race-{$board->id}-{$n}"), $pass),
        'step' => fn () => app(TasksWorkReceiver::class)->create($order("step:race-{$board->id}-same"), $pass),
        'columns' => function () use ($board, $n): void {
            for ($i = 0; $i < 10; $i++) {
                $ids = TaskStatus::where('task_list_id', $board->id)->orderBy('id')->get();
                app(BoardColumnEditor::class)->place($ids[($n + $i) % $ids->count()], $ids[($n * 3 + $i + 1) % $ids->count()]->id);
            }
        },
        'day' => fn () => app(DayPlanner::class)->put($owner, $tasks[$n], Carbon::parse('2027-01-04')),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[4]) {
        usleep(200);
    }
    $run();
    echo 'fine';
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, int $id): array
{
    $start = sprintf('%.4F', microtime(true) + 2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $id, (string) $n, $start]), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getOutput().$p->getErrorOutput(), 0, 260))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found) use (&$bad): void {
    $ok = $ok && $said === ['fine' => 6];
    $bad += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ')."round {$round}, {$what}: {$found}; ".json_encode($said)."\n";
};

for ($round = 1; $round <= 4; $round++) {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = $owner->ownedTeams()->firstOrFail();
    $owner->forceFill(['current_team_id' => $team->id, 'infodot_user_uuid' => 'race-person-'.$owner->id.'-'.uniqid()])->save();
    $team->forceFill(['infodot_team_uuid' => 'race-company-'.$team->id.'-'.uniqid()])->save();
    $board = TaskList::create(['team_id' => $team->id, 'owner_id' => $owner->id, 'name' => 'Race']);
    for ($i = 0; $i < 6; $i++) {
        $task = $board->tasks()->create(['title' => 'Card '.$i, 'status' => 'todo', 'creator_id' => $owner->id, 'sort_order' => $i + 1]);
        $first ??= $task;
    }

    $repeats = $board->tasks()->create(['title' => 'Repeats', 'status' => 'in_progress', 'creator_id' => $owner->id, 'due_date' => now()->toDateString(), 'recurrence_type' => 'daily', 'recurrence_interval' => 1, 'sort_order' => 7]);
    $said = six('finish', $board->id);
    $next = Task::withoutGlobalScopes()->where('recurrence_source_id', $repeats->id)->count();
    $say('a repeating task finished by six', $round, $next === 1, $said, "{$next} next one");

    $rule = TaskRule::create(['team_id' => $team->id, 'created_by' => $owner->id, 'name' => 'Race', 'trigger' => 'created', 'conditions' => [], 'actions' => [['type' => 'comment', 'value' => 'Once']], 'enabled' => true]);
    TaskRuleRun::create(['task_rule_id' => $rule->id, 'task_id' => $first->id, 'status' => 'waiting', 'event_key' => 'race', 'attempts' => 0, 'run_at' => now()]);
    $said = six('rule', $board->id);
    $comments = TaskComment::where('task_id', $first->id)->count();
    $say('one run of a rule, taken by six', $round, $comments === 1, $said, "{$comments} comment");
    $rule->update(['enabled' => false]);

    $said = six('columns', $board->id);
    $places = TaskStatus::where('task_list_id', $board->id)->orderBy('sort_order')->pluck('sort_order')->map(fn ($p) => (int) $p)->all();
    $say('columns put in order by six', $round, $places === range(1, count($places)), $said, 'places '.implode(',', $places));

    $said = six('day', $board->id);
    $plan = DayPlan::where('user_id', $owner->id)->orderBy('position')->pluck('position')->map(fn ($p) => (int) $p)->all();
    $say('six tasks put on one day', $round, $plan === range(1, 6), $said, 'places '.implode(',', $plan));

    $said = six('steps', $board->id);
    $boards = TaskList::withoutGlobalScopes()->where('team_id', $team->id)->where('name', TasksWorkReceiver::BOARD)->count();
    $made = Task::withoutGlobalScopes()->where('source', 'like', "step:race-{$board->id}-%")->count();
    $say('six steps from InfoDot', $round, $boards === 1 && $made === 6, $said, "{$boards} board, {$made} tasks");

    $said = six('step', $board->id);
    $made = Task::withoutGlobalScopes()->where('source', "step:race-{$board->id}-same")->count();
    $say('one step from InfoDot sent six times', $round, $made === 1, $said, "{$made} task");
    unset($first);
}
exit($bad === 0 ? 0 : 1);
