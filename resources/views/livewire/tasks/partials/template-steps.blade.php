{{-- T7: what a template adds, readable before Use. --}}
@if(count($subtasks) || count($checklist))
    <details class="tpl-steps">
        <summary><x-icon name="chevron" /> What it adds</summary>
        @if(count($subtasks))
            <p class="tpl-steps-head">Subtasks</p>
            <ol>
                @foreach($subtasks as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        @endif
        @if(count($checklist))
            <p class="tpl-steps-head">Checklist</p>
            <ul>
                @foreach($checklist as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
        @endif
    </details>
@endif
