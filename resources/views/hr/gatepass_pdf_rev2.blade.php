<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Gate Pass {{ $row->controlno ?? '' }}</title>
  <style>
    body { font-family: Arial, Helvetica, sans-serif; color: #000; font-size: 9pt; }
    td { vertical-align: top; }
  </style>
</head>
<body>
@php
    $box = fn (bool $on) => '<span style="border:1px solid #000;font-weight:bold;">&nbsp;' . ($on ? 'X' : '&nbsp;') . '&nbsp;</span>';
    $fmtTime = fn ($t) => \App\Services\HR\GatePassPresenter::formatTime($t) ?? '';
    $date = \App\Services\HR\GatePassPresenter::parseDate($row->gatepass_date ?? null);
    $line = 'border-bottom:1px solid #000;';
@endphp

{{-- ── Assignment Slip / Employee Gate Pass (upper half) ── --}}
<table style="width:100%;border:1px solid #000;border-collapse:collapse;">
  <tr><td colspan="2" style="padding:7px 10px 0;text-align:center;font-weight:bold;font-size:11pt;">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</td></tr>
  <tr><td colspan="2" style="padding:2px 10px 0;text-align:center;font-weight:bold;">CAMPUS: ____________________________</td></tr>
  <tr><td colspan="2" style="padding:10px 10px 0;text-align:center;font-weight:bold;">ASSIGNMENT SLIP/EMPLOYEE GATE PASS</td></tr>
  <tr><td colspan="2" style="padding:8px 10px 6px;text-align:center;">DATE: <span style="{{ $line }}">&nbsp;&nbsp;{{ $date ? $date->format('F j, Y') : ($row->gatepass_date ?? '') }}&nbsp;&nbsp;</span></td></tr>
  <tr><td colspan="2" style="padding:0 10px;">
    <table style="width:100%;border-collapse:collapse;font-size:9.5pt;">
      <tr><td style="width:24%;padding:4px 0;">NAME:</td><td colspan="3" style="{{ $line }}padding:4px 0;font-weight:bold;text-transform:uppercase;">{{ $row->name ?? '' }}</td></tr>
      <tr><td style="padding:4px 0;">POSITION:</td><td colspan="3" style="{{ $line }}padding:4px 0;">{{ $row->position ?? '' }}</td></tr>
      <tr>
        <td style="padding:4px 0;">TIME OUT:</td><td style="{{ $line }}width:32%;padding:4px 0;">{{ $fmtTime($row->gatepass_timeout ?? null) }}</td>
        <td style="width:14%;padding:4px 0 4px 14px;">TIME IN:</td><td style="{{ $line }}padding:4px 0;">{{ $fmtTime($row->gatepass_timein ?? null) }}</td>
      </tr>
      @if(!empty($row->actual_timeout) || !empty($row->actual_timein))
      <tr>
        <td style="padding:4px 0;font-size:8pt;">ACTUAL OUT:</td><td style="{{ $line }}padding:4px 0;">{{ $fmtTime($row->actual_timeout ?? null) }}</td>
        <td style="padding:4px 0 4px 14px;font-size:8pt;">ACTUAL IN:</td><td style="{{ $line }}padding:4px 0;">{{ $fmtTime($row->actual_timein ?? null) }}</td>
      </tr>
      @endif
      <tr><td style="padding:4px 0;">DESTINATION:</td><td colspan="3" style="{{ $line }}padding:4px 0;">{{ $row->destination ?? '' }}</td></tr>
      <tr><td style="padding:4px 0;">PURPOSE:</td><td colspan="3" style="{{ $line }}padding:4px 0;">{{ $row->purpose ?? '' }}</td></tr>
    </table>
  </td></tr>
  <tr><td colspan="2" style="padding:10px 10px 0 40px;line-height:2;">
    {!! $box($type === 'Official Business') !!} &nbsp;Official Business<br>
    {!! $box($type === 'Official Time') !!} &nbsp;Official Time<br>
    {!! $box($type === 'Personal') !!} &nbsp;Personal
  </td></tr>
  <tr><td colspan="2" style="padding:10px 10px 0;">
    <table style="width:100%;border-collapse:collapse;font-size:9pt;">
      <tr><td style="width:45%;">Requested by:</td><td style="width:10%;">&nbsp;</td><td style="width:45%;">Recommending Approval:</td></tr>
      <tr>
        <td style="height:15mm;vertical-align:bottom;">
          @include('partials.signature.signed-image', ['image' => $requester['uri'], 'signed' => $requester['signed'], 'signedAt' => $requester['signed_at'], 'imgHeight' => '11mm', 'imgWidth' => '40mm'])
        </td><td>&nbsp;</td>
        <td style="vertical-align:bottom;">
          @include('partials.signature.signed-image', ['image' => $unit_head['uri'], 'signed' => $unit_head['signed'], 'signedAt' => $unit_head['signed_at'], 'imgHeight' => '11mm', 'imgWidth' => '40mm'])
        </td>
      </tr>
      <tr>
        <td style="border-top:1px solid #000;text-align:center;font-weight:bold;">{{ $row->name ?? '' }}</td><td>&nbsp;</td>
        <td style="border-top:1px solid #000;text-align:center;font-weight:bold;">{{ $unit_head['name'] ?? '' }}</td>
      </tr>
      <tr><td style="text-align:center;">Employee</td><td>&nbsp;</td><td style="text-align:center;">Unit Head</td></tr>
    </table>
  </td></tr>
  <tr><td colspan="2" style="padding:8px 10px 0;">
    <table style="width:50%;border-collapse:collapse;font-size:9pt;">
      <tr><td>Approved:</td></tr>
      <tr><td style="height:15mm;vertical-align:bottom;">
        @include('partials.signature.signed-image', ['image' => $approver['uri'], 'signed' => $approver['signed'], 'signedAt' => $approver['signed_at'], 'imgHeight' => '11mm', 'imgWidth' => '40mm'])
      </td></tr>
      <tr><td style="border-top:1px solid #000;text-align:center;font-weight:bold;">{{ $approver['name'] ?? '' }}</td></tr>
      <tr><td style="text-align:center;">Division Chief /CD/ED</td></tr>
    </table>
  </td></tr>
  <tr><td style="padding:8px 10px 6px;font-size:8pt;">{{ $form['footer'] }} &nbsp;&middot;&nbsp; Control No. {{ $row->controlno ?? '' }}</td>
      <td style="padding:4px 10px 4px 0;text-align:right;width:20mm;">
        <img src="data:image/svg+xml;base64,{{ $qrSvg }}" style="width:14mm;height:14mm;" alt="Verification QR">
      </td></tr>
</table>

@include('hr.partials.gatepass_certificate', ['rev' => 'rev2', 'footer' => $form['footer']])
</body>
</html>
