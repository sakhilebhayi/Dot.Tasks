<?php

use App\Support\Database\IndexDropper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-2 (P-05): indexes on the foreign keys and filters the board, team scopes and comment threads look up. SQLite and
 * PostgreSQL do not index a foreign key by themselves (MySQL does, and is then skipped). Additive only: no foreign key
 * and no data changes, and an index is added only where no index already starts with that column.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private array $indexes = [
        'task_lists' => ['team_id', 'owner_id'],
        // deleted_at is not indexed: see 2026_12_02_000002 (a plain index on it made the "blocked by" read of a big board 6,000 times slower).
        'tasks' => ['parent_id', 'creator_id'],
        'task_comments' => ['task_id'],
        'labels' => ['team_id'],
        'task_label' => ['label_id'],
        'ai_breakdown_logs' => ['task_id'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column) || $this->leads($table, $column)) {
                    continue;
                }

                Schema::table($table, fn (Blueprint $t) => $t->index($column, $this->name($table, $column)));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $this->name($table, $column))) {
                    IndexDropper::dropKeepingForeignKeys($table, $this->name($table, $column));
                }
            }
        }
    }

    /** Some index (or the primary key) already starts with this column, so lookups by it are covered. */
    private function leads(string $table, string $column): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['columns'][0] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    private function name(string $table, string $column): string
    {
        return "{$table}_{$column}_lookup_index";
    }
};
