<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<style>
  body { font-family: serif; font-size: 10.5pt; color: #1e293b; }
  h1 { font-size: 15pt; color: #0a2a5e; margin: 0 0 2pt 0; letter-spacing: .3pt; }
  .sub { font-size: 9pt; color: #64748b; margin-bottom: 8pt; }
  table { width: 100%; border-collapse: collapse; }
  td, th { vertical-align: top; }
  .meta td { padding: 2pt 0; font-size: 10pt; }
  .meta .k { width: 28%; color: #64748b; }
  .comp th { text-align: left; font-size: 8.5pt; color: #0a2a5e; text-transform: uppercase; border-bottom: 1.2pt solid #0a2a5e; padding: 4pt 4pt; }
  .comp td { border-bottom: .5pt solid #cbd5e1; padding: 5pt 4pt; font-size: 9.5pt; }
  .num { text-align: center; width: 11%; }
  .adj { color: #92400e; font-size: 8.5pt; }
  .result { margin: 10pt 0; border: 1.2pt solid #0a2a5e; padding: 8pt 10pt; }
  .result .big { font-size: 22pt; color: #0a2a5e; }
  .sign td { width: 33%; text-align: center; padding-top: 28pt; font-size: 9.5pt; }
  .sign .line { border-top: .7pt solid #334155; padding-top: 2pt; }
  .note { font-size: 8pt; color: #64748b; margin-top: 8pt; }
</style></head><body>
<h1>Hazard Exposure Assessment (iHEAT) — Final Result</h1>
<div class="sub">{{ $cycle }} · Reference {{ $reference }}</div>

<table class="meta">
  <tr><td class="k">Employee</td><td><b>{{ $employee['name'] }}</b></td></tr>
  <tr><td class="k">Position</td><td>{{ $employee['position'] }} ({{ $employee['category'] }})</td></tr>
  <tr><td class="k">Office / division</td><td>{{ collect([$employee['office'], $employee['division']])->filter()->implode(' · ') ?: '—' }}</td></tr>
  <tr><td class="k">Specific workstation</td><td>{{ $workstation }}</td></tr>
  <tr><td class="k">Approved on</td><td>{{ $decided_at ? \Carbon\Carbon::parse($decided_at)->format('F j, Y') : '—' }}</td></tr>
</table>

<table class="comp" style="margin-top:10pt;">
  <tr><th style="width:34%;">Component</th><th class="num">Weight</th><th class="num">Declared</th><th class="num">Final</th></tr>
  @foreach ($components as $c)
    <tr>
      <td><b>{{ $c['title'] }}</b><br>{{ $c['text'] }}@if ($c['adjusted'])<br><span class="adj">Adjusted by the committee: {{ $c['reason'] }}</span>@endif</td>
      <td class="num">{{ $c['weight'] }}%</td><td class="num">{{ $c['declared'] }}</td><td class="num"><b>{{ $c['final'] }}</b></td>
    </tr>
  @endforeach
</table>

<div class="result">
  <span class="big">{{ number_format((float) $final_index, 2) }}</span>
  &nbsp; <b>{{ $category }}</b>
  <div class="sub" style="margin:2pt 0 0 0;">Declared by the employee: {{ number_format((float) $declared_index, 2) }}. An index above 3.00 is High Risk; 3.00 or below is Low Risk.</div>
</div>

<table class="sign"><tr>
  @foreach (collect($signatories)->take(6) as $s)
    <td><div class="line"><b>{{ $s['name'] }}</b><br>{{ $s['position'] }}<br><span style="color:#64748b;">{{ $s['role'] === 'chair' || $s['role'] === 'head' ? 'Chair' : 'Member' }}</span></div></td>
  @endforeach
</tr></table>
<div class="note">This result is stored for record. Hazard pay continues to follow the DOST final certification; this document does not change any employee's hazard risk level.</div>
</body></html>
