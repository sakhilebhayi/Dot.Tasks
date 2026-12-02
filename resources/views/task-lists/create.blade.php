<x-app-layout title="New board">
    <div class="page narrow">
        <div class="page-head">
            <div>
                <a class="crumb" href="{{ route('dashboard') }}"><x-icon name="back" /> Overview</a>
                <h1>New board</h1>
            </div>
        </div>
        <form class="panel" action="{{ route('task-lists.store') }}" method="POST" style="max-width:520px">
            @csrf
            <div class="field">
                <label for="task-lists-create-name">Name</label>
                <input class="input" id="task-lists-create-name" name="name" type="text" placeholder="e.g. Monthly operations" value="{{ old('name') }}" required>
                @error('name')<p class="error">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="task-lists-create-description">Description (optional)</label>
                <textarea class="textarea" id="task-lists-create-description" name="description" rows="3" placeholder="What is this board for?">{{ old('description') }}</textarea>
            </div>
            <fieldset class="field" style="border:0;padding:0" x-data="{ selected: '{{ old('color', '#1c7c54') }}' }">
                <legend class="label" style="padding:0;margin-bottom:6px">Colour</legend>
                <input type="hidden" name="color" :value="selected">
                <div style="display:flex;gap:6px">
                    {{-- EA-8 (U-02, A-03): named colours, 28 px to press, and the unselected ones keep their colour (the old :style gave them style="false"). --}}
                    @foreach(['#1c7c54' => 'Green', '#2f6db5' => 'Blue', '#8a5a00' => 'Amber', '#be2a23' => 'Red', '#5e605a' => 'Grey', '#171815' => 'Ink'] as $swatch => $swatchName)
                        <button type="button" @click="selected = '{{ $swatch }}'" :aria-pressed="selected === '{{ $swatch }}'" aria-label="Colour {{ $swatchName }}"
                                style="width:28px;height:28px;min-width:28px;border:0;border-radius:4px;background:{{ $swatch }}"
                                :style="selected === '{{ $swatch }}' ? { outline: '2px solid var(--text)', outlineOffset: '2px' } : {}"></button>
                    @endforeach
                </div>
            </fieldset>
            <button type="submit" class="btn primary">Create board</button>
        </form>
    </div>
</x-app-layout>
