<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work contract 0.4 (InfoDot knowledge to execution, Phase 3): a task made for a process step in InfoDot keeps where it
 * came from. `source` is InfoDot's name for the step (`infodot:process-step:<uuid>`) and is unique, so a step sent twice
 * still makes one task; `source_url` leads back to the run, and `source_label` names the process.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('source', 120)->nullable()->unique();
            $table->string('source_url', 500)->nullable();
            $table->string('source_label', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropUnique(['source']);
            $table->dropColumn(['source', 'source_url', 'source_label']);
        });
    }
};
