<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SQLite and PostgreSQL keep text of any length; a `text` column on MariaDB takes 64 KB and refuses more. A description may have 20,000
 * characters (up to 80 KB with emoji), a template's has no limit, and the AI log holds the description it was asked about.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['tasks' => 'description', 'task_templates' => 'description', 'task_lists' => 'description', 'ai_breakdown_logs' => 'response'] as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->mediumText($column)->nullable()->change());
        }

        Schema::table('ai_breakdown_logs', fn (Blueprint $t) => $t->mediumText('prompt')->change());
    }

    public function down(): void
    {
        // Nothing: the narrower columns could cut what is stored by then.
    }
};
