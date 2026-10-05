@php($fmt = fn ($type, $value) => \App\Services\SCM\ScmDocumentTables::format($type, $value))
@php($cls = fn ($c) => $c['align'] === 'right' ? 'r' : ($c['align'] === 'center' ? 'c' : 'l'))
@foreach ($tables as $t)
  @if (! empty($t['title']))<div class="tbl-title">{{ $t['title'] }}</div>@endif
  <table class="grid {{ ! empty($t['dense']) ? 'dense' : '' }}">
    <thead>
      <tr>@foreach ($t['columns'] as $c)<th class="{{ $cls($c) }}">{{ $c['label'] }}</th>@endforeach</tr>
    </thead>
    <tbody>
      @forelse ($t['rows'] as $r)
        @if (isset($r['_heading']))
          <tr class="heading"><td colspan="{{ count($t['columns']) }}">{{ $r['_heading'] }}</td></tr>
        @else
          <tr class="{{ $loop->even ? 'alt' : '' }}">@foreach ($t['columns'] as $c)<td class="{{ $cls($c) }}">{{ $fmt($c['type'], $r[$c['key']] ?? null) }}</td>@endforeach</tr>
        @endif
      @empty
        <tr><td colspan="{{ count($t['columns']) }}" class="c">None</td></tr>
      @endforelse
    </tbody>
  </table>
  @foreach ($t['notes'] ?? [] as $note)<div class="notes">{{ $note }}</div>@endforeach
@endforeach
