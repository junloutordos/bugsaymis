<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<style>
  body { font-family: Arial, sans-serif; font-size: 8.5pt; color: #1e293b; line-height: 1.35; }
  .title { text-align: center; font-weight: bold; font-size: 12.5pt; color: #0f1f4b; text-transform: uppercase; letter-spacing: .6pt; margin: 0 0 2pt 0; }
  .subtitle { text-align: center; font-size: 9pt; color: #475569; margin-bottom: 8pt; }
  .summary { width: 100%; border-collapse: collapse; margin-bottom: 6pt; }
  .summary td { width: 25%; border: .6pt solid #cbd5e1; padding: 4pt 8pt; text-align: center; }
  .summary .k { font-size: 6.5pt; text-transform: uppercase; letter-spacing: .5pt; color: #64748b; }
  .summary .v { font-size: 12pt; font-weight: bold; color: #0f1f4b; }
  .bar { background: #0f1f4b; color: #fff; font-weight: bold; font-size: 8pt; text-transform: uppercase; letter-spacing: .6pt; padding: 4pt 7pt; margin-top: 9pt; }
  .bar span { font-weight: normal; letter-spacing: 0; text-transform: none; font-size: 7.5pt; color: #cbd5e1; }
  .roster { width: 100%; border-collapse: collapse; font-size: 7.8pt; }
  .roster th, .roster td { border: .6pt solid #94a3b8; padding: 3.5pt 5pt; vertical-align: top; }
  .roster th { background: #e8edf5; color: #0f1f4b; text-transform: uppercase; font-size: 6.5pt; letter-spacing: .3pt; text-align: left; vertical-align: middle; }
  .roster th.c, .roster td.c { text-align: center; width: 4.5%; }
  .roster td.idx { text-align: center; font-weight: bold; color: #0f1f4b; width: 6%; }
  .roster tr.alt td { background: #f8fafc; }
  .high { color: #b91c1c; font-weight: bold; } .low { color: #166534; font-weight: bold; } .pending { color: #92400e; }
  .legend { font-size: 6.8pt; color: #64748b; margin-top: 5pt; }
</style></head><body>
<div class="title">Hazard Exposure Assessment (iHEAT) — Consolidated Roster</div>
<div class="subtitle">{{ $report['cycle']['name'] }} · {{ $certified ? 'Certified by the Hazard Allowance Committee' : ($sign_block['signed'].' of '.$sign_block['of'].' committee members have signed') }}</div>

<table class="summary"><tr>
  <td><div class="v">{{ $report['totals']['approved'] }}</div><div class="k">Approved</div></td>
  <td><div class="v">{{ $report['totals']['high'] }}</div><div class="k">High Risk</div></td>
  <td><div class="v">{{ $report['totals']['low'] }}</div><div class="k">Low Risk</div></td>
  <td><div class="v">{{ $report['totals']['pending'] }}</div><div class="k">Not yet final</div></td>
</tr></table>
<div class="legend">Totals count approved assessments only; other rows are listed as not yet final. Components: A nature of work · B workplace hazard level · C severity of potential harm · D residual risk (safety controls) · E other hazard conditions.</div>

@foreach ($report['divisions'] as $d)
  <div class="bar">{{ $d['name'] }} <span>· {{ $d['approved'] }} approved, {{ $d['high'] }} high, {{ $d['low'] }} low, {{ $d['pending'] }} not yet final</span></div>
  <table class="roster">
    <thead><tr><th style="width:4%;">#</th><th style="width:22%;">Employee</th><th style="width:20%;">Position</th><th style="width:16%;">Workstation</th><th class="c">A</th><th class="c">B</th><th class="c">C</th><th class="c">D</th><th class="c">E</th><th style="width:6%;text-align:center;">Index</th><th style="width:10%;">Result</th></tr></thead>
    @foreach ($d['rows'] as $r)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="c" style="color:#64748b;">{{ $loop->iteration }}</td>
        <td><b>{{ $r['name'] }}</b></td><td>{{ $r['position'] }}</td><td>{{ $r['workstation'] }}</td>
        <td class="c">{{ $r['a'] }}</td><td class="c">{{ $r['b'] }}</td><td class="c">{{ $r['c'] }}</td><td class="c">{{ $r['d'] }}</td><td class="c">{{ $r['e'] }}</td>
        <td class="idx">{{ $r['index'] !== null ? number_format((float) $r['index'], 2) : '' }}</td>
        <td class="{{ $r['category'] === 'High Risk' ? 'high' : ($r['category'] ? 'low' : 'pending') }}">{{ $r['category'] ?? ucfirst(str_replace('_', ' ', $r['status'])) }}</td>
      </tr>
    @endforeach
  </table>
@endforeach

@include('pdf.partials.iheat-signatures', ['heading' => 'Certified by the Hazard Allowance Committee', 'slots' => $sign_block['slots'], 'cols' => 3])
@include('partials.signature.verify-footer', ['footer' => $sig_footer ?? null, 'reference' => 'iHEAT roster — '.$report['cycle']['name'], 'compact' => true])
<div class="legend" style="margin-top:6pt;">Generated {{ now()->timezone('Asia/Manila')->format('M j, Y · g:i A') }}. Signatures certify the roster as it stood when signed; if an assessment changes afterwards they read "changed" and must be given again.</div>
</body></html>
