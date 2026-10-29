<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8.5pt; color: #0f172a; }
    .page-body { padding: 0 12mm; }
    h1 { font-size: 12pt; text-align: center; margin: 3mm 0 0; letter-spacing: 0.3pt; }
    .sub { text-align: center; font-size: 9.5pt; margin: 1mm 0 1mm; color: #334155; }
    .meta { text-align: center; font-size: 8pt; color: #64748b; margin-bottom: 4mm; }
    h2 { font-size: 9.5pt; margin: 5mm 0 1.5mm; padding-bottom: 0.8mm; border-bottom: 0.6pt solid #1e293b; color: #1e293b; }
    table.kpi { width: 100%; border-collapse: separate; border-spacing: 2mm 0; margin: 0 -2mm; }
    table.kpi td { border: 0.6pt solid #cbd5e1; padding: 2mm 2.5mm; width: 16.6%; vertical-align: top; }
    .kn { font-size: 15pt; font-weight: bold; color: #0f172a; }
    .kl { font-size: 7pt; color: #64748b; }
    table.grid { width: 100%; border-collapse: collapse; }
    table.grid th { background: #1e293b; color: #fff; font-size: 7.5pt; text-align: left; padding: 1.5mm 1.6mm; }
    table.grid td { border-bottom: 0.4pt solid #e2e8f0; padding: 1.3mm 1.6mm; font-size: 8pt; vertical-align: top; }
    .c { text-align: center; }
    .r { text-align: right; }
    .badge { font-size: 7pt; font-weight: bold; padding: 0.3mm 1.6mm; border: 0.5pt solid; }
    .b-advance { color: #0f766e; border-color: #99d5cc; background: #f0fdfa; }
    .b-on_time { color: #1d4ed8; border-color: #bfdbfe; background: #eff6ff; }
    .b-late { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    .b-excused { color: #475569; border-color: #cbd5e1; background: #f8fafc; }
    .h-consistently_early { color: #0f766e; } .h-usually_late { color: #b91c1c; } .h-occasionally_late { color: #b45309; }
    .muted { color: #64748b; }
    .note { font-size: 7.5pt; color: #64748b; margin-top: 2mm; }
    .two td.col { width: 50%; vertical-align: top; padding-right: 4mm; }
  </style>
</head>
<body>
@php
  $k = $report['kpis'];
  $fmt = fn ($iso) => \Carbon\Carbon::parse($iso)->timezone('Asia/Manila')->format('M d, Y g:i A');
  $pct = fn ($v) => rtrim(rtrim(number_format($v, 1), '0'), '.').'%';
@endphp
<div class="page-body">
  <h1>PLOTTING MONITORING REPORT</h1>
  <div class="sub">Weekly Assessment Tracker &middot; {{ $report['period']['label'] }} &middot; SY {{ $schoolYear }}</div>
  <div class="meta">{{ $scopeLabel }} &middot; Deadline: 12:00 NN on the Wednesday before the implementation week &middot; Advance = plotted {{ $rules['advance'] }}+ days before the deadline</div>

  <table class="kpi"><tr>
    <td><div class="kn">{{ $k['countable'] }}</div><div class="kl">Plots counted</div></td>
    <td><div class="kn">{{ $pct($k['advance_pct']) }}</div><div class="kl">In advance</div></td>
    <td><div class="kn">{{ $pct($k['on_time_pct']) }}</div><div class="kl">On time</div></td>
    <td><div class="kn">{{ $pct($k['late_pct']) }}</div><div class="kl">Late</div></td>
    <td><div class="kn">{{ $k['teachers_complete'] }}/{{ $k['teachers_with_sections'] }}</div><div class="kl">Plotted all their sections</div></td>
    <td><div class="kn">{{ $k['excused'] }}</div><div class="kl">Revision / admin (not counted)</div></td>
  </tr></table>

  <h2>Teacher summary</h2>
  <table class="grid">
    <tr>
      <th width="23%">Teacher</th><th width="6%" class="c">Plots</th><th width="7%" class="c">Advance</th><th width="7%" class="c">On time</th><th width="6%" class="c">Late</th>
      <th width="7%" class="c">Rev/Adm</th><th width="7%" class="c">% Late</th><th width="13%">Habit</th><th width="10%" class="c">Sections plotted</th><th width="14%">Last plotted</th>
    </tr>
    @forelse($report['teachers'] as $t)
      <tr>
        <td>{{ $t['name'] }}</td>
        <td class="c">{{ $t['total'] }}</td><td class="c">{{ $t['advance'] }}</td><td class="c">{{ $t['on_time'] }}</td>
        <td class="c">{{ $t['late'] }}</td><td class="c">{{ $t['excused'] }}</td>
        <td class="c">{{ $t['late'] + $t['advance'] + $t['on_time'] ? $pct($t['late_pct']) : '—' }}</td>
        <td class="h-{{ $t['habit'] }}">{{ $habits[$t['habit']] ?? $t['habit'] }}</td>
        <td class="c">
          @if($t['coverage']['sections_total'])
            {{ $t['coverage']['sections_plotted'] }}/{{ $t['coverage']['sections_total'] }}{{ $t['coverage']['complete'] ? '' : ' *' }}
          @else — @endif
        </td>
        <td>{{ $t['last_plotted_at'] ? $fmt($t['last_plotted_at']) : '—' }}</td>
      </tr>
    @empty
      <tr><td colspan="10" class="muted">No plots were recorded for this period.</td></tr>
    @endforelse
  </table>
  <div class="note">* A section the teacher handles has no plot in this period, or the same assessment is not on the same day in every section. Habit labels need at least {{ $rules['min'] }} counted plots; "Usually late" means more than {{ $rules['late'] }}% late.</div>

  <table class="two" width="100%"><tr>
    <td class="col">
      <h2>Plotted in advance</h2>
      @forelse($report['early'] as $t)
        <div>{{ $t['name'] }} <span class="muted">— {{ $pct($t['advance_pct']) }} in advance, {{ $t['avg_lead_days'] !== null ? $t['avg_lead_days'].' days early on average' : '' }}</span></div>
      @empty
        <div class="muted">No teacher met the consistently-early mark in this period.</div>
      @endforelse
    </td>
    <td class="col">
      <h2>Usually late</h2>
      @forelse($report['late'] as $t)
        <div>{{ $t['name'] }} <span class="muted">— {{ $pct($t['late_pct']) }} late ({{ $t['late'] }} of {{ $t['advance'] + $t['on_time'] + $t['late'] }}){{ $t['avg_late_hours'] ? ', '.round($t['avg_late_hours'] / 24, 1).' days after the deadline on average' : '' }}</span></div>
      @empty
        <div class="muted">No teacher was late on more than {{ $rules['late'] }}% of plots.</div>
      @endforelse
    </td>
  </tr></table>

  @php $incomplete = collect($report['teachers'])->filter(fn ($t) => $t['coverage']['sections_total'] && ! $t['coverage']['complete']); @endphp
  <h2>Section coverage</h2>
  @if($incomplete->isEmpty())
    <div class="muted">Every teacher plotted all the sections they handle.</div>
  @else
    <table class="grid">
      <tr><th>Teacher</th><th>Subject</th><th class="c">Plotted</th><th>Sections with no plot</th><th>Days that differ between sections</th></tr>
      @foreach($incomplete as $t)
        @foreach($t['coverage']['subjects'] as $s)
          @continue($s['complete'])
          <tr>
            <td>{{ $t['name'] }}</td><td>{{ $s['subject'] }}</td>
            <td class="c">{{ $s['sections_plotted'] }}/{{ $s['sections_total'] }}</td>
            <td>{{ $s['missing_sections'] ? implode(', ', $s['missing_sections']) : '—' }}</td>
            <td>{{ $s['gap_count'] ? implode('; ', $s['gaps']).($s['gap_count'] > count($s['gaps']) ? '; and '.($s['gap_count'] - count($s['gaps'])).' more' : '') : '—' }}</td>
          </tr>
        @endforeach
      @endforeach
    </table>
  @endif

  @if($detail)
    <pagebreak />
    <h2>Plot log ({{ $detailCount }})</h2>
    <table class="grid">
      <tr><th>Teacher</th><th>Subject / Section</th><th>Assessment</th><th>Week of</th><th>Plotted at</th><th>Deadline</th><th>Status</th><th>Timing</th></tr>
      @foreach($detail as $p)
        <tr>
          <td>{{ $teacherNames[$p['teacher_id']] ?? '' }}</td>
          <td>{{ $p['subject'] }} &middot; {{ $p['section'] }}</td>
          <td>{{ $p['title'] }} <span class="muted">({{ $p['category'] }}, Q{{ $p['quarter'] }})</span></td>
          <td>{{ \Carbon\Carbon::parse($p['week_start'])->format('M d') }}</td>
          <td>{{ $p['plotted_ts']->timezone('Asia/Manila')->format('M d, g:i A') }}</td>
          <td>{{ $p['deadline_ts']->timezone('Asia/Manila')->format('M d, g:i A') }}</td>
          <td><span class="badge b-{{ $p['status'] }}">{{ $statuses[$p['status']] }}</span></td>
          <td>{{ \App\Services\ClassRecord\WatPlottingMonitorExport::lateness($p) }}</td>
        </tr>
      @endforeach
    </table>
  @else
    <div class="note">The plot-by-plot log ({{ $detailCount }} plots) is too long to print here. Export it to Excel for the full list.</div>
  @endif
</div>
</body>
</html>
