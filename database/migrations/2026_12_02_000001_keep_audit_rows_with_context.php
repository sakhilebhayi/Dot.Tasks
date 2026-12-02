<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-4 (A-03, A-04): the audit log survives what it records.
 *
 * - team_id no longer cascades: deleting a company used to erase its own audit log. The id stays as a plain number
 *   and team_name keeps what the company was called.
 * - user_name keeps who did it when that person's account is later deleted (user_id is set to null then).
 * - ip and agent say where an action came from (browser and address), for sign-ins and everything else done in a request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropForeign(['team_id']);
            $table->string('team_name')->nullable()->after('team_id');
            $table->string('user_name')->nullable()->after('user_id');
            $table->string('ip', 45)->nullable()->after('what');
            $table->string('agent', 200)->nullable()->after('ip');
        });

        // Names for the rows already written, while the teams and people still exist.
        $teams = DB::table('teams')->pluck('name', 'id');
        $users = DB::table('users')->pluck('name', 'id');

        DB::table('audit_events')->orderBy('id')->chunkById(500, function ($rows) use ($teams, $users) {
            foreach ($rows as $row) {
                DB::table('audit_events')->where('id', $row->id)->update([
                    'team_name' => $teams[$row->team_id] ?? null,
                    'user_name' => $row->user_id ? ($users[$row->user_id] ?? null) : null,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropColumn(['team_name', 'user_name', 'ip', 'agent']);
        });
    }
};
