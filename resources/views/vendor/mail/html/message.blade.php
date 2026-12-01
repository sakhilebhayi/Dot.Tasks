<x-mail::layout>
{{-- Header: the wordmark as text (EA-3 E-14) --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
{{ __('Sent by Dot.Tasks, part of the Dot ecosystem by InfoDot.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
