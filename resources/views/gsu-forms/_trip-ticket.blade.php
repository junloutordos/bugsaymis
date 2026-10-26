{{-- Driver's Trip Ticket — second page of the vehicle permit PDF. Section A is filled from the request; Section B is for the driver. --}}
@php
  $logo = \App\Support\GsuFormUi::logoDataUri();
  $fit = fn ($t) => mb_strlen((string) $t) > 90 ? '7.5pt' : (mb_strlen((string) $t) > 45 ? '8.5pt' : '10pt');
  $line = fn (string $unit = '') => $unit;
@endphp

<table class="w100">
  <tr>
    <td style="width:58pt;vertical-align:middle;">@if($logo)<img src="{{ $logo }}" style="width:48pt;" alt="">@endif</td>
    <td style="vertical-align:middle;font-size:9pt;line-height:1.35;">
      Republic of the Philippines<br>
      Department of Science and Technology<br>
      <b>PHILIPPINE SCIENCE HIGH SCHOOL</b><br>
      CARAGA REGION CAMPUS IN BUTUAN CITY
    </td>
  </tr>
</table>

<div class="title" style="margin-top:8pt;">DRIVER'S TRIP TICKET</div>

<table class="w100" style="margin-top:4pt;">
  <tr>
    <td style="width:62%;"></td>
    <td style="width:38%;">
      <table class="w100">
        <tr><td class="lbl" style="width:70pt;">Locator Slip No.</td><td class="rule">&nbsp;</td></tr>
        <tr><td class="lbl" style="padding-top:4pt;">Date:</td><td class="rule" style="padding-top:4pt;">{{ \App\Support\GsuFormUi::date($request->created_at, 'm/d/Y') }}</td></tr>
      </table>
    </td>
  </tr>
</table>

<div class="sec" style="margin-top:6pt;">A. To be filled up by the Administrative Official, authorizing to travel:</div>
<div class="sec" style="font-size:8.5pt;">(Note: Item 3-6 to be filled up by the Passenger)</div>

<table class="w100" style="margin-top:6pt;">
  <tr><td style="width:46%;padding-left:12pt;">1. Name of Driver of Vehicle</td><td class="rule name" style="text-align:left;">{{ $request->driver?->name }}</td></tr>
  <tr><td style="padding:5pt 0 0 12pt;">2. Gov't Vehicle Used and Plate No.</td><td class="rule" style="padding-top:5pt;"><b>{{ strtoupper((string) $request->vehicle_type) }}</b></td></tr>
  <tr><td style="padding:5pt 0 0 12pt;vertical-align:top;" rowspan="3">3. Name of Authorized Passenger</td><td class="rule" style="padding-top:5pt;"><b>{{ strtoupper((string) $request->requester?->name) }}</b></td></tr>
  <tr><td class="rule" style="padding-top:3pt;">&nbsp;</td></tr>
  <tr><td class="rule" style="padding-top:3pt;">&nbsp;</td></tr>
  <tr><td style="padding:5pt 0 0 12pt;">4. Destination</td><td class="rule" style="padding-top:5pt;font-size:{{ $fit($request->destination) }};"><b>{{ strtoupper((string) $request->destination) }}</b></td></tr>
  <tr><td style="padding:5pt 0 0 12pt;">5. Purpose</td><td class="rule" style="padding-top:5pt;font-size:{{ $fit($request->purpose) }};"><b>{{ strtoupper((string) $request->purpose) }}</b></td></tr>
  <tr><td style="padding:5pt 0 0 12pt;">6. Date(s) of Travel</td><td class="rule" style="padding-top:5pt;font-size:{{ $fit($dates) }};"><b>{{ $dates ?: '—' }}</b></td></tr>
</table>

<table class="w100" style="margin-top:6pt;">
  <tr>
    <td style="width:50%;padding-left:12pt;"><span class="lbl-i">Recommending Approval</span></td>
    <td style="width:50%;"><span class="lbl-i">Approval</span></td>
  </tr>
  <tr>
    <td style="padding-left:12pt;">
      @include('gsu-forms._sig', ['signer' => $fadSig, 'h' => 22])
      <div class="name" style="text-align:left;">{!! $fadSig['name'] ? e($fadSig['name']) : '&nbsp;' !!}</div>
      <div class="cap">FAD Chief</div>
    </td>
    <td>
      @include('gsu-forms._sig', ['signer' => $ocdSig, 'h' => 22])
      <div class="name" style="text-align:left;">{!! $ocdSig['name'] ? e($ocdSig['name']) : '&nbsp;' !!}</div>
      <div class="cap">Campus Director</div>
    </td>
  </tr>
</table>

<div class="sec" style="margin-top:8pt;">B. To be filled by the Driver:</div>

@php
  $rows = [
    ['1. Time of Departure from Office/Garage', 'a.m./p.m.', 0],
    ['2. Time of Arrival at (per item no. 4 above)', 'a.m./p.m.', 0],
    ['3. Time of Departure from (per item no. 4 above)', 'a.m./p.m.', 0],
    ['4. Time of Arrival Back to Office/Garage', 'a.m./p.m.', 0],
    ['5. Approximate Distance Travelled (to & from)', 'kms./miles', 0],
    ['6. GOL Issued, Purchased and Consumed:', '', 0],
    ['a. Balance in Tank', 'liters', 1],
    ['b. Issued by Office from Stock', 'liters', 1],
    ['c. Add: Purchased during Trip', 'liters', 1],
    ['T O T A L', 'liters', 2],
    ['d. Deduct: GOL used during the Trip (to & from)', 'liters', 1],
    ['e. Balance in Tank at the End of Trip', 'liters', 1],
    ['7. Oil issued/purchased/consumed', 'kms./miles', 0],
    ['8. Speedometer readings:', '', 0],
    ['At the beginning of trip', 'kms./miles', 1],
    ['At the end of the trip', 'kms./miles', 1],
    ['Distance travelled (per item no.5 above)', 'kms./miles', 1],
  ];
@endphp
<table class="w100" style="margin-top:4pt;">
  @foreach($rows as [$label, $unit, $indent])
    <tr>
      <td style="width:60%;padding:1pt 0 0 {{ 12 + ($indent === 1 ? 14 : 0) }}pt;{{ $indent === 2 ? 'text-align:center;font-weight:bold;font-style:italic;' : '' }}">{{ $label }}</td>
      <td @if($unit !== '') class="rule" @endif style="width:22%;padding-top:1pt;">&nbsp;</td>
      <td style="padding:1pt 0 0 4pt;font-size:8.5pt;">{{ $unit }}</td>
    </tr>
  @endforeach
</table>

<div style="margin-top:4pt;padding-left:12pt;">9. R E M A R K S:</div>
<div class="rule" style="margin:6pt 0 0 12pt;">&nbsp;</div>
<div class="rule" style="margin:6pt 0 0 12pt;">&nbsp;</div>

<table class="w100" style="margin-top:6pt;">
  <tr>
    <td style="width:50%;"></td>
    <td style="text-align:center;">
      <div class="rule name" style="padding-bottom:1pt;">{!! $request->driver?->name ? e($request->driver->name) : '&nbsp;' !!}</div>
      <div class="cap" style="text-align:center;font-weight:bold;">DRIVER</div>
    </td>
  </tr>
</table>

<div style="margin-top:6pt;padding-left:12pt;font-size:8.5pt;">I hereby certify that I/We used this vehicle on official business as stated above:</div>
<table class="w100" style="margin-top:10pt;">
  <tr><td style="width:50%;"></td><td class="rule">&nbsp;</td></tr>
  <tr><td></td><td class="cap" style="text-align:center;font-weight:bold;">Signature of Passenger/s</td></tr>
</table>
