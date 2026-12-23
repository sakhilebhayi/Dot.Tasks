<div>
    <form class="audit-filters" role="search" aria-label="Filter the audit log" wire:submit.prevent style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin-bottom:12px">
        <label style="display:grid;gap:4px">
            <span class="label">What happened</span>
            <select class="select" wire:model.live="action">
                <option value="">Anything</option>
                @foreach($actions as $name)
                    <option value="{{ $name }}">{{ ucfirst($name) }}</option>
                @endforeach
            </select>
        </label>
        <label style="display:grid;gap:4px">
            <span class="label">Who</span>
            <select class="select" wire:model.live="person">
                <option value="">Anyone</option>
                <option value="system">InfoDot or a scheduled job</option>
                @foreach($people as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <label style="display:grid;gap:4px">
            <span class="label">From</span>
            <input class="input" type="date" wire:model.live="from">
        </label>
        <label style="display:grid;gap:4px">
            <span class="label">To</span>
            <input class="input" type="date" wire:model.live="to">
        </label>
        <label style="display:grid;gap:4px">
            <span class="label">Words</span>
            <input class="dsr-filter" type="search" wire:model.live.debounce.400ms="search" placeholder="A name or a board">
        </label>
        <a class="btn" href="{{ route('tasks.audit.export', array_filter(['action' => $action, 'person' => $person, 'from' => $from, 'to' => $to, 'q' => $search])) }}">Download as CSV</a>
    </form>

    @if($events->isEmpty())
        <div class="empty">
            @if($filtered)
                <p>Nothing matches those filters.</p>
            @else
                <p>Nothing recorded yet.</p>
                <p>Changes to boards, rules, members, sign-ins and exports appear here.</p>
            @endif
        </div>
    @else
        <div class="rows">
            @foreach($events as $event)
                <div class="row" wire:key="event-{{ $event->id }}">
                    <div class="row-main">
                        <b style="white-space:normal">{{ $event->what }}</b>
                        <span>{{ $event->user?->name ?? $event->user_name ?? 'Scheduled job' }}@if($event->ip) · {{ $event->ip }}@endif</span>
                    </div>
                    <time datetime="{{ $event->created_at->toIso8601String() }}" style="color:var(--muted);font-size:var(--dot-text-caption-size);white-space:nowrap">{{ $event->created_at->timezone(auth()->user()->currentTeam->timezone ?? config('app.timezone'))->format('j M Y, H:i') }}</time>
                </div>
            @endforeach
        </div>
        <div style="margin-top:12px">{{ $events->links() }}</div>
    @endif
</div>
