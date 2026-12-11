<!doctype html><html><head><meta charset="utf-8"><style>
*{box-sizing:border-box}body{font-family:DejaVu Sans,sans-serif;font-size:8.5pt;color:#000}
.page-body{padding:6px 12.7mm 10px}
h1{text-align:center;font-size:14pt;margin:0 0 3px}
.meta{text-align:center;color:#475569;margin-bottom:14px;font-size:9pt}
table{width:100%;border-collapse:collapse}th,td{border:.6px solid #64748b;padding:4px}th{background:#eef2ff}
.num{text-align:right}.total td{font-weight:bold;background:#f1f5f9}
.no-data{text-align:center;color:#888;padding:16px}
.footer{margin-top:16px;border-top:1px solid #111;padding-top:4px;font-size:7pt;text-align:right;color:#555}
</style></head><body>
@php
$fmt = fn ($col, $v) => ! $col['numeric'] || ! is_numeric($v) ? $v : number_format($v, str_contains($col['label'], '₱') ? 2 : (str_contains($col['label'], '%') ? 1 : 0));
@endphp
<div class="page-body">
<h1>{{ strtoupper($report['title']) }}</h1>
<div class="meta">Alternative Learning Program | S.Y. {{ $schoolYearName }} | {{ count($report['rows']) }} {{ $report['unit'] ?? 'club' }}(s)</div>
<table><thead><tr><th>#</th>@foreach($report['columns'] as $col)<th>{{ $col['label'] }}</th>@endforeach</tr></thead><tbody>
@forelse($report['rows'] as $row)<tr><td>{{ $loop->iteration }}</td>@foreach($report['columns'] as $col)<td class="{{ $col['numeric'] ? 'num' : '' }}">{{ $fmt($col, $row[$col['key']]) }}</td>@endforeach</tr>@empty
<tr><td colspan="{{ count($report['columns']) + 1 }}" class="no-data">{{ $report['empty'] ?? 'No clubs found for this school year' }}.</td></tr>@endforelse
@if($report['totals'])<tr class="total"><td></td>@foreach($report['columns'] as $col)<td class="{{ $col['numeric'] ? 'num' : '' }}">{{ $fmt($col, $report['totals'][$col['key']] ?? '') }}</td>@endforeach</tr>@endif
</tbody></table>
<div class="footer">Printed from Atlas &bull; {{ now()->format('m/d/Y g:i A') }}</div>
</div>
</body></html>
