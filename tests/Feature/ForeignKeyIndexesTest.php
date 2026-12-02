<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** EA-2 P-05: every column the board, team scopes and threads look up by leads an index (runs on SQLite and PostgreSQL). */
class ForeignKeyIndexesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_looked_up_columns_are_indexed(): void
    {
        $wanted = [
            'task_lists' => ['team_id', 'owner_id'],
            // deleted_at is deliberately not here: an index on it made SQLite walk every task for every row of a big board (EA-8, P-01).
            'tasks' => ['task_list_id', 'parent_id', 'creator_id', 'assignee_id', 'status_id'],
            'task_comments' => ['task_id'],
            'labels' => ['team_id'],
            'task_label' => ['task_id', 'label_id'],
            'ai_breakdown_logs' => ['task_id'],
        ];

        foreach ($wanted as $table => $columns) {
            $leading = collect(Schema::getIndexes($table))->map(fn (array $index) => $index['columns'][0] ?? null)->filter()->all();

            foreach ($columns as $column) {
                $this->assertContains($column, $leading, "$table.$column has no index that starts with it");
            }
        }
    }
}
