<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<style>
  body { font-family: serif; font-size: 9.5pt; color: #1e293b; }
  h1 { font-size: 14pt; color: #0a2a5e; margin: 0 0 2pt 0; }
  .sub { font-size: 8.5pt; color: #64748b; margin-bottom: 6pt; }
  h2 { font-size: 10.5pt; color: #0a2a5e; margin: 10pt 0 3pt 0; border-bottom: 1pt solid #0a2a5e; padding-bottom: 1pt; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 8pt; color: #475569; text-transform: uppercase; border-bottom: .8pt solid #94a3b8; padding: 3pt; }
  td { padding: 3pt; border-bottom: .4pt solid #e2e8f0; font-size: 9pt; }
  .n { text-align: center; width: 5%; }
  .pending { color: #92400e; }
  .tot td { font-size: 9.5pt; padding: 3pt 0; }
</style></head><body>
<h1>Hazard Exposure Assessment (iHEAT) — Roster</h1>
<div class="sub">{{ $report['cycle']['name'] }}. Totals count approved assessments only; other rows are listed as not yet final.</div>

<table class="tot"><tr>
  <td><b>{{ $report['totals']['approved'] }}</b> approved</td><td><b>{{ $report['totals']['high'] }}</b> High Risk</td>
  <td><b>{{ $report['totals']['low'] }}</b> Low Risk</td><td><b>{{ $report['totals']['pending'] }}</b> not yet final</td>
</tr></table>

@foreach ($report['divisions'] as $d)
  <h2>{{ $d['name'] }} <span style="font-weight:normal;font-size:8.5pt;color:#64748b;">· {{ $d['approved'] }} approved, {{ $d['high'] }} high, {{ $d['low'] }} low, {{ $d['pending'] }} not yet final</span></h2>
  <table>
    <tr><th style="width:22%;">Employee</th><th style="width:20%;">Position</th><th style="width:18%;">Workstation</th><th class="n">A</th><th class="n">B</th><th class="n">C</th><th class="n">D</th><th class="n">E</th><th class="n" style="width:7%;">Index</th><th style="width:10%;">Result</th></tr>
    @foreach ($d['rows'] as $r)
      <tr>
        <td>{{ $r['name'] }}</td><td>{{ $r['position'] }}</td><td>{{ $r['workstation'] }}</td>
        <td class="n">{{ $r['a'] }}</td><td class="n">{{ $r['b'] }}</td><td class="n">{{ $r['c'] }}</td><td class="n">{{ $r['d'] }}</td><td class="n">{{ $r['e'] }}</td>
        <td class="n">{{ $r['index'] !== null ? number_format((float) $r['index'], 2) : '' }}</td>
        <td class="{{ $r['category'] ? '' : 'pending' }}">{{ $r['category'] ?? ucfirst(str_replace('_', ' ', $r['status'])) }}</td>
      </tr>
    @endforeach
  </table>
@endforeach
</body></html>
