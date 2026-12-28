<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\TaskList;
use App\Models\Team;
use App\Models\User;
use App\Support\TaskLink;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work contract 0.4 in Dot.Tasks: a process step in InfoDot becomes a task here.
 *
 * The task is made for the person who started the run, in the business the pass names, on that business's "Processes"
 * board, with the step's assignee, due date and checklist. The person's own permission decides: someone who may not add
 * tasks in that business here is refused, and InfoDot shows the refusal on the step.
 *
 * A person or business InfoDot knows but this platform has not met yet is brought in the way signing in would: the
 * account is made from InfoDot's answer and joined to the companies InfoDot lists (FollowInfoDotContext).
 *
 * The step's source is unique on tasks, so the same step sent twice returns the task already made, including one that
 * was deleted (reported as cancelled).
 */
class TasksWorkReceiver implements WorkReceiver
{
    /** The board process steps land on, one per business, made the first time one arrives. */
    public const BOARD = 'Processes';

    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        $existing = Task::withTrashed()->where('source', $order->source)->first();

        if ($existing !== null) {
            return self::receipt($existing);
        }

        $requester = $this->person($order->requestedBy);
        $team = Team::where('infodot_team_uuid', $order->companyUuid)->first();

        if ($team === null) {
            throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
        }

        if ($requester === null || ! $requester->belongsToTeam($team) || ! $requester->hasTeamPermission($team, 'create')) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        $assignee = null;

        if ($order->assigneeUuid !== null) {
            $assignee = $this->person($order->assigneeUuid);

            if ($assignee === null || ! $assignee->belongsToTeam($team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_IN_COMPANY);
            }
        }

        try {
            $task = DB::transaction(function () use ($order, $team, $requester, $assignee) {
                // One at a time for each business, or two first steps would each make the board.
                Team::whereKey($team->id)->lockForUpdate()->value('id');
                $board = TaskList::where('team_id', $team->id)->where('is_inbox', false)->where('name', self::BOARD)->first()
                    ?? TaskList::create(['team_id' => $team->id, 'owner_id' => $requester->id, 'name' => self::BOARD,
                        'description' => 'Tasks that come from the business processes in InfoDot. Finishing one here ticks its step there.']);

                $task = new Task([
                    'task_list_id' => $board->id,
                    'assignee_id' => $assignee?->id,
                    'title' => $order->title,
                    'description' => $order->instructions,
                    'status' => 'todo',
                    'priority' => 'medium',
                    'due_date' => $order->dueOn,
                    'creator_id' => $requester->id,
                ]);
                $task->forceFill([
                    'source' => $order->source,
                    'source_url' => $order->link,
                    'source_label' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
                ])->save();

                foreach ($order->checklist as $i => $item) {
                    TaskChecklistItem::create(['task_id' => $task->id, 'title' => Str::limit($item, 255, ''), 'sort_order' => $i]);
                }

                return $task;
            });
        } catch (UniqueConstraintViolationException) {
            // The same step arrived twice at once: the other request made the task.
            return self::receipt(Task::withTrashed()->where('source', $order->source)->firstOrFail());
        }

        return self::receipt($task);
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        $found = [];

        Task::withTrashed()->whereIn('source', $sources)
            ->whereHas('taskList', fn ($q) => $q->withoutGlobalScopes()->where('team_id', $team->id))
            ->get()
            ->each(function (Task $task) use (&$found) {
                $found[(string) $task->source] = self::receipt($task);
            });

        return $found;
    }

    /** Where a task stands, in the contract's words. */
    public static function receipt(Task $task): WorkReceipt
    {
        $status = match (true) {
            $task->trashed() => WorkReceipt::CANCELLED,
            $task->status === 'done' => WorkReceipt::DONE,
            in_array($task->status, ['in_progress', 'review'], true) => WorkReceipt::STARTED,
            default => WorkReceipt::OPEN,
        };

        $doneBy = $status === WorkReceipt::DONE && $task->completed_by !== null
            ? User::whereKey($task->completed_by)->value('infodot_user_uuid')
            : null;

        return new WorkReceipt(
            ref: (string) $task->id,
            status: $status,
            url: $task->trashed() ? null : TaskLink::to($task),
            doneByUuid: is_string($doneBy) && $doneBy !== '' ? $doneBy : null,
            doneAt: $status === WorkReceipt::DONE ? $task->completed_at?->toIso8601String() : null,
        );
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}
