<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
* { box-sizing:border-box; }
body { font-family:Arial,sans-serif; color:#1e293b; font-size:8.5pt; line-height:1.35; }
.title { text-align:center; font-weight:bold; font-size:12.5pt; color:#0f1f4b; text-transform:uppercase; letter-spacing:0.6px; margin:0 0 3px; }
.subtitle { text-align:center; font-size:9pt; color:#475569; margin-bottom:10px; }
.summary { width:100%; border-collapse:collapse; margin-bottom:10px; }
.summary td { width:20%; border:0.6pt solid #cbd5e1; padding:5px 8px; text-align:center; }
.summary .k { font-size:6.5pt; text-transform:uppercase; letter-spacing:0.5px; color:#64748b; }
.summary .v { font-size:12pt; font-weight:bold; color:#0f1f4b; }
.section-header { background:#0f1f4b; color:#fff; font-weight:bold; font-size:8pt; text-transform:uppercase; letter-spacing:0.6px; padding:5px 7px; margin-top:10px; }
.roster { width:100%; border-collapse:collapse; font-size:7.6pt; }
.roster th, .roster td { border:0.6pt solid #94a3b8; padding:4px 5px; vertical-align:top; }
.roster th { background:#e8edf5; color:#0f1f4b; text-transform:uppercase; font-size:6.5pt; letter-spacing:0.3px; text-align:left; vertical-align:middle; }
.roster th.center { text-align:center; }
.roster tr.alt td { background:#f8fafc; }
.roster td.num { text-align:center; width:3%; color:#64748b; }
.roster td.name { width:14%; font-weight:bold; }
.roster td.position { width:12%; }
.roster td.risk { width:7%; }
.roster td.center { text-align:center; width:5%; }
.roster td.rate { text-align:center; width:5%; font-weight:bold; color:#0f1f4b; }
.roster td.remarks { width:39%; }
.empty td { text-align:center; font-style:italic; color:#475569; }
.status { text-align:center; margin:-4px 0 10px; font-size:7.5pt; letter-spacing:0.4px; text-transform:uppercase; }
.status span { display:inline-block; padding:2px 10px; border:0.6pt solid; font-weight:bold; }
.status .ok { color:#166534; border-color:#86efac; background:#f0fdf4; }
.status .wait { color:#92400e; border-color:#fcd34d; background:#fffbeb; }
.status .draft { color:#475569; border-color:#cbd5e1; background:#f8fafc; }
.endorsement { margin-top:14px; font-size:7.5pt; }
.endorsement table { width:100%; border-collapse:collapse; }
.endorsement td { border:0.6pt solid #cbd5e1; padding:3px 6px; }
.note { margin-top:10px; font-size:7pt; color:#64748b; }

.committee { margin-top:24px; }
.committee-title { text-align:center; font-weight:bold; font-size:8.5pt; text-transform:uppercase; margin-bottom:16px; }
.sign-row { display:table; width:100%; margin-bottom:18px; }
.sign-col { display:table-cell; width:50%; text-align:center; vertical-align:top; }
.sign-name { font-weight:bold; font-size:8pt; border-bottom:1px solid #1e293b; display:inline-block; padding:0 10px 2px; min-width:220px; }
.sign-position { font-size:7.5pt; color:#475569; margin-top:2px; }

.approved { margin-top:20px; }
.approved-label { font-size:8pt; margin-bottom:16px; }
</style>
</head>
<body>

@php $isAdvance = ($basis ?? 'actual') === 'advance'; @endphp
<div class="title">List of PSHS-CRC Personnel by Exposure Risk Level and Actual Exposure{{ $isAdvance ? ' — Advance Computation' : '' }}</div>
<div class="subtitle">
  For {{ \Carbon\Carbon::parse($date_from)->format('F j, Y') }}
  to {{ \Carbon\Carbon::parse($date_to)->format('F j, Y') }}
  @if ($isAdvance)
    <br>Actual DTR up to {{ \Carbon\Carbon::parse($cut_off)->format('F j, Y') }}; other working days after it are projected as present.
  @endif
</div>

@php
  $reviewStatus = $review['status'] ?? 'draft';
@endphp
<div class="status">
  @if ($reviewStatus === 'endorsed')
    <span class="ok">Endorsed by the Hazard Allowance Committee on {{ \Carbon\Carbon::parse($review['endorsed_at'])->format('F j, Y') }}</span>
  @elseif ($reviewStatus === 'under_review')
    <span class="wait">Under committee review — not yet endorsed</span>
  @else
    <span class="draft">Draft — not yet endorsed by the committee</span>
  @endif
</div>

@php
  $rowNumber = 0;
  $allRows   = collect($sections['non_teaching'])->merge($sections['teaching']);
  $fmtDays   = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
@endphp
<table class="summary">
  <tr>
    <td><div class="k">Personnel</div><div class="v">{{ $allRows->count() }}</div></td>
    <td><div class="k">Low Risk</div><div class="v">{{ $allRows->where('risk_level', 'low')->count() }}</div></td>
    <td><div class="k">High Risk</div><div class="v">{{ $allRows->where('risk_level', 'high')->count() }}</div></td>
    <td><div class="k">For Certification</div><div class="v">{{ $allRows->where('risk_level', 'for_certification')->count() }}</div></td>
    <td><div class="k">Not Certified</div><div class="v">{{ $allRows->whereNull('risk_level')->count() }}</div></td>
  </tr>
</table>

@foreach ([['non_teaching' => 'Non-Teaching Personnel'], ['teaching' => 'Teaching Personnel']] as $sectionMeta)
  @php [$sectionKey, $sectionLabel] = [array_key_first($sectionMeta), reset($sectionMeta)]; @endphp
  <div class="section-header">{{ $sectionLabel }}</div>
  <table class="roster">
    <thead>
      <tr>
        <th class="num" style="width:3%">#</th>
        <th style="width:14%">Name</th>
        <th style="width:12%">Position</th>
        <th style="width:7%">Risk Level</th>
        <th class="center">Working<br>Days</th>
        <th class="center">Days not<br>in Campus</th>
        <th class="center">Actual<br>Exp.<br>(Low)</th>
        <th class="center">Actual<br>Exp.<br>(High)</th>
        <th class="center">Rate</th>
        <th style="width:39%">Remarks</th>
      </tr>
    </thead>
    <tbody>
      @forelse($sections[$sectionKey] as $row)
        @php $rowNumber++; @endphp
        <tr @if($loop->even) class="alt" @endif>
          <td class="num">{{ $rowNumber }}</td>
          <td class="name">{{ $row['name'] }}</td>
          <td class="position">{{ $row['position'] }}</td>
          <td class="risk" @if(! $row['risk_level']) style="color:#b91c1c;font-weight:bold;" @endif>{{ ['low' => 'Low', 'high' => 'High', 'for_certification' => 'For Certification'][$row['risk_level']] ?? 'NOT CERTIFIED' }}</td>
          <td class="center">{{ $row['working_days'] }}</td>
          <td class="center">{{ $fmtDays($row['days_not_in_campus']) }}</td>
          <td class="center">{{ $row['low_days'] === null ? '' : $fmtDays($row['low_days']) }}</td>
          <td class="center">{{ $row['high_days'] === null ? '' : $fmtDays($row['high_days']) }}</td>
          <td class="rate">{{ round($row['rate'] * 100) }}%</td>
          <td class="remarks">{!! nl2br(e($row['remarks'])) !!}</td>
        </tr>
      @empty
        <tr class="empty">
          <td colspan="10">No employees in this category.</td>
        </tr>
      @endforelse
    </tbody>
  </table>
@endforeach

<p class="note">
  A day counts as 1.0 Actual Exposure day at 6 or more hours in campus, 0.5 day at 4 to under 6 hours, and is not
  counted below 4 hours. Hours in campus are counted within the employee's official time only (early arrival and
  overtime are not counted), exclude the lunch break and the time actually outside on an approved gate pass, and are
  capped at 8 hours a day. WFH days, official travel days, and unreviewed self-declared (penned) time are excluded.
  Days not in Campus = Working Days less Actual Exposure days.
  Rate tiers: Low risk 10%/12%/15% and High risk 15%/23%/30% at &lt;8 / 8&ndash;14.9 / &ge;15 actual exposure days.
  "For Certification" is computed on the Low tiers pending DOST certification.
  Rows marked <strong style="color:#b91c1c;">NOT CERTIFIED</strong> have no DOST risk-level certification on file — the
  rate shown for them is a provisional Low-tier estimate only and must not be released for payment until a risk level
  is recorded.
</p>

@if (! empty($differences))
  <div class="section-header">Changes from the endorsed advance computation</div>
  <table class="roster">
    <thead><tr><th>Name</th><th class="center">Advance days</th><th class="center">Actual days</th><th class="center">Advance rate</th><th class="center">Actual rate</th></tr></thead>
    <tbody>
      @foreach ($differences as $d)
        <tr>
          <td class="name">{{ $d['name'] }}</td>
          <td class="center">{{ $d['advance_days'] === null ? '—' : $fmtDays($d['advance_days']) }}</td>
          <td class="center">{{ $d['actual_days'] === null ? '—' : $fmtDays($d['actual_days']) }}</td>
          <td class="center">{{ $d['advance_rate'] === null ? '—' : round($d['advance_rate'] * 100).'%' }}</td>
          <td class="center">{{ $d['actual_rate'] === null ? '—' : round($d['actual_rate'] * 100).'%' }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
@endif

<div class="committee">
  <div class="committee-title">PSHS-CRC Hazard Allowance Committee</div>

  @php
    $chairs = collect($committee)->where('role', 'chair')->values();
    $rest   = collect($committee)->whereIn('role', ['member', 'secretariat'])->values();
    $pairs  = $rest->chunk(2);
  @endphp

  @foreach ($chairs as $chair)
    <div class="sign-row">
      <div class="sign-col" style="width:100%">
        <div class="sign-name">{{ strtoupper($chair['name']) }}</div>
        <div class="sign-position">Chair, {{ $chair['position'] }}</div>
      </div>
    </div>
  @endforeach

  @foreach ($pairs as $pair)
    <div class="sign-row">
      @foreach ($pair as $m)
        <div class="sign-col">
          <div class="sign-name">{{ strtoupper($m['name']) }}</div>
          <div class="sign-position">{{ $m['role'] === 'secretariat' ? 'Secretariat' : 'Member' }}, {{ $m['position'] }}</div>
        </div>
      @endforeach
    </div>
  @endforeach

  @if (empty($committee))
    <p style="text-align:center;color:#94a3b8;font-style:italic;">Committee roster not yet configured.</p>
  @endif
</div>

@if (($review['status'] ?? null) === 'endorsed' && ! empty($review['signoffs']))
  <div class="endorsement">
    <table>
      @foreach ($review['signoffs'] as $s)
        <tr>
          <td style="width:40%"><strong>{{ strtoupper($s['name']) }}</strong></td>
          <td>Endorsed {{ \Carbon\Carbon::parse($s['decided_at'])->format('F j, Y g:i A') }}@if (! empty($s['remarks'])) — {{ $s['remarks'] }}@endif</td>
        </tr>
      @endforeach
    </table>
  </div>
@endif

<div class="approved">
  <div class="approved-label">Approved by:</div>
  <div class="sign-row">
    <div class="sign-col" style="width:100%">
      <div class="sign-name">{{ $ocd['name'] ? strtoupper($ocd['name']) : '' }}</div>
      <div class="sign-position">{{ $ocd['position'] }}</div>
    </div>
  </div>
</div>

</body>
</html>
