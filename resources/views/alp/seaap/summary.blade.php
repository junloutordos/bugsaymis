<!doctype html><html><head><meta charset="utf-8">@include('alp.seaap.style')</head><body>
<div class="page-body">
<h1>{{ strtoupper($report['title']) }}</h1>
<div class="meta">{{ $period->term?->name }}, S.Y. {{ $period->schoolYear?->name }}</div>
@php $means = array_merge(array_keys(config('seaap.dimensions')), ['overall']); @endphp
<table>
<thead><tr>@foreach($report['columns'] as $col)<th class="{{ $col['numeric'] ? 'num' : '' }}">{{ $col['label'] }}</th>@endforeach</tr></thead>
<tbody>
@forelse($report['rows'] as $row)
<tr>@foreach($report['columns'] as $col)<td class="{{ $col['numeric'] ? 'num' : '' }}">{{ in_array($col['key'], $means, true) ? (is_numeric($row[$col['key']]) ? number_format($row[$col['key']], 2) : '—') : $row[$col['key']] }}</td>@endforeach</tr>
@empty
<tr><td colspan="{{ count($report['columns']) }}" class="num note">No club members were included in this evaluation.</td></tr>
@endforelse
<tr class="strong">@foreach($report['columns'] as $col)<td class="{{ $col['numeric'] ? 'num' : '' }}">{{ $report['totals'][$col['key']] ?? '' }}</td>@endforeach</tr>
</tbody>
</table>
<div class="footer">Scale: 5 Always, 4 Often, 3 Sometimes, 2 Seldom, 1 Rarely. In accordance with BOT Resolution No. 2025-06-163. Printed from Atlas on {{ now()->format('F j, Y g:i A') }}.</div>
</div>
</body></html>
