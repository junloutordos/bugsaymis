<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: freeserif, 'Times New Roman', serif; font-size: 10.5pt; color: #000; }
    .center { text-align: center; }
    .hdr { font-size: 11pt; text-transform: uppercase; line-height: 1.5; }
    table.fld { width: 100%; border-collapse: collapse; margin-top: 5mm; }
    table.fld td { padding: 0.8mm 0; vertical-align: bottom; font-size: 10.5pt; }
    td.val { border-bottom: 0.5pt solid #000; padding: 0.8mm 1.5mm; white-space: nowrap; }
    .sec { margin: 3.5mm 0 0.8mm 5mm; font-size: 10.5pt; }
    table.grid { width: 100%; border-collapse: collapse; }
    table.grid th, table.grid td { border: 0.5pt solid #000; padding: 0.4mm 1.6mm; font-size: 10pt; height: 4.6mm; vertical-align: middle; }
    table.grid th { font-weight: normal; text-align: center; line-height: 1.25; }
    .r { text-align: right; } .c { text-align: center; }
    .lines td { border-bottom: 0.5pt solid #000; height: 5.2mm; padding: 0.4mm 0 0; font-size: 10pt; vertical-align: bottom; }
    table.sig { width: 100%; border-collapse: collapse; margin-top: 8mm; }
    table.sig td { font-size: 10pt; vertical-align: top; }
    .code { position: absolute; bottom: 0; font-size: 7.5pt; }
  </style>
</head>
<body>
@foreach ($forms as $i => $f)
  @if (! $loop->first)<pagebreak />@endif
  <div class="center hdr">Philippine Science High School System<br>Campus: <u>&nbsp;&nbsp;{{ $campus }}&nbsp;&nbsp;</u></div>
  <div class="center hdr" style="margin-top:5mm;">Academic Performance Form</div>

  <table class="fld">
    <tr>
      <td width="16%">Name of Student:</td><td width="40%" class="val">{{ $f['name'] }}</td><td width="3%"></td>
      <td width="19%" style="padding-left:2mm;">Grade and Section:</td><td class="val">{{ $f['section'] }}</td>
    </tr>
    <tr>
      <td>Subject:</td><td class="val">{{ $f['subject'] }}</td><td></td>
      <td>Quarter:</td><td class="val">{{ $f['quarter'] }}</td>
    </tr>
  </table>

  <div class="sec">A. Academic Performance Rating</div>
  <table class="grid">
    <tr><th width="31%">Grade<br>Components/ Weights</th><th width="23%">Raw Score</th><th width="23%">Percentage<br>Equivalent</th><th>Remarks</th></tr>
    @foreach ($f['rows'] as $r)
      <tr><td>{{ $r['label'] }}</td><td class="c">{{ $r['raw'] }}</td><td class="c">{{ $r['percent'] }}</td><td></td></tr>
    @endforeach
    <tr><td class="c">TOTAL</td><td></td><td class="c">{{ $f['total'] }}</td><td></td></tr>
    <tr><td class="c">TENTATIVE GRADE</td><td></td><td class="c">{{ $f['tentative'] }}</td><td></td></tr>
    <tr><td class="c">PREVIOUS GRADE</td><td></td><td class="c">{{ $f['previous'] }}</td><td></td></tr>
    <tr><td class="c">FINAL GRADE</td><td></td><td class="c"><b>{{ $f['final'] }}</b></td><td></td></tr>
  </table>

  <div class="sec">B. Teacher's Intervention</div>
  <table class="grid">
    <tr><th width="17%">Date</th><th width="43%">Interventions Made</th><th>Remarks</th></tr>
    @foreach ($f['interventions'] as $r)
      <tr><td class="c">{{ $r['date'] }}</td><td>{{ $r['intervention'] }}</td><td>{{ $r['remarks'] }}</td></tr>
    @endforeach
  </table>

  <div class="sec" style="margin-top:4.5mm;">C. Anecdotal Reports and other Observations/Recommendations</div>
  <table class="lines" style="width:100%; border-collapse:collapse; margin-top:2mm;">
    @foreach ($f['anecdotal'] as $line)
      <tr><td width="100%">{{ $line }}@if ($line === '')&nbsp;@endif</td></tr>
    @endforeach
  </table>

  <table class="sig">
    <tr>
      <td width="58%" style="border-bottom:0.5pt solid #000; height:6mm; vertical-align:bottom; text-align:center;">{{ $f['teacher'] }}</td>
      <td width="8%"></td>
      <td style="border-bottom:0.5pt solid #000;"></td>
    </tr>
    <tr>
      <td style="padding-top:0.6mm;">Name and Signature of Subject Teacher</td><td></td>
      <td class="center" style="padding-top:0.6mm;">Date Submitted</td>
    </tr>
  </table>
  <div style="margin-top:5mm;">Noted:</div>
  <table class="sig" style="margin-top:2mm;">
    <tr>
      <td width="12%" style="vertical-align:bottom; white-space:nowrap;">Unit Head:</td>
      <td width="38%" style="border-bottom:0.5pt solid #000; height:6mm; vertical-align:bottom; text-align:center;">{{ $f['unit_head'] }}</td>
      <td width="5%"></td>
      <td width="12%" style="vertical-align:bottom; white-space:nowrap; padding-left:3mm;">CID Chief:</td>
      <td style="border-bottom:0.5pt solid #000; vertical-align:bottom; text-align:center;">
        @if (! empty($cidSig))
          @include('partials.signature.signed-image', ['image' => $cidSig['image'], 'signedAt' => $cidSig['signed_at'], 'signed' => true, 'center' => true, 'imgHeight' => '8mm', 'imgWidth' => '24mm'])
        @endif
        {{ $cidChief }}
      </td>
    </tr>
  </table>
  @if (! empty($sigFooter))
    <div style="margin-top:3mm;">@include('scm._qr')</div>
    <div style="clear:both; margin-top:1mm; font-size:6.5pt; color:#52657a;">Digitally signed — verify at {{ $sigFooter['url'] }}</div>
  @endif
@endforeach
</body>
</html>
