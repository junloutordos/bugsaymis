@php($fmt = fn ($type, $value) => \App\Services\SCM\ScmDocumentTables::format($type, $value))
@php($cls = fn ($c) => $c['align'] === 'right' ? 'r' : ($c['align'] === 'center' ? 'c' : 'l'))
@foreach ($tables as $t)
  @if (! empty($t['title']))<div class="tbl-title">{{ $t['title'] }}</div>@endif
  <table class="grid {{ ! empty($t['dense']) ? 'dense' : '' }}">
    <thead>
      <tr>@foreach ($t['columns'] as $c)<th class="{{ $cls($c) }}">{{ $c['label'] }}</th>@endforeach</tr>
      @if (! empty($t['subheader']))
        <tr class="subhead">@foreach ($t['columns'] as $c)<td class="{{ $cls($c) }}">{{ $t['subheader'][$c['key']] ?? '' }}</td>@endforeach</tr>
      @endif
    </thead>
    <tbody>
      @forelse ($t['rows'] as $r)
        @if (isset($r['_heading']))
          <tr class="heading"><td colspan="{{ count($t['columns']) }}">{{ $r['_heading'] }}</td></tr>
        @else
          <tr class="{{ $loop->even ? 'alt' : '' }}">@foreach ($t['columns'] as $c)@php($tag = $r['_tags'][$c['key']] ?? null)<td class="{{ $cls($c) }}" @if ($tag) style="background-color:{{ $tag['bg'] }};" @endif>@if ($tag)<div style="font-size:4.8pt; font-weight:bold; color:{{ $tag['fg'] }}; letter-spacing:0.2pt;">{{ $tag['code'] }}</div>@endif{{ $fmt($c['type'], $r[$c['key']] ?? null) }}</td>@endforeach</tr>
        @endif
      @empty
        <tr><td colspan="{{ count($t['columns']) }}" class="c">None</td></tr>
      @endforelse
    </tbody>
  </table>
  @foreach ($t['legend'] ?? [] as $g)<div class="notes"><b>{{ $g['group'] }}:</b> @foreach ($g['items'] as $i)<span style="background-color:{{ $i['bg'] }}; color:{{ $i['fg'] }}; font-weight:bold;">&nbsp;{{ $i['code'] }}&nbsp;</span> {{ $i['name'] }}&nbsp;&nbsp; @endforeach</div>@endforeach
  @foreach ($t['notes'] ?? [] as $note)<div class="notes">{{ $note }}</div>@endforeach
@endforeach
