<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<style>
  body { font-family: Arial, sans-serif; font-size: 8.5pt; color: #1e293b; line-height: 1.35; }
  .title { text-align: center; font-weight: bold; font-size: 12.5pt; color: #0f1f4b; text-transform: uppercase; letter-spacing: .6pt; margin: 0 0 2pt 0; }
  .subtitle { text-align: center; font-size: 9pt; color: #475569; margin-bottom: 6pt; }
  .status { text-align: center; margin: 0 0 8pt 0; font-size: 7.5pt; letter-spacing: .4pt; text-transform: uppercase; }
  .status span { display: inline-block; padding: 2pt 10pt; border: .6pt solid; font-weight: bold; }
  .status .final { color: #166534; border-color: #86efac; background: #f0fdf4; }
  .status .prov { color: #92400e; border-color: #fcd34d; background: #fffbeb; }
  table { width: 100%; border-collapse: collapse; }
  .meta td { padding: 2.5pt 6pt; border: .6pt solid #cbd5e1; font-size: 8.5pt; }
  .meta .k { width: 24%; background: #e8edf5; color: #0f1f4b; font-size: 7pt; font-weight: bold; text-transform: uppercase; letter-spacing: .3pt; }
  .bar { background: #0f1f4b; color: #fff; font-weight: bold; font-size: 8pt; text-transform: uppercase; letter-spacing: .6pt; padding: 4pt 7pt; margin-top: 9pt; }
  .comp th { background: #e8edf5; color: #0f1f4b; font-size: 6.8pt; text-transform: uppercase; letter-spacing: .3pt; text-align: left; border: .6pt solid #94a3b8; padding: 4pt 5pt; }
  .comp td { border: .6pt solid #94a3b8; padding: 3pt 5pt; font-size: 7.6pt; vertical-align: top; }
  .comp tr.alt td { background: #f8fafc; }
  .num { text-align: center; width: 10%; }
  .adj { color: #92400e; font-size: 7.8pt; }
  .result td { border: .6pt solid #94a3b8; padding: 6pt 8pt; vertical-align: middle; }
  .result .big { font-size: 20pt; font-weight: bold; color: #0f1f4b; }
  .high { color: #b91c1c; font-weight: bold; } .low { color: #166534; font-weight: bold; }
  .note { font-size: 7pt; color: #64748b; margin-top: 8pt; }
</style></head><body>
<div class="title">Hazard Exposure Assessment (iHEAT)</div>
<div class="subtitle">{{ $cycle }} · Reference {{ $reference }}</div>
<div class="status">
  @if ($is_final)<span class="final">Final result · approved by the committee</span>
  @else<span class="prov">Provisional · {{ $status_label }}</span>@endif
</div>

<table class="meta">
  <tr><td class="k">Employee</td><td><b>{{ $employee['name'] }}</b></td><td class="k">Position</td><td>{{ $employee['position'] }} ({{ $employee['category'] }})</td></tr>
  <tr><td class="k">Office / division</td><td>{{ collect([$employee['office'], $employee['division']])->filter()->implode(' · ') ?: '—' }}</td><td class="k">Workstation</td><td>{{ $workstation }}</td></tr>
  <tr><td class="k">Submitted</td><td>{{ $submitted_at ? \Carbon\Carbon::parse($submitted_at)->timezone('Asia/Manila')->format('F j, Y') : '—' }}</td><td class="k">{{ $is_final ? 'Approved' : 'Decision' }}</td><td>{{ $is_final && $decided_at ? \Carbon\Carbon::parse($decided_at)->timezone('Asia/Manila')->format('F j, Y') : 'Pending' }}</td></tr>
</table>

<div class="bar">Assessment by component</div>
<table class="comp">
  <tr><th style="width:36%;">Component</th><th>Answer{{ $is_final ? '' : ' (as submitted)' }}</th><th class="num">Weight</th><th class="num">Declared</th><th class="num">{{ $is_final ? 'Final' : 'Current' }}</th></tr>
  @foreach ($components as $c)
    <tr class="{{ $loop->even ? 'alt' : '' }}">
      <td><b>{{ $c['title'] }}</b></td>
      <td>{{ $c['text'] }}@if ($c['adjusted'])<br><span class="adj">Adjusted by the committee: {{ $c['reason'] }}</span>@endif</td>
      <td class="num">{{ $c['weight'] }}%</td><td class="num">{{ $c['declared'] }}</td><td class="num"><b>{{ $c['final'] }}</b></td>
    </tr>
  @endforeach
</table>

<table class="result" style="margin-top:8pt;"><tr>
  <td style="width:22%;text-align:center;"><span class="big">{{ number_format((float) $final_index, 2) }}</span><br><span style="font-size:6.8pt;color:#64748b;text-transform:uppercase;">{{ $is_final ? 'Final index' : 'Current index' }}</span></td>
  <td style="width:28%;text-align:center;"><span class="{{ $category === 'High Risk' ? 'high' : 'low' }}" style="font-size:12pt;">{{ $category }}</span></td>
  <td style="font-size:7.8pt;color:#475569;">Declared by the employee: <b>{{ number_format((float) $declared_index, 2) }}</b>. An index above 3.00 is High Risk; 3.00 or below is Low Risk.@if (! $is_final) This result is not final until the committee approves.@endif</td>
</tr></table>

@include('pdf.partials.iheat-signatures', ['heading' => $is_final ? 'Signatures — approved by the Hazard Allowance Committee' : 'Signatures — committee review in progress', 'slots' => array_merge([$signatures['employee']], $signatures['committee']), 'cols' => 4])
@include('partials.signature.verify-footer', ['footer' => $sig_footer ?? null, 'reference' => $reference, 'compact' => true])

<div class="note">This result is kept for the record. Hazard pay continues to follow the DOST final certification; this document does not change any employee's hazard risk level.</div>
</body></html>
