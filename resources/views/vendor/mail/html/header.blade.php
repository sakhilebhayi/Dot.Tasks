@props(['url'])
{{-- A text wordmark, never an image (EA-3 E-14): Laravel's stock logo can never appear, whatever APP_NAME says. --}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">{{ in_array(trim(strip_tags($slot)), ['', 'Laravel'], true) ? 'Dot.Tasks' : trim(strip_tags($slot)) }}</a>
</td>
</tr>
