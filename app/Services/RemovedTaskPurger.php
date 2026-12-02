<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Hard-deletes tasks that have been soft-deleted since before a cutoff.
 *
 * Raw table queries on purpose: this runs from the console, across every team,
 * and must see (and be able to delete) deleted rows with no model scope or event
 * in the way.
 *
 * Why the guards exist: tasks.parent_id cascades on delete, so removing a parent
 * would silently delete live subtasks, and tasks.recurrence_parent_id is set null,
 * which would rewrite live tasks. Neither may happen, so:
 *  - a task past the cutoff is purged together with ALL its subtasks (they are
 *    deleted too, whatever their own age, and cannot outlive it);
 *  - if anything beneath it is still live (not deleted), it is kept, and so is
 *    every ancestor of that live task, until the next run finds it gone;
 *  - if a live task still points at it (or at one of its subtasks) as the head of a
 *    recurring series, it is kept too.
 * What hangs off a purged task (comments, label links, dependency links, escalation
 * proposals, AI logs) goes with it through the existing foreign keys; labels and
 * users are never touched. A live task blocked by a purged one simply loses that link.
 *
 * Idempotent. A dry run executes the same deletes in a transaction and rolls it
 * back, so its counts are exactly what a real run would delete.
 */
class RemovedTaskPurger
{
    private const CHUNK = 500;

    /** @return array{purged: array{tasks: int, comments: int}, kept: array{live_subtasks: int, series_heads: int}} */
    public function purge(CarbonInterface $cutoff, bool $dryRun = false): array
    {
        $purged = ['tasks' => 0, 'comments' => 0];
        $kept = ['live_subtasks' => 0, 'series_heads' => 0];
        $files = [];
        $tombstones = [];

        DB::beginTransaction();
        try {
            $candidates = DB::table('tasks')->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

            foreach ($candidates as $id) {
                if (! DB::table('tasks')->where('id', $id)->exists()) {
                    continue; // already purged with an ancestor
                }

                $subtree = $this->subtree($id);

                if (DB::table('tasks')->whereIn('id', $subtree)->whereNull('deleted_at')->exists()) {
                    $kept['live_subtasks']++;

                    continue;
                }

                if ($this->anyLiveTaskPointsAtSeriesHeadIn($subtree)) {
                    $kept['series_heads']++;

                    continue;
                }

                // EA-4 (A-04): what the company keeps when a task's own history goes with it.
                $root = DB::table('tasks')->where('id', $id)->first(['title', 'task_list_id', 'deleted_at']);
                $teamId = $root ? DB::table('task_lists')->where('id', $root->task_list_id)->value('team_id') : null;
                $commentsBefore = $purged['comments'];

                foreach (array_chunk($subtree, self::CHUNK) as $chunk) {
                    $purged['comments'] += DB::table('task_comments')->whereIn('task_id', $chunk)->count();
                    $files = [...$files, ...DB::table('task_attachments')->whereIn('task_id', $chunk)->pluck('path')];
                }

                // Leaves first, so no row is ever deleted out from under a child.
                foreach (array_chunk(array_reverse($subtree), self::CHUNK) as $chunk) {
                    DB::table('tasks')->whereIn('id', $chunk)->delete();
                }
                $purged['tasks'] += count($subtree);

                if ($teamId !== null) {
                    $tombstones[] = [(int) $teamId, 'Permanently removed the task "'.$root->title.'"'.(count($subtree) > 1 ? ' and '.(count($subtree) - 1).' subtasks' : '').' ('.($purged['comments'] - $commentsBefore).' comments and its history), deleted on '.substr((string) $root->deleted_at, 0, 10)];
                }
            }

            $dryRun ? DB::rollBack() : DB::commit();

            // After the commit: a row can come back from a rollback, and a file cannot.
            if (! $dryRun) {
                Storage::disk('local')->delete($files);

                // The rows are gone for good by now: a failure to write the record is reported, never undone.
                foreach ($tombstones as [$teamId, $what]) {
                    try {
                        AuditLog::record($teamId, 'purged', $what);
                    } catch (\Throwable $e) {
                        Log::error('A purged task could not be recorded in the audit log.', ['team_id' => $teamId, 'error' => class_basename($e)]);
                    }
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return ['purged' => $purged, 'kept' => $kept];
    }

    /**
     * The task and every task beneath it, in breadth-first order, whatever their state.
     *
     * @return list<int>
     */
    private function subtree(int $rootId): array
    {
        $found = [$rootId];
        $frontier = [$rootId];

        while ($frontier !== []) {
            $children = DB::table('tasks')->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id) => (int) $id)->diff($found)->values()->all();
            $found = [...$found, ...$children];
            $frontier = $children;
        }

        return $found;
    }

    /** @param list<int> $ids */
    private function anyLiveTaskPointsAtSeriesHeadIn(array $ids): bool
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            if (DB::table('tasks')->whereIn('recurrence_parent_id', $chunk)->whereNull('deleted_at')->exists()) {
                return true;
            }
        }

        return false;
    }
}
