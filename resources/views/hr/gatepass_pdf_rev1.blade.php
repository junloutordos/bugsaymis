<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Gate Pass {{ $row->controlno ?? '' }}</title>
  <style>
    body { font-family: Arial, Helvetica, sans-serif; color: #000; }
    table { width: 100%; border-collapse: collapse; }
    td { font-size: 9pt; vertical-align: top; padding: 0; }
    .b { border: 1px solid #000; }
    .center { text-align: center; }
    .bold { font-weight: 700; }
  </style>
</head>
<body>
@php($box = fn (bool $on) => '<span style="border:1px solid #000;font-weight:bold;">&nbsp;' . ($on ? 'X' : '&nbsp;') . '&nbsp;</span>')
<div class="page">

  <!-- ── Main Gate Pass Form ── -->
  <table class="b" style="margin-bottom: 6px;">

    <!-- Row 1: School name & campus -->
    <tr>
      <td colspan="4" class="b center" style="padding: 7px 8px;">
        <div class="bold" style="font-size: 14px;">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
        <div class="bold" style="font-size: 13px;">CAMPUS: <u>CARAGA REGION</u></div>
      </td>
    </tr>

    <!-- Row 2: Form title -->
    <tr>
      <td colspan="4" class="b center" style="padding: 8px;">
        <div class="bold" style="font-size: 13px;">ASSIGNMENT SLIP / EMPLOYEE GATE PASS</div>
      </td>
    </tr>

    <!-- Row 3: Control No (label right-aligned spanning 3 cols, value in last col) -->
    <tr>
      <td colspan="3" class="b" style="padding: 6px 10px; text-align: right;">CONTROL NO:</td>
      <td class="b" style="width: 200px; padding: 6px 10px;">{{ $row->controlno ?? '' }}</td>
    </tr>

    <!-- Row 4: Date -->
    <tr>
      <td colspan="3" class="b" style="padding: 6px 10px; text-align: right;">DATE:</td>
      <td class="b" style="padding: 6px 10px;">{{ $row->gatepass_date ?? '' }}</td>
    </tr>

    <!-- Name -->
    <tr>
      <td class="b" style="width: 130px; padding: 7px 8px; font-weight: 700;">NAME:</td>
      <td class="b" colspan="3" style="padding: 7px 8px; font-weight: 600; text-transform: uppercase;">
        {{ $row->name ?? '' }}
      </td>
    </tr>

    <!-- Position -->
    <tr>
      <td class="b" style="padding: 7px 8px; font-weight: 700;">POSITION:</td>
      <td class="b" colspan="3" style="padding: 7px 8px;">{{ $row->position ?? '' }}</td>
    </tr>

    <!-- Time Out / Time In -->
    <tr>
      <td class="b" style="padding: 7px 8px; font-weight: 700;">TIME OUT:</td>
      <td class="b" style="padding: 7px 8px; width: 150px;">{{ $row->gatepass_timeout ?? '' }}</td>
      <td class="b" style="padding: 7px 8px; width: 90px; font-weight: 700;">TIME IN:</td>
      <td class="b" style="padding: 7px 8px;">{{ $row->gatepass_timein ?? '' }}</td>
    </tr>

    @if(!empty($row->actual_timeout) || !empty($row->actual_timein))
    <!-- Actual Time Out / Time In -->
    <tr>
      <td class="b" style="padding: 7px 8px; font-weight: 700; font-size: 11px;">ACTUAL OUT:</td>
      <td class="b" style="padding: 7px 8px; width: 150px;">{{ $row->actual_timeout ?? '' }}</td>
      <td class="b" style="padding: 7px 8px; width: 90px; font-weight: 700; font-size: 11px;">ACTUAL IN:</td>
      <td class="b" style="padding: 7px 8px;">{{ $row->actual_timein ?? '' }}</td>
    </tr>
    @endif

    <!-- Destination -->
    <tr>
      <td class="b" style="padding: 7px 8px; font-weight: 700;">DESTINATION:</td>
      <td class="b" colspan="3" style="padding: 7px 8px;">{{ $row->destination ?? '' }}</td>
    </tr>

    <!-- Purpose -->
    <tr>
      <td class="b" style="padding: 7px 8px; font-weight: 700;">PURPOSE:</td>
      <td class="b" colspan="3" style="padding: 7px 8px; min-height: 36px;">{{ $row->purpose ?? '' }}</td>
    </tr>

    <!-- Type checkboxes -->
    <tr>
      <td class="b" colspan="4" style="padding: 8px 12px;">
        <div>{!! $box($type === 'Official Business') !!} &nbsp;Official Business</div>
          <div style="margin-top:4px;">{!! $box($type === 'Official Time') !!} &nbsp;Official Time</div>
          <div style="margin-top:4px;">{!! $box($type === 'Personal') !!} &nbsp;Personal</div>
        </div>
      </td>
    </tr>

    <!-- Recommending Approval label -->
    <tr>
      <td class="b" colspan="4" style="padding: 7px 8px;">Recommending Approval:</td>
    </tr>

    <!-- Division Chief signature area -->
    <tr>
      <td class="b" colspan="4" style="height: 64px; padding: 6px 12px; vertical-align: bottom;">
        @include('partials.signature.signed-image', [
            'image'     => $dc['uri'],
            'signed'    => $dc['signed'],
            'signedAt'  => $dc['signed_at'],
            'name'      => $dc['name'],
            'imgHeight' => '55px',
            'imgWidth'  => '170px',
        ])
        @if(!empty($dc['name']))
          <div class="bold" style="text-decoration: underline; text-transform: uppercase;">{{ $dc['name'] }}</div>
          <div>Division Chief</div>
        @else
          <div>&nbsp;</div>
          <div>Division Chief</div>
        @endif
      </td>
    </tr>

    <!-- Approved label -->
    <tr>
      <td class="b" colspan="4" style="padding: 7px 8px;">Approved:</td>
    </tr>

    <!-- Director signature area -->
    <tr>
      <td class="b" colspan="4" style="height: 76px; padding: 6px 12px; vertical-align: bottom;">
        @include('partials.signature.signed-image', [
            'image'     => $ocd['uri'],
            'signed'    => $ocd['signed'],
            'signedAt'  => $ocd['signed_at'],
            'name'      => $ocd['name'],
            'imgHeight' => '55px',
            'imgWidth'  => '170px',
        ])
        @if(!empty($ocd['name']))
          <div class="bold" style="text-decoration: underline; text-transform: uppercase;">{{ $ocd['name'] }}</div>
          <div>Campus Director</div>
        @else
          <div style="height: 40px;">&nbsp;</div>
          <div>Campus Director</div>
        @endif
      </td>
    </tr>

    <!-- Form number -->
    <tr>
      <td colspan="4" style="padding: 5px 8px; font-size: 10px;">{{ $form['footer'] }}</td>
    </tr>

  </table>

  @include('hr.partials.gatepass_certificate', ['rev' => 'rev1', 'footer' => $form['footer']])

  <div style="margin-top:4px;"><table><tr><td style="width:16mm;"><img src="data:image/svg+xml;base64,{{ $qrSvg }}" style="width:13mm;height:13mm;" alt="QR"></td><td style="font-size:7pt;color:#475569;vertical-align:middle;">Scan to verify digital signatures ({{ $sig_count }} on record). Control No. {{ $row->controlno ?? '' }}</td></tr></table></div>
</div>

</body>
</html>
