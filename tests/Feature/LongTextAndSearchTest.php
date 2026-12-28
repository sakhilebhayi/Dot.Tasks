<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\TaskEditor;
use App\Services\TaskFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Things SQLite forgives and MariaDB does not: text longer than its column, and the escape sign of a search. */
class LongTextAndSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TaskList $board;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
        $this->board = TaskList::create(['team_id' => $this->owner->currentTeam->id, 'owner_id' => $this->owner->id, 'name' => 'Board']);
    }

    public function test_the_longest_description_fits_in_any_alphabet(): void
    {
        $task = Task::create(['task_list_id' => $this->board->id, 'title' => 'Long', 'status' => 'todo']);
        $text = str_repeat('😀', 20000);

        app(TaskEditor::class)->set($task, 'description', $text);
        $template = TaskTemplate::create(['team_id' => $this->board->team_id, 'created_by' => $this->owner->id, 'name' => 'Long', 'title' => 'Long', 'description' => $text, 'priority' => 'medium', 'subtasks' => [], 'checklist' => []]);

        $this->assertSame($text, $task->fresh()->description);
        $this->assertSame($text, $template->fresh()->description);
    }

    public function test_every_sign_in_a_search_means_itself(): void
    {
        foreach (['100% done', '1000 done', 'a_b', 'axb', 'Pay now!', 'Pay now', 'C:\\files', 'C:files'] as $title) {
            Task::create(['task_list_id' => $this->board->id, 'title' => $title, 'status' => 'todo']);
            TaskList::create(['team_id' => $this->board->team_id, 'owner_id' => $this->owner->id, 'name' => $title]);
        }

        foreach (['100%' => '100% done', 'a_b' => 'a_b', 'NOW!' => 'Pay now!', 'C:\\' => 'C:\\files'] as $typed => $found) {
            $this->assertSame([$found], Task::query()->searchText($typed)->pluck('title')->all(), $typed);
            $this->assertSame([$found], app(TaskFinder::class)->boards($typed, $this->owner->currentTeam, 9)->pluck('name')->all(), $typed);
        }
    }

    public function test_a_deploy_copy_that_cannot_be_made_fails_and_leaves_nothing(): void
    {
        $folder = sys_get_temp_dir().'/tasks-copy-'.uniqid();
        mkdir($folder);

        foreach (["DB_CONNECTION=mysql\nDB_PORT=1\nDB_DATABASE=tasks\n", "DB_CONNECTION=pgsql\n"] as $settings) {
            file_put_contents($folder.'/.env', $settings);
            $run = new Process([PHP_BINARY], null, ['DEPLOY_PATH' => $folder, 'OUT' => $folder.'/copy.sql.gz'], (string) file_get_contents(base_path('scripts/deploy/mariadb-copy.php')));
            $this->assertNotSame(0, $run->run());
            $this->assertSame([$folder.'/.env'], glob($folder.'/{.env,*}', GLOB_BRACE));
        }
        unlink($folder.'/.env');
        rmdir($folder);
    }
}
