<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Work Experience Sheet</title>
  <style>
    body { font-family: freesans, sans-serif; font-size: 9.5pt; color: #111827; line-height: 1.45; }

    /* Title banner */
    table.banner { width: 100%; border-collapse: collapse; margin-bottom: 0; }
    table.banner td { background-color: #1f2a44; color: #ffffff; text-align: center; padding: 11px 10px 10px 10px; }
    .banner-kicker { font-size: 8pt; font-style: italic; color: #cbd5e1; letter-spacing: 0.6pt; }
    .banner-title { font-size: 17pt; font-weight: bold; letter-spacing: 3pt; }
    .banner-rule { background-color: #b08d3c; height: 2px; font-size: 1px; line-height: 1px; }

    /* Instructions */
    table.instr { width: 100%; border-collapse: collapse; margin-top: 10px; margin-bottom: 8px; }
    table.instr td { background-color: #f1f5f9; border-left: 3px solid #1f2a44; padding: 7px 11px; font-size: 8.5pt; color: #334155; }
    table.instr td.instr-head { width: 22mm; font-weight: bold; color: #1f2a44; font-style: normal; }

    /* Applicant */
    table.who { width: 100%; border-collapse: collapse; margin-bottom: 12px; border-bottom: 0.5pt solid #cbd5e1; }
    table.who td { padding: 4px 2px 7px 2px; vertical-align: bottom; }
    .who-label { font-size: 7.5pt; color: #64748b; letter-spacing: 0.8pt; text-transform: uppercase; }
    .who-name { font-size: 12.5pt; font-weight: bold; color: #1f2a44; }

    /* Entry cards */
    table.entry { width: 100%; border-collapse: collapse; border: 0.75pt solid #94a3b8; margin-bottom: 11px; }
    table.entry td { vertical-align: top; }
    td.eh-no { width: 25mm; background-color: #1f2a44; color: #ffffff; font-size: 8pt; font-weight: bold; letter-spacing: 1.2pt; padding: 7px 9px; }
    td.eh-pos { background-color: #1f2a44; color: #ffffff; padding: 6px 9px 6px 4px; text-align: left; }
    .eh-position { font-size: 10.5pt; font-weight: bold; }
    .eh-duration { font-size: 8pt; color: #e2c98a; }
    td.lbl { width: 46mm; background-color: #f8fafc; border-top: 0.5pt solid #e2e8f0; border-right: 0.5pt solid #e2e8f0; padding: 5px 9px; font-size: 8pt; font-weight: bold; color: #475569; }
    td.val { border-top: 0.5pt solid #e2e8f0; padding: 5px 9px; }
    td.sec { border-top: 0.5pt solid #cbd5e1; padding: 6px 9px 5px 9px; }
    .sec-title { font-size: 8pt; font-weight: bold; color: #1f2a44; letter-spacing: 0.4pt; text-transform: uppercase; }
    .sec-note { font-size: 8pt; font-weight: normal; color: #94a3b8; text-transform: none; letter-spacing: 0; }
    .none { font-size: 8.5pt; font-style: italic; color: #94a3b8; }
    ul.items { margin: 0; padding-left: 15px; }
    ul.items li { margin-bottom: 0; }
    td.item { padding: 0 9px 3px 9px; }

    table.empty { width: 100%; border-collapse: collapse; border: 0.75pt dashed #94a3b8; }
    table.empty td { padding: 22px; text-align: center; font-style: italic; color: #64748b; }

    /* Signature */
    table.signwrap { width: 100%; border-collapse: collapse; margin-top: 10px; page-break-inside: avoid; }
    table.signwrap td { vertical-align: bottom; }
    td.sign-qr { padding-right: 6px; }
    .qr-note { font-size: 6pt; color: #64748b; }
    .sign-ink { height: 14mm; }
    .sign-name { font-size: 10pt; font-weight: bold; color: #111827; padding-top: 1px; }
    td.sign-line { border-top: 0.75pt solid #111827; font-size: 8.5pt; font-style: italic; padding-top: 2px; }
    .sign-date { font-size: 9.5pt; padding-top: 7px; }
    td.stamp-cell { font-size: 6.5pt; color: #475569; padding-right: 10px; vertical-align: bottom; text-align: left; }

    /* Running footer */
    table.foot { width: 100%; border-collapse: collapse; border-top: 0.5pt solid #cbd5e1; font-size: 7.5pt; color: #64748b; }
    table.foot td { padding-top: 3px; }
    table.head { width: 100%; border-collapse: collapse; border-bottom: 0.5pt solid #cbd5e1; font-size: 7.5pt; color: #64748b; }
    table.head td { padding-bottom: 3px; }
  </style>
</head>
<body>

<htmlpageheader name="runhead">
  <table class="head"><tr>
    <td>Attachment to CS Form No. 212 &nbsp;·&nbsp; <b>Work Experience Sheet</b></td>
    <td style="text-align:right">{{ $fullName }}</td>
  </tr></table>
</htmlpageheader>

<htmlpagefooter name="runfoot">
  <table class="foot"><tr>
    <td>Generated {{ $generatedAt }}@if($sign['signed']) &nbsp;·&nbsp; Digitally signed {{ $sign['stamp'] }}@endif</td>
    <td style="text-align:right">Page {PAGENO} of {nbpg}</td>
  </tr></table>
</htmlpagefooter>
<sethtmlpageheader name="runhead" value="on" />
<sethtmlpagefooter name="runfoot" value="on" />

<div style="font-size:8.5pt; font-style:italic; color:#475569; margin-bottom:5px;">Attachment to CS Form No. 212</div>

<table class="banner">
  <tr><td><span class="banner-title">WORK EXPERIENCE SHEET</span></td></tr>
  <tr><td class="banner-rule" style="padding:0; background-color:#b08d3c; height:2px; font-size:1px; line-height:1px;">&nbsp;</td></tr>
</table>

<table class="instr">
  <tr>
    <td class="instr-head">Instructions:</td>
    <td style="border-left:0; padding-left:0;">
      <b>1.</b> <i>Include only the work experiences relevant to the position being applied to.</i><br>
      <b>2.</b> <i>The duration should include start and finish dates, if known, month in abbreviated form, if known, and year in full. For the current position, use the word <b>Present</b>, e.g., 1998-Present. Work experience should be listed from most recent first.</i>
    </td>
  </tr>
</table>

<table class="who">
  <tr>
    <td>
      <div class="who-label">Employee / Applicant</div>
      <div class="who-name">{{ $fullName !== '' ? $fullName : '—' }}</div>
    </td>
    <td style="text-align:right">
      <div class="who-label">Entries</div>
      <div class="who-name">{{ count($entries) }}</div>
    </td>
  </tr>
</table>

@if(empty($entries))
  <table class="empty"><tr><td>No work experience entries have been recorded.</td></tr></table>
@else
  @foreach($entries as $e)
    <table class="entry"@if($e['keep']) style="page-break-inside: avoid;"@endif>
      <thead>
        <tr>
          <td class="eh-no">ENTRY {{ str_pad((string) $e['no'], 2, '0', STR_PAD_LEFT) }}</td>
          <td class="eh-pos">
            <div class="eh-position">{!! $e['position'] !== '' ? $e['position'] : '—' !!}</div>
            @if($e['duration'] !== '')<div class="eh-duration">{!! $e['duration'] !!}</div>@endif
          </td>
        </tr>
      </thead>
      <tbody>
        <tr><td class="lbl">Duration:</td><td class="val">{!! $e['duration'] !== '' ? $e['duration'] : '—' !!}</td></tr>
        <tr><td class="lbl">Position:</td><td class="val">{!! $e['position'] !== '' ? $e['position'] : '—' !!}</td></tr>
        <tr><td class="lbl">Name of Office/Unit:</td><td class="val">{!! $e['office'] !== '' ? $e['office'] : '—' !!}</td></tr>
        <tr><td class="lbl">Immediate Supervisor:</td><td class="val">{!! $e['supervisor'] !== '' ? $e['supervisor'] : '—' !!}</td></tr>
        <tr><td class="lbl">Name of Agency/Organization and Location:</td><td class="val">{!! $e['agency'] !== '' ? $e['agency'] : '—' !!}</td></tr>
        {{-- One row per bullet: mPDF scales a whole table down if any single row is taller than a page.
             The section title shares a row with its first bullet so it is never stranded at the foot of a page. --}}
        <tr>
          <td class="sec" colspan="2" style="padding-bottom:{{ empty($e['accomplishments']) ? '5px' : '0' }};">
            <div class="sec-title">List of Accomplishments and Contributions <span class="sec-note">(if any)</span></div>
            @if(empty($e['accomplishments']))<div class="none">None listed.</div>
            @else<ul class="items"><li>{!! $e['accomplishments'][0] !!}</li></ul>@endif
          </td>
        </tr>
        @foreach(array_slice($e['accomplishments'], 1) as $item)
          <tr><td class="item" colspan="2"><ul class="items"><li>{!! $item !!}</li></ul></td></tr>
        @endforeach
        <tr>
          <td class="sec" colspan="2" style="padding-bottom:{{ empty($e['duties']) ? '5px' : '0' }};">
            <div class="sec-title">Summary of Actual Duties</div>
            @if(empty($e['duties']))<div class="none">None listed.</div>
            @else<ul class="items"><li>{!! $e['duties'][0] !!}</li></ul>@endif
          </td>
        </tr>
        @foreach(array_slice($e['duties'], 1) as $item)
          <tr><td class="item" colspan="2"><ul class="items"><li>{!! $item !!}</li></ul></td></tr>
        @endforeach
      </tbody>
    </table>
  @endforeach
@endif

{{-- One table so mPDF measures it as a unit and keeps it together on a single page --}}
<table class="signwrap">
  <tr>
    <td class="stamp-cell">@if($sign['signed'])<b>Digitally signed</b> via PSHS-CRC MIS on {{ $sign['stamp'] }}. The signature covers the whole Personal Data Sheet, including this sheet.<br>Verify: {!! $sign['url'] !!}@else&nbsp;@endif</td>
    @if($sign['signed'])
      <td class="sign-qr" style="vertical-align:bottom; text-align:center; width:27mm;"><img src="{{ $sign['qr'] }}" style="width:21mm; height:21mm;"><br><span class="qr-note">Scan to verify</span></td>
    @endif
    <td style="width:77mm; vertical-align:bottom; text-align:center;">
      <div class="sign-ink">@if($sign['ink'])<img src="{{ $sign['ink'] }}" style="height:14mm;">@else&nbsp;@endif</div>
      <div class="sign-name">{{ $fullName }}</div>
    </td>
  </tr>
  <tr>
    <td></td>
    @if($sign['signed'])<td></td>@endif
    <td class="sign-line" style="text-align:center;">Signature over Printed Name<br>of Employee/Applicant</td>
  </tr>
  <tr>
    <td></td>
    @if($sign['signed'])<td></td>@endif
    <td class="sign-date" style="text-align:left;">Date: <b>@if($sign['signed']){{ $sign['date'] }}@else<span style="color:#111827">_______________________</span>@endif</b></td>
  </tr>
</table>

</body>
</html>
