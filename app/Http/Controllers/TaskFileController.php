<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Services\AuditLog;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TaskFileController extends Controller
{
    /** Always a download: a file somebody uploaded never runs as a page on this site. */
    public function show(Task $task, TaskAttachment $attachment): StreamedResponse
    {
        $this->authorize('view', $task);
        abort_unless($attachment->task_id === $task->id, 404);

        // EA-4 (A-05): who took a file away, from where (address and browser are written with the row).
        if ($task->taskList && ! $task->taskList->is_inbox) {
            AuditLog::record($task->taskList->team_id, 'downloaded', 'Downloaded the file "'.$attachment->name.'" from the task "'.$task->title.'"');
        }

        return Storage::disk('local')->download($attachment->path, $attachment->name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
