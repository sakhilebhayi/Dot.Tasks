<?php

namespace App\Livewire\Tasks;

use App\Events\TaskEscalated;
use App\Models\TaskEscalationProposal;
use App\Services\AuditLog;
use App\Services\NotificationPreferences;
use App\Services\Notify\NotifyClient;
use App\Support\EssentialCron;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

class EscalationQueue extends Component
{
    public ?int $rejectingProposalId = null;

    public string $rejectReason = '';

    #[Computed]
    public function pendingProposals(): Collection
    {
        $team = auth()->user()->currentTeam;

        if (! $team) {
            return collect();
        }

        // Scoped to the current team (tenant boundary) AND to lists the user
        // owns (only the list owner may act on a proposal, see
        // TaskPolicy::escalate()).
        return TaskEscalationProposal::where('status', 'pending')
            ->whereHas('task', fn ($task) => $task->forTeam($team)
                ->whereHas('taskList', fn ($list) => $list->where('owner_id', auth()->id())))
            ->with('task.taskList')
            ->latest()
            ->get();
    }

    public function approve(int $proposalId): void
    {
        $proposal = TaskEscalationProposal::find($proposalId);

        // Also gone if its task has since been archived, deleted or moved onto an archived board.
        if (! $proposal || ! $proposal->task) {
            return;
        }

        $this->authorize('escalate', $proposal->task);

        if ($proposal->status !== 'pending') {
            return;
        }

        // EA-5 (Q-03): the decision is claimed with one conditional update, so two admins pressing at once cannot both
        // win: the loser changes nothing and sends nothing.
        $claimed = DB::transaction(function () use ($proposal) {
            $won = TaskEscalationProposal::whereKey($proposal->id)->where('status', 'pending')->update([
                'status' => 'approved',
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]) === 1;

            if ($won) {
                $proposal->task->update(['escalated_at' => now()]);
            }

            return $won;
        });

        if (! $claimed) {
            unset($this->pendingProposals);

            return;
        }

        TaskEscalated::dispatch($proposal->task);

        AuditLog::record($proposal->task->taskList->team_id, 'decided', 'Approved the escalation of the task "'.$proposal->task->title.'"');

        // There is no in-app notification for an escalation. The email goes to the person whose task it is,
        // unless they are the one approving it, have left the team, or turned the email off.
        $assignee = $proposal->task->assignee;
        if ($assignee && $assignee->id !== auth()->id()
            && $assignee->belongsToTeam($proposal->task->taskList->team)
            && app(NotificationPreferences::class)->wants($assignee, 'escalated', 'email')) {
            app(NotifyClient::class)->taskEscalated($proposal->task, $proposal, $assignee);
        }

        unset($this->pendingProposals);
    }

    public function promptReject(int $proposalId): void
    {
        $proposal = TaskEscalationProposal::find($proposalId);

        // Also gone if its task has since been archived, deleted or moved onto an archived board.
        if (! $proposal || ! $proposal->task) {
            return;
        }

        $this->authorize('escalate', $proposal->task);

        $this->rejectingProposalId = $proposalId;
        $this->rejectReason = '';
    }

    public function cancelReject(): void
    {
        $this->rejectingProposalId = null;
        $this->rejectReason = '';
    }

    public function confirmReject(int $proposalId): void
    {
        $proposal = TaskEscalationProposal::find($proposalId);

        // Also gone if its task has since been archived, deleted or moved onto an archived board.
        if (! $proposal || ! $proposal->task) {
            return;
        }

        $this->authorize('escalate', $proposal->task);

        if ($proposal->status !== 'pending') {
            return;
        }

        if (trim($this->rejectReason) === '') {
            return;
        }

        $won = TaskEscalationProposal::whereKey($proposal->id)->where('status', 'pending')->update([
            'status' => 'rejected',
            'rejected_reason' => $this->rejectReason,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]) === 1;

        if (! $won) {
            $this->rejectingProposalId = null;
            $this->rejectReason = '';
            unset($this->pendingProposals);

            return;
        }

        AuditLog::record($proposal->task->taskList->team_id, 'decided', 'Rejected the escalation of the task "'.$proposal->task->title.'"');

        $this->rejectingProposalId = null;
        $this->rejectReason = '';
        unset($this->pendingProposals);
    }

    public function render(): View
    {
        return view('livewire.tasks.escalation-queue', [
            'detectionPaused' => EssentialCron::isPaused('tasks:detect-escalation-candidates'),
        ]);
    }
}
