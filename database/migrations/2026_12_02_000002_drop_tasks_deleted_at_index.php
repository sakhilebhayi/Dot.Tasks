<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-8 (P-01): the EA-2 index on tasks.deleted_at was chosen by SQLite for "deleted_at is null" (every live task), which
 * makes it walk the whole table once per row of another list: the "blocked by" read of a 10,000-task board took 24 s with
 * it and 4 ms without it (measured on a 71,400-task database with no table statistics, as production has). Nothing reads
 * deleted_at by value except the purge, which runs on a schedule and filters a handful of rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tasks') && Schema::hasIndex('tasks', 'tasks_deleted_at_lookup_index')) {
            Schema::table('tasks', fn (Blueprint $table) => $table->dropIndex('tasks_deleted_at_lookup_index'));
        }
    }

    public function down(): void
    {
        // Not put back: it is the index that made the board slow.
    }
};
