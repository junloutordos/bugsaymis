<!doctype html><html><head><meta charset="utf-8"><style>
*{box-sizing:border-box}body{font-family:DejaVu Sans,sans-serif;font-size:8pt;color:#000}
.page-body{padding:6px 12.7mm 10px}
h1{text-align:center;font-size:14pt;margin:0 0 3px}
.meta{text-align:center;color:#475569;margin-bottom:12px;font-size:9pt}
table{width:100%;border-collapse:collapse}th,td{border:.6px solid #64748b;padding:4px;vertical-align:top}th{background:#eef2ff;text-align:left}
.no-data{text-align:center;color:#888;padding:16px}
.muted{color:#64748b}
.footer{margin-top:14px;border-top:1px solid #111;padding-top:4px;font-size:7pt;text-align:right;color:#555}
</style></head><body>
<div class="page-body">
<h1>ALP NOTICES REGISTER</h1>
<div class="meta">S.Y. {{ $schoolYearName }} | {{ count($notices) }} notice(s)@if($filterLabel) | Filtered: {{ $filterLabel }}@endif</div>
@php
    $label = ['class_suspension' => 'Class suspension', 'schedule_change' => 'Schedule change', 'memo' => 'Memo', 'advisory' => 'Advisory', 'announcement' => 'Announcement'];
    $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('M j, Y') : '';
@endphp
<table><thead><tr><th style="width:4%">#</th><th style="width:10%">Date issued</th><th style="width:11%">Memo no.</th><th style="width:10%">Type</th><th>Title</th><th style="width:15%">Effective</th><th style="width:15%">Club(s)</th><th style="width:15%">Attachments</th><th style="width:8%">Status</th></tr></thead><tbody>
@forelse($notices as $n)
<tr>
  <td>{{ $loop->iteration }}</td>
  <td>{{ $d($n['date_issued']) }}</td>
  <td>{{ $n['memo_no'] }}</td>
  <td>{{ $label[$n['category']] ?? $n['category'] }}</td>
  <td><strong>{{ $n['title'] }}</strong>@if($n['issued_by'])<br><span class="muted">Issued by {{ $n['issued_by'] }}</span>@endif</td>
  <td>@if($n['effective_from']){{ $d($n['effective_from']) }}@if($n['effective_to'] && $n['effective_to'] !== $n['effective_from']) &ndash; {{ $d($n['effective_to']) }}@endif @else &mdash; @endif</td>
  <td>@if($n['audience'] === 'all')All ALP clubs @else {{ collect($n['clubs'])->pluck('name')->implode(', ') }} @endif</td>
  <td>@forelse($n['files'] as $f){{ $f['name'] }}<br>@empty <span class="muted">None</span>@endforelse</td>
  <td>{{ ucfirst($n['status']) }}@if($n['status'] === 'archived' && $n['archive_reason'])<br><span class="muted">{{ $n['archive_reason'] }}</span>@endif</td>
</tr>
@empty
<tr><td colspan="9" class="no-data">No notices match these filters.</td></tr>
@endforelse
</tbody></table>
<div class="footer">Printed from Atlas &bull; {{ now()->format('m/d/Y g:i A') }}</div>
</div>
</body></html>
