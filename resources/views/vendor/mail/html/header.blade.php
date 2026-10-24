@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') }}/images/atlas-logo-compact.png" class="logo" alt="Atlas" height="28">
</a>
</td>
</tr>
