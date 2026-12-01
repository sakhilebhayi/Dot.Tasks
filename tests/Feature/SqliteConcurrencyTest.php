<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * EA-2 P-01: production is one SQLite file written by web requests, sessions, the database cache and queue, the cron
 * worker and the scheduler at once. These tests run against a real FILE (the suite itself uses :memory:, where WAL and
 * locking do not apply).
 *
 * The multi-process test is the proof: several PHP processes boot the app and move and add cards on one board at the
 * same time, through TaskPlacement and the same read-then-insert CreateTask uses. With the shipped settings no write is
 * lost, nothing answers "database is locked", no two cards share a position, and no single operation waits anywhere
 * near the busy timeout (a long-held write lock would show up there).
 */
class SqliteConcurrencyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not installed.');
        }

        $this->file = (string) tempnam(sys_get_temp_dir(), 'tasks-sqlite-');
    }

    protected function tearDown(): void
    {
        DB::purge('probe');
        foreach ([$this->file, $this->file.'-wal', $this->file.'-shm'] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function probe(array $overrides = []): Connection
    {
        DB::purge('probe');
        config(['database.connections.probe' => array_merge(config('database.connections.sqlite'), ['database' => $this->file], $overrides)]);

        return DB::connection('probe');
    }

    /** Someone else's connection, which gives up at once instead of waiting. */
    private function other(): \PDO
    {
        $pdo = new \PDO('sqlite:'.$this->file, null, null, [\PDO::ATTR_TIMEOUT => 0]);
        $pdo->exec('PRAGMA busy_timeout = 0');

        return $pdo;
    }

    private function notesTable(): void
    {
        $pdo = new \PDO('sqlite:'.$this->file);
        $pdo->exec('PRAGMA journal_mode=wal');
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
        $pdo->exec("INSERT INTO notes (body) VALUES ('first')");
    }

    public function test_the_shipped_settings_are_applied_to_a_file_database(): void
    {
        $pdo = $this->probe()->getPdo();

        $this->assertSame('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('PRAGMA synchronous')->fetchColumn(), 'NORMAL');
        $this->assertSame('IMMEDIATE', strtoupper((string) config('database.connections.sqlite.transaction_mode')));
    }

    public function test_an_in_memory_database_accepts_the_same_settings(): void
    {
        $db = $this->probe(['database' => ':memory:']);

        $this->assertSame('memory', strtolower((string) $db->getPdo()->query('PRAGMA journal_mode')->fetchColumn()));
        $db->transaction(fn () => $db->statement('CREATE TABLE t (id INTEGER PRIMARY KEY)'));
        $this->assertSame(0, $db->table('t')->count());
    }

    public function test_under_deferred_a_write_on_a_stale_read_is_refused_at_once(): void
    {
        $this->notesTable();
        $db = $this->probe(['transaction_mode' => 'DEFERRED']);
        $other = $this->other();

        try {
            $db->transaction(function () use ($db, $other) {
                $db->table('notes')->count();
                $other->exec("INSERT INTO notes (body) VALUES ('someone else')");
                $db->table('notes')->insert(['body' => 'mine']);
            });
            $this->fail('The stale write should have been refused.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
    }

    public function test_under_immediate_nobody_can_write_between_the_read_and_the_write(): void
    {
        $this->notesTable();
        $db = $this->probe();
        $other = $this->other();
        $refused = false;

        $db->transaction(function () use ($db, $other, &$refused) {
            $db->table('notes')->count();

            try {
                $other->exec("INSERT INTO notes (body) VALUES ('someone else')");
            } catch (\PDOException $e) {
                $refused = str_contains($e->getMessage(), 'locked');
            }

            $db->table('notes')->insert(['body' => 'mine']);
        });

        $this->assertTrue($refused, 'the other writer must be held off (in real use it waits for the busy timeout)');
        $this->assertSame(2, $db->table('notes')->count());

        $other->exec("INSERT INTO notes (body) VALUES ('someone else, after')");
        $this->assertSame(3, $db->table('notes')->count());
    }

    public function test_concurrent_writers_lose_nothing_and_never_wait_long(): void
    {
        $workers = 6;
        $operations = 40;

        $setup = $this->writer(['setup', '30']);
        $setup->mustRun();
        $seed = json_decode(trim($setup->getOutput()), true);
        $this->assertSame('wal', $seed['journal_mode']);

        $env = ['CONCURRENCY_BOARD' => $seed['board'], 'CONCURRENCY_OWNER' => $seed['owner']];
        $running = [];
        for ($w = 1; $w <= $workers; $w++) {
            $running[$w] = $this->writer(['work', (string) $w, (string) $operations], $env);
            $running[$w]->start();
        }

        $created = $placed = $refused = $locked = 0;
        $slowest = 0.0;
        foreach ($running as $w => $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), "writer $w failed: ".$process->getErrorOutput().$process->getOutput());
            $result = json_decode(trim($process->getOutput()), true);
            $this->assertIsArray($result, "writer $w printed: ".$process->getOutput());
            $this->assertSame([], $result['errors'], "writer $w");
            $created += $result['created'];
            $placed += $result['placed'];
            $refused += $result['refused'];
            $locked += $result['locked'];
            $slowest = max($slowest, $result['slowest_ms']);
        }

        fwrite(STDERR, sprintf("\n[sqlite concurrency] %d writers x %d ops: %d placed, %d created, %d refused, %d locked, slowest %.1f ms\n",
            $workers, $operations, $placed, $created, $refused, $locked, $slowest));

        $this->assertSame(0, $locked, 'no writer may see "database is locked"');
        $this->assertSame($workers * $operations, $placed + $created + $refused, 'every operation finished');

        $db = $this->probe();
        $this->assertSame(30 + $created, $db->table('tasks')->where('task_list_id', $seed['board'])->count(), 'no added card was lost');

        foreach ($db->table('tasks')->where('task_list_id', $seed['board'])->whereNull('parent_id')->get()->groupBy('status_id') as $column => $cards) {
            // A card that leaves a column leaves a gap behind (only the column it lands in is renumbered); two cards on
            // one position would mean two writers renumbered the same column from the same stale read.
            $positions = $cards->pluck('sort_order')->map(fn ($p) => (int) $p);
            $this->assertSame($positions->count(), $positions->unique()->count(), "column $column has no two cards on one position");
        }

        $this->assertSame('ok', $db->selectOne('PRAGMA integrity_check')->integrity_check);
        // Alone this run's slowest operation takes 0.2-0.5 s; on a loaded machine (a full suite beside another one) it
        // has reached 2.4 s. A write lock held for seconds would push waits to the 5 s busy timeout and fail above.
        $this->assertLessThan(4500, $slowest, 'no operation waited until the 5 s busy timeout: nothing holds the write lock for long');
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string|int>  $env
     */
    private function writer(array $args, array $env = []): Process
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';

        return new Process([$php, '-d', 'memory_limit=-1', base_path('tests/Support/sqlite-writer.php'), ...$args], base_path(), $env + [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->file,
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null',
            'MAIL_MAILER' => 'array',
            'NOTIFY_INGEST_URL' => '',
            'ANALYTICS_INGEST_URL' => '',
        ], null, 120);
    }
}
