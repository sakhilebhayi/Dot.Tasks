<?php

/*
 * For the MariaDB rehearsal: six people drop and add cards on one board at the same time, each from its own process (tests/Support/sqlite-writer.php).
 * Nobody may be answered with an error, no card may go missing, and a move leaves no two cards of a column in one place. It commits rows: never
 * for a real database. SQLite is covered by SqliteConcurrencyTest.
 */

use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Services\TaskPlacement;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const PEOPLE = 6;
const TURNS = 40;

$owner = User::factory()->withPersonalTeam()->create();
$board = TaskList::create(['team_id' => $owner->ownedTeams()->firstOrFail()->id, 'owner_id' => $owner->id, 'name' => 'Race']);
$columns = $board->columns()->whereIn('category', ['todo', 'in_progress', 'review'])->orderBy('sort_order')->get();
for ($i = 0; $i < 30; $i++) {
    $column = $columns[$i % 3];
    $board->tasks()->create(['title' => 'Card '.$i, 'status' => $column->category, 'status_id' => $column->id, 'sort_order' => intdiv($i, 3) + 1]);
}

$all = array_map(fn (int $n): Process => new Process(
    [PHP_BINARY, __DIR__.'/../Support/sqlite-writer.php', 'work', (string) $n, (string) TURNS],
    env: ['CONCURRENCY_BOARD' => $board->id, 'CONCURRENCY_OWNER' => $owner->id, 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'null', 'CACHE_STORE' => 'array'],
    timeout: 90,
), range(1, PEOPLE));
array_walk($all, fn (Process $p) => $p->start());
array_walk($all, fn (Process $p) => $p->wait());

$sum = ['placed' => 0, 'created' => 0, 'refused' => 0, 'locked' => 0, 'errors' => 0, 'dead' => 0];
$said = [];
foreach ($all as $process) {
    $out = json_decode($process->getOutput(), true);
    if (! is_array($out)) {
        $sum['dead']++;
        $said[] = mb_substr($process->getOutput().$process->getErrorOutput(), 0, 300);

        continue;
    }
    foreach (['placed', 'created', 'refused', 'locked'] as $key) {
        $sum[$key] += $out[$key];
    }
    $sum['errors'] += count($out['errors']);
    array_push($said, ...$out['errors']);
}

$cards = Task::withoutGlobalScopes()->where('task_list_id', $board->id)->count();
// One last move in each column, which numbers it again from what is really there.
foreach ($columns as $column) {
    $task = Task::withoutGlobalScopes()->where('status_id', $column->id)->first();
    $task && app(TaskPlacement::class)->place($task, $column);
}
$shared = DB::table('tasks')->where('task_list_id', $board->id)->groupBy('status_id', 'sort_order')->havingRaw('count(*) > 1')->select('status_id')->get()->count();

$ok = $sum['locked'] + $sum['errors'] + $sum['dead'] === 0 && $cards === 30 + $sum['created'] && $shared === 0;
echo $ok ? 'ok   ' : 'FAIL ', PEOPLE * TURNS, ' turns: ', json_encode($sum), ", {$cards} cards, {$shared} places shared\n";
foreach (array_slice(array_count_values(array_map(fn (string $e) => mb_substr($e, 0, 200), $said)), 0, 6) as $error => $times) {
    echo "  {$times} x {$error}\n";
}
exit($ok ? 0 : 1);
