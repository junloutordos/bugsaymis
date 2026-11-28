@php
  // With no entries the official blank form is printed: one empty entry to fill in by hand.
  $rows = empty($entries) ? [['duration' => '', 'position' => '', 'office' => '', 'supervisor' => '', 'agency' => '', 'accomplishments' => [], 'duties' => [], 'keep' => true]] : $entries;
@endphp
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Work Experience Sheet</title>
  <style>
    body { font-family: freesans, sans-serif; font-size: 10pt; color: #000; line-height: 1.35; }

    .attach { font-size: 8.5pt; font-weight: bold; font-style: italic; margin-bottom: 3px; }

    /* The box: top table (title + instructions) and one table per entry, stacked so they read as one bordered form */
    table.frame { width: 100%; border-collapse: collapse; border-left: 0.75pt solid #000; border-right: 0.75pt solid #000; }
    table.top { border-top: 0.75pt solid #000; }
    table.entry { border-top: 0.75pt solid #000; }
    table.entry.last { border-bottom: 0.75pt solid #000; }
    table.top td.title { background-color: #8c8c8c; color: #ffffff; text-align: center; font-size: 11pt; font-weight: bold; font-style: italic; padding: 4px 6px 4px 6px; }
    table.top td.instr { background-color: #ebebeb; padding: 4px 8px 5px 8px; font-size: 9.5pt; }
    table.instr-in { width: 100%; border-collapse: collapse; }
    table.instr-in td { vertical-align: top; padding: 0; font-size: 9.5pt; }
    td.instr-label { width: 26mm; }
    td.instr-no { width: 5mm; }

    /* Entry bullets: level 1 (disc) -> level 2 (disc) -> level 3 (o) */
    table.entry td { vertical-align: top; padding: 0; }
    table.bl { width: 100%; border-collapse: collapse; }
    table.bl td { vertical-align: top; padding: 0; }
    td.tx { padding-right: 6px; }
    /* The box lines live on the row cells (mPDF drops table-level borders when rows hold nested tables) */
    tr.r td.o { padding-top: 1.5px; padding-bottom: 1.5px; padding-right: 3mm; border-left: 0.75pt solid #000; border-right: 0.75pt solid #000; }
    tr.first td.o { padding-top: 9px; border-top: 0.75pt solid #000; }
    table.last tr.end td.o { border-bottom: 0.75pt solid #000; }
    tr.gap td.o { padding-top: 7px; }
    tr.sub td.o { padding-top: 2px; padding-bottom: 2px; }
    tr.end td.o { padding-bottom: 11px; }

    /* Signature block, outside the box */
    table.signwrap { width: 100%; border-collapse: collapse; margin-top: 12mm; page-break-inside: avoid; }
    table.signwrap td { vertical-align: bottom; }
    .sign-ink { height: 14mm; text-align: center; vertical-align: bottom; }
    .sign-name { font-size: 9.5pt; font-weight: bold; text-align: center; }
    td.sign-line { border-top: 0.75pt solid #000; text-align: center; font-size: 10pt; padding-top: 2px; }
    .sign-date { font-size: 10pt; padding-top: 8px; text-align: center; }
    td.stamp-cell { font-size: 6.5pt; color: #6b6b6b; padding-right: 10px; text-align: left; vertical-align: bottom; }
    .qr-note { font-size: 6pt; color: #6b6b6b; }
  </style>
</head>
<body>

@if($pageNumbers)
<htmlpagefooter name="runfoot">
  <div style="text-align:center; font-size:7.5pt; color:#6b6b6b;">Page {PAGENO} of {nbpg}</div>
</htmlpagefooter>
<sethtmlpagefooter name="runfoot" value="on" />
@endif

<div class="attach">Attachment to CS Form No. 212</div>

<table class="frame top">
  <tr><td class="title">WORK EXPERIENCE SHEET</td></tr>
  <tr>
    <td class="instr">
      <table class="instr-in">
        <tr>
          <td class="instr-label">Instructions:</td>
          <td class="instr-no">1.</td>
          <td>Include only the work experiences relevant to the position being applied to.</td>
        </tr>
        <tr><td colspan="3" style="font-size:3pt; line-height:3pt;">&nbsp;</td></tr>
        <tr>
          <td class="instr-label">&nbsp;</td>
          <td class="instr-no">2.</td>
          <td>The duration should include start and finish dates, if known, month in abbreviated form, if known, and year in full. For the current position, use the word Present, e.g., 1998-Present. Work experience should be listed from most recent first.</td>
        </tr>
      </table>
    </td>
  </tr>
</table>

@php
  // One bullet = one outer row holding a marker cell + text cell. The indent is the outer cell's left padding and the marker
  // width is per level, so markers line up and wrapped lines hang under their text (measured from the CSC sheet).
  $bullet = fn (string $cls, float $indentMm, float $markerMm, string $marker, string $html) =>
      '<tr class="r '.$cls.'"><td class="o" style="padding-left:'.$indentMm.'mm"><table class="bl"><tr>'
      .'<td class="mk" style="width:'.$markerMm.'mm">'.$marker.'</td><td class="tx">'.$html.'</td></tr></table></td></tr>';
@endphp
@foreach($rows as $e)
  {{-- One row per bullet: mPDF scales a whole table down if any single row is taller than a page. --}}
  <table class="frame entry{{ $loop->last ? ' last' : '' }}"@if($e['keep']) style="page-break-inside: avoid;"@endif>
    @foreach([['Duration:', 'duration'], ['Position:', 'position'], ['Name of Office/Unit:', 'office'], ['Immediate Supervisor:', 'supervisor'], ['Name of Agency/Organization and Location:', 'agency']] as [$label, $key])
      {!! $bullet($loop->first ? 'first' : '', 8, 3.5, '&bull;', $label.' '.$e[$key]) !!}
    @endforeach

    {{-- A section title shares its row with the first bullet so a title is never left alone at the foot of a page. --}}
    @if(empty($e['accomplishments']))
      {!! $bullet('gap', 14, 3.5, '&bull;', 'List of Accomplishments and Contributions (if any)') !!}
    @else
      <tr class="r gap"><td class="o" style="padding-left:14mm">
        <table class="bl"><tr><td class="mk" style="width:3.5mm">&bull;</td><td class="tx">List of Accomplishments and Contributions (if any)</td></tr></table>
        <table class="bl" style="margin-top:4px;"><tr><td style="width:10mm"></td><td class="mk" style="width:4.5mm">o</td><td class="tx">{!! $e['accomplishments'][0] !!}</td></tr></table>
      </td></tr>
      @foreach(array_slice($e['accomplishments'], 1) as $item)
        {!! $bullet('sub', 24, 4.5, 'o', $item) !!}
      @endforeach
    @endif

    @if(empty($e['duties']))
      {!! $bullet('gap end', 14, 3.5, '&bull;', 'Summary of Actual Duties') !!}
    @else
      <tr class="r gap{{ count($e['duties']) === 1 ? ' end' : '' }}"><td class="o" style="padding-left:14mm">
        <table class="bl"><tr><td class="mk" style="width:3.5mm">&bull;</td><td class="tx">Summary of Actual Duties</td></tr></table>
        <table class="bl" style="margin-top:4px;"><tr><td style="width:10mm"></td><td class="mk" style="width:4.5mm">o</td><td class="tx">{!! $e['duties'][0] !!}</td></tr></table>
      </td></tr>
      @foreach(array_slice($e['duties'], 1) as $item)
        {!! $bullet($loop->last ? 'sub end' : 'sub', 24, 4.5, 'o', $item) !!}
      @endforeach
    @endif
  </table>
@endforeach

{{-- Signature over printed name: one table so mPDF keeps it together on a single page. Every cell carries its width,
     because mPDF otherwise sizes the columns from the widest row. --}}
<table class="signwrap">
  <tr>
    <td class="stamp-cell" rowspan="2" style="width:102mm;">
      @if($sign['signed'])
        <table style="border-collapse:collapse;"><tr>
          <td style="vertical-align:bottom; padding-right:6px;"><img src="{{ $sign['qr'] }}" style="width:17mm; height:17mm;"></td>
          <td style="vertical-align:bottom; font-size:6.5pt; color:#6b6b6b;">Digitally signed via PSHS-CRC MIS<br>on {{ $sign['stamp'] }}.<br>Scan or visit to verify:<br>{!! $sign['url'] !!}</td>
        </tr></table>
      @else
        &nbsp;
      @endif
    </td>
    <td class="sign-ink" style="width:76mm;">@if($sign['ink'])<img src="{{ $sign['ink'] }}" style="height:14mm;">@else&nbsp;@endif</td>
  </tr>
  <tr>
    <td class="sign-name" style="width:76mm;">{{ $fullName }}</td>
  </tr>
  <tr>
    <td style="width:102mm;"></td>
    <td class="sign-line" style="width:76mm;">(Signature over Printed Name<br>of Employee/Applicant)</td>
  </tr>
  <tr>
    <td style="width:102mm;"></td>
    <td class="sign-date" style="width:76mm;">Date: @if($sign['signed']) <b>{{ $sign['date'] }}</b> @else <span>______________</span> @endif</td>
  </tr>
</table>

</body>
</html>
