<?php

/*
 * One writer process for SqliteConcurrencyTest (EA-2, P-01). It boots the real app against the SQLite FILE named by
 * DB_DATABASE (the parent test sets the environment) and does what people do on a board at the same time: drop cards
 * into columns (TaskPlacement::place, a read-then-renumber transaction) and add cards at the foot of a column (a
 * read-max-then-insert transaction, as CreateTask does). It prints one JSON line and never throws.
 *
 *   php tests/Support/sqlite-writer.php setup <cards>
 *   php tests/Support/sqlite-writer.php work <seed> <operations>
 */

use App\Models\Task;
use App\Models\TaskList;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\TaskPlacement;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';

if ($mode === 'setup') {
    Artisan::call('migrate', ['--force' => true]);
    $owner = User::factory()->withPersonalTeam()->create();
    $board = TaskList::create(['team_id' => $owner->currentTeam->id, 'owner_id' => $owner->id, 'name' => 'Concurrency board']);
    $columns = $board->columns()->whereIn('category', ['todo', 'in_progress', 'review'])->orderBy('sort_order')->get();
    for ($i = 0; $i < (int) ($argv[2] ?? 30); $i++) {
        $column = $columns[$i % $columns->count()];
        $position = Task::where('status_id', $column->id)->count() + 1;
        $board->tasks()->create(['title' => 'Card '.$i, 'status' => $column->category, 'status_id' => $column->id, 'sort_order' => $position]);
    }
    echo json_encode([
        'board' => $board->id,
        'owner' => $owner->id,
        'journal_mode' => DB::selectOne('PRAGMA journal_mode')->journal_mode,
    ]), "\n";
    exit(0);
}

if ($mode !== 'work') {
    fwrite(STDERR, "usage: setup <cards> | work <seed> <operations>\n");
    exit(2);
}

mt_srand((int) $argv[2]);
$operations = (int) $argv[3];
$boardId = (int) getenv('CONCURRENCY_BOARD');
$ownerId = (int) getenv('CONCURRENCY_OWNER');
$columns = TaskStatus::where('task_list_id', $boardId)->whereIn('category', ['todo', 'in_progress', 'review'])->get()->values();
$out = ['placed' => 0, 'created' => 0, 'refused' => 0, 'locked' => 0, 'errors' => [], 'slowest_ms' => 0.0];

for ($i = 0; $i < $operations; $i++) {
    $started = microtime(true);
    try {
        $column = $columns[mt_rand(0, $columns->count() - 1)];
        if (mt_rand(0, 1) === 0) {
            $ids = Task::where('task_list_id', $boardId)->whereNull('parent_id')->pluck('id')->all();
            $task = Task::findOrFail($ids[mt_rand(0, count($ids) - 1)]);
            $before = Task::where('status_id', $column->id)->whereNull('parent_id')->inRandomOrder()->value('id');
            app(TaskPlacement::class)->place($task, $column, mt_rand(0, 3) === 0 ? null : $before);
            $out['placed']++;
        } else {
            DB::transaction(function () use ($boardId, $ownerId, $column, $i) {
                $max = (int) Task::where('status_id', $column->id)->whereNull('parent_id')->max('sort_order');
                Task::create([
                    'task_list_id' => $boardId, 'creator_id' => $ownerId, 'title' => 'Added '.getmypid().'-'.$i,
                    'status' => $column->category, 'status_id' => $column->id, 'sort_order' => $max + 1,
                ]);
            });
            $out['created']++;
        }
    } catch (ValidationException) {
        $out['refused']++;
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), 'locked') || str_contains($e->getMessage(), 'busy')) {
            $out['locked']++;
        } else {
            $out['errors'][] = substr(get_class($e).': '.$e->getMessage(), 0, 300);
        }
    }
    $out['slowest_ms'] = max($out['slowest_ms'], round((microtime(true) - $started) * 1000, 1));
}

echo json_encode($out), "\n";
