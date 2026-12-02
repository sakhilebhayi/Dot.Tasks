<?php

namespace App\Livewire;

use App\Models\AuditEvent;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The business's audit log, for those who answer for it. There is nothing here to edit. */
class AuditTrail extends Component
{
    use WithPagination;

    #[Url(as: 'action')]
    public string $action = '';

    #[Url(as: 'person')]
    public string $person = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url(as: 'q')]
    public string $search = '';

    public function mount(): void
    {
        $team = auth()->user()->currentTeam;
        abort_unless($team && auth()->user()->hasTeamPermission($team, 'delete'), 403);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    /** @return array{action: string, person: string, from: string, to: string, search: string} */
    public function filters(): array
    {
        $date = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';

        return [
            'action' => $this->action,
            'person' => $this->person,
            'from' => $date($this->from),
            'to' => $date($this->to),
            'search' => $this->search,
        ];
    }

    public function render(): View
    {
        $team = auth()->user()->currentTeam;
        $base = AuditEvent::where('team_id', $team->id);

        return view('livewire.audit-trail', [
            'events' => (clone $base)->with('user')->filtered($this->filters())->latest('id')->paginate(50),
            'actions' => (clone $base)->distinct()->orderBy('action')->pluck('action'),
            'people' => (clone $base)->whereNotNull('user_id')->distinct()->pluck('user_name', 'user_id')->sort(),
            'filtered' => array_filter($this->filters(), fn ($value) => $value !== '') !== [],
        ]);
    }
}
