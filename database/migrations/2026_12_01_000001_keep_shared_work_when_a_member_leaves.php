<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (S-01): a person leaving must not take the company's work with them. A board's owner and a comment's author
 * become optional and are cleared, not cascaded, when the account goes ("Former member" in the app); task history
 * marks the lines a former member wrote, since their author is cleared too.
 *
 * Additive: no row changes. SQLite rebuilds both tables to change a foreign key, so constraint checks are switched off
 * before the transaction (a PRAGMA inside one is ignored, and dropping task_lists with them on would cascade into every
 * task), and the result is checked with foreign_key_check before it commits.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->rebuild(function () {
            Schema::table('task_lists', fn (Blueprint $table) => $table->dropForeign(['owner_id']));
            Schema::table('task_lists', function (Blueprint $table) {
                $table->unsignedBigInteger('owner_id')->nullable()->change();
                $table->foreign('owner_id')->references('id')->on('users')->nullOnDelete();
            });

            Schema::table('task_comments', fn (Blueprint $table) => $table->dropForeign(['user_id']));
            Schema::table('task_comments', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->change();
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            });

            // History rows already lose their author when an account goes; this tells a former member from the app itself.
            Schema::table('task_activities', fn (Blueprint $table) => $table->boolean('by_former_member')->default(false));
        });
    }

    public function down(): void
    {
        // Rows whose owner or author has gone cannot go back under a NOT NULL cascade; the down leaves them be.
        $this->rebuild(function () {
            Schema::table('task_activities', fn (Blueprint $table) => $table->dropColumn('by_former_member'));

            Schema::table('task_lists', fn (Blueprint $table) => $table->dropForeign(['owner_id']));
            Schema::table('task_lists', function (Blueprint $table) {
                $table->foreign('owner_id')->references('id')->on('users')->cascadeOnDelete();
            });

            Schema::table('task_comments', fn (Blueprint $table) => $table->dropForeign(['user_id']));
            Schema::table('task_comments', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        });
    }

    private function rebuild(Closure $change): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        // MariaDB and MySQL end a transaction at the first change to a table, so there is none to commit: the changes simply run.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $change();

            return;
        }

        if ($sqlite) {
            Schema::disableForeignKeyConstraints();
        }

        try {
            DB::transaction(function () use ($change, $sqlite) {
                $change();

                if ($sqlite && DB::select('PRAGMA foreign_key_check') !== []) {
                    throw new RuntimeException('Foreign key check failed after rebuilding task_lists/task_comments.');
                }
            });
        } finally {
            if ($sqlite) {
                Schema::enableForeignKeyConstraints();
            }
        }
    }
};
