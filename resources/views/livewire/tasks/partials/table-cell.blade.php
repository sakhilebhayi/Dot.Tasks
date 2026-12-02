<span role="cell" @class(['cell', 'cell-opt' => $column !== 'due'])>
    @switch($column)
        @case('status')
            @can('move', $task)
                {{-- EA-5 (P-04): only the chosen option is sent; the rest come from the one shared list when the control is used. --}}
                <select class="select bare" data-lazy="status" aria-label="Status of {{ $task->title }}" wire:change="saveCell({{ $task->id }}, 'status', $event.target.value)">
                    @php $chosen = $this->columns->firstWhere('id', $task->status_id); @endphp
                    @if($chosen)<option value="{{ $chosen->id }}" selected>{{ $chosen->name }}</option>@endif
                </select>
            @else
                {{ $this->columns->firstWhere('id', $task->status_id)?->name }}
            @endcan
            @break
        @case('assignee')
            @can('assign', $task)
                <select class="select bare" data-lazy="assignee" aria-label="Person on {{ $task->title }}" wire:change="saveCell({{ $task->id }}, 'assignee', $event.target.value)">
                    @php $person = $task->assignee_id ? $this->members->firstWhere('id', $task->assignee_id) : null; @endphp
                    @if($person)<option value="{{ $person->id }}" selected>{{ $person->name }}</option>@else<option value="" selected>Nobody</option>@endif
                </select>
            @else
                {{ $task->assignee?->name ?? 'Nobody' }}
            @endcan
            @break
        @case('priority')
            @can('update', $task)
                <select class="select bare" data-lazy="priority" aria-label="Priority of {{ $task->title }}" wire:change="saveCell({{ $task->id }}, 'priority', $event.target.value)">
                    <option value="{{ $task->priority }}" selected>{{ ucfirst($task->priority) }}</option>
                </select>
            @else
                {{ ucfirst($task->priority) }}
            @endcan
            @break
        @case('due')
            @can('update', $task)
                <input @class(['ghost-input', 'overdue' => $task->isOverdue()]) type="date" aria-label="Due date of {{ $task->title }}" value="{{ $task->due_date?->toDateString() }}" wire:change="saveCell({{ $task->id }}, 'due_date', $event.target.value)">
            @else
                <x-task-due :task="$task" />
            @endcan
            @break
        @case('labels')
            @foreach($task->labels as $chip)
                <x-label-chip :label="$chip" />
            @endforeach
            @break
        @default
            @if(str_starts_with($column, 'f'))
                {{ $task->fieldValues->firstWhere('task_field_id', (int) substr($column, 1))?->value }}
            @endif
            @break
        @case('estimate')
            @can('update', $task)
                <input class="ghost-input num" type="number" min="0" aria-label="Estimate in minutes for {{ $task->title }}" value="{{ $task->estimated_minutes }}" placeholder="min" wire:change="saveCell({{ $task->id }}, 'estimated_minutes', $event.target.value)">
            @else
                <span class="num">{{ $task->estimated_minutes ? $task->estimated_minutes.'m' : '' }}</span>
            @endcan
            @break
    @endswitch
</span>
