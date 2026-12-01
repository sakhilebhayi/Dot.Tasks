<?php

namespace Tests\Feature;

use App\Livewire\Tasks\TaskDetail;
use App\Models\AuditEvent;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskComment;
use App\Models\TaskList;
use App\Services\InboxLists;
use App\Services\TaskHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/** EA-1 S-01: deleting one member's account removes the person, never the company's shared work. */
class AccountDeletionKeepsSharedWorkTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_a_member_deleting_their_account_leaves_the_board_tasks_and_others_comments(): void
    {
        $f = $this->teamFixture();
        $board = TaskList::create(['team_id' => $f->team->id, 'owner_id' => $f->editor->id, 'name' => 'Editor board']);
        $task = $board->tasks()->create(['title' => 'Shared work', 'status' => 'todo']);
        $ownerComment = TaskComment::create(['task_id' => $task->id, 'user_id' => $f->owner->id, 'body' => 'Owner says']);
        $editorComment = TaskComment::create(['task_id' => $task->id, 'user_id' => $f->editor->id, 'body' => 'Editor says']);
        $this->actingAs($f->editor);
        app(TaskHistory::class)->record($task, 'status', 'Moved it');

        app(DeletesUsers::class)->delete($f->editor->fresh());

        $this->assertSame($f->owner->id, $board->fresh()->owner_id, 'the board passes to the team owner');
        $this->assertTrue(Task::whereKey($task->id)->exists());
        $this->assertTrue(TaskComment::whereKey($ownerComment->id)->exists());
        $this->assertNull($editorComment->fresh()->user_id);
        $this->assertSame('Former member', $editorComment->fresh()->authorName());
        $this->assertSame('Former member', TaskActivity::where('task_id', $task->id)->sole()->authorName());
        $this->assertTrue(AuditEvent::where('team_id', $f->team->id)->where('what', 'like', '%account was deleted%1 board passed%')->exists());

        Livewire::actingAs($f->owner)->test(TaskDetail::class)->call('openTask', $task->id)
            ->assertOk()->assertSee('Former member')->assertSee('Editor says')->assertSee('Owner says');
    }

    public function test_only_the_members_own_inbox_is_deleted(): void
    {
        Storage::fake('local');
        $f = $this->teamFixture();
        $inbox = app(InboxLists::class)->for($f->editor, $f->team);
        $private = $inbox->tasks()->create(['title' => 'Private note', 'status' => 'todo']);
        Storage::disk('local')->put("task-files/{$f->team->id}/{$private->id}/a.txt", 'x');
        $private->attachments()->create(['user_id' => $f->editor->id, 'path' => "task-files/{$f->team->id}/{$private->id}/a.txt", 'name' => 'a.txt', 'mime' => 'text/plain', 'size' => 1]);
        $ownerInbox = app(InboxLists::class)->for($f->owner, $f->team);

        app(DeletesUsers::class)->delete($f->editor->fresh());

        $this->assertFalse(TaskList::whereKey($inbox->id)->exists());
        $this->assertFalse(Task::whereKey($private->id)->exists());
        Storage::disk('local')->assertMissing("task-files/{$f->team->id}/{$private->id}/a.txt");
        $this->assertTrue(TaskList::whereKey($ownerInbox->id)->exists());
        $this->assertTrue(TaskList::whereKey($f->list->id)->exists());
    }

    public function test_deleting_a_team_removes_its_attachment_files(): void
    {
        Storage::fake('local');
        $f = $this->teamFixture();
        Storage::disk('local')->put("task-files/{$f->team->id}/{$f->task->id}/a.txt", 'x');
        Storage::disk('local')->put("task-files/{$f->outsider->currentTeam->id}/1/b.txt", 'y');

        app(DeletesTeams::class)->delete($f->team);

        Storage::disk('local')->assertMissing("task-files/{$f->team->id}/{$f->task->id}/a.txt");
        Storage::disk('local')->assertExists("task-files/{$f->outsider->currentTeam->id}/1/b.txt");
    }
}
