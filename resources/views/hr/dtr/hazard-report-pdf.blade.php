<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
* { box-sizing:border-box; }
body { font-family:Arial,sans-serif; color:#1e293b; font-size:8.5pt; line-height:1.35; }
.title { text-align:center; font-weight:bold; font-size:12pt; color:#060e50; text-transform:uppercase; letter-spacing:0.5px; margin:0 0 4px; }
.subtitle { text-align:center; font-size:9pt; color:#475569; margin-bottom:14px; }
.section-header { background:#334155; color:#fff; font-weight:bold; font-size:8pt; text-transform:uppercase; padding:4px 6px; margin-top:10px; }
.roster { width:100%; border-collapse:collapse; font-size:7.3pt; }
.roster th, .roster td { border:1px solid #64748b; padding:4px 5px; vertical-align:top; }
.roster th { background:#e2e8f0; text-transform:uppercase; font-size:6.5pt; text-align:left; }
.roster td.num { text-align:center; width:4%; }
.roster td.name { width:15%; }
.roster td.position { width:10%; }
.roster td.risk { width:8%; }
.roster td.center { text-align:center; width:6%; }
.roster td.rate { text-align:center; width:6%; font-weight:bold; }
.roster td.remarks { width:auto; white-space:pre-line; }
.empty td { text-align:center; font-style:italic; color:#475569; }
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

<div class="title">List of PSHS-CRC Personnel by Exposure Risk Level and Actual Exposure</div>
<div class="subtitle">
  For {{ \Carbon\Carbon::parse($date_from)->format('F j, Y') }}
  to {{ \Carbon\Carbon::parse($date_to)->format('F j, Y') }}
</div>

@php $rowNumber = 0; @endphp
@foreach ([['non_teaching' => 'Non-Teaching Personnel'], ['teaching' => 'Teaching Personnel']] as $sectionMeta)
  @php [$sectionKey, $sectionLabel] = [array_key_first($sectionMeta), reset($sectionMeta)]; @endphp
  <div class="section-header">{{ $sectionLabel }}</div>
  <table class="roster">
    <thead>
      <tr>
        <th class="num">#</th>
        <th>Name</th>
        <th>Position</th>
        <th>Risk Level</th>
        <th class="center">Working<br>Days</th>
        <th class="center">Low</th>
        <th class="center">High</th>
        <th class="center">Rate</th>
        <th>Remarks</th>
      </tr>
    </thead>
    <tbody>
      @forelse($sections[$sectionKey] as $row)
        @php $rowNumber++; @endphp
        <tr>
          <td class="num">{{ $rowNumber }}</td>
          <td class="name">{{ $row['name'] }}</td>
          <td class="position">{{ $row['position'] }}</td>
          <td class="risk" @if(! $row['risk_level']) style="color:#b91c1c;font-weight:bold;" @endif>{{ ['low' => 'Low', 'high' => 'High', 'for_certification' => 'For Certification'][$row['risk_level']] ?? 'NOT CERTIFIED' }}</td>
          <td class="center">{{ $row['working_days'] }}</td>
          <td class="center">{{ $row['low_days'] === null ? '' : rtrim(rtrim(number_format($row['low_days'], 1), '0'), '.') }}</td>
          <td class="center">{{ $row['high_days'] === null ? '' : rtrim(rtrim(number_format($row['high_days'], 1), '0'), '.') }}</td>
          <td class="rate">{{ round($row['rate'] * 100) }}%</td>
          <td class="remarks">{{ $row['remarks'] }}</td>
        </tr>
      @empty
        <tr class="empty">
          <td colspan="9">No employees in this category.</td>
        </tr>
      @endforelse
    </tbody>
  </table>
@endforeach

<p class="note">
  A day counts as 1.0 Actual Exposure day at 6+ effective hours present, 0.5 day at 4&ndash;6 hours, and is not
  counted below 4 hours. WFH days, official travel days, and unreviewed self-declared (penned) time are excluded.
  Rate tiers: Low risk 10%/12%/15% and High risk 15%/23%/30% at &lt;8 / 8&ndash;14.9 / &ge;15 actual exposure days.
  "For Certification" is computed on the Low tiers pending DOST certification.
  Rows marked <strong style="color:#b91c1c;">NOT CERTIFIED</strong> have no DOST risk-level certification on file — the
  rate shown for them is a provisional Low-tier estimate only and must not be released for payment until a risk level
  is recorded.
</p>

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
