@php use App\Support\GsuFormUi as U; @endphp
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  @include('gsu-forms._style')
  <style>
    body { font-size: 9.5pt; }
    .grid td { padding: 0 6pt 3pt 0; vertical-align: top; font-size: 9pt; }
  </style>
</head>
<body>

  <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
  <div class="campus"><span class="lbl">CAMPUS/OFFICE:</span> <span style="border-bottom:.6pt solid #000;padding:0 14pt;">CARAGA REGION</span></div>

  <table class="w100" style="margin-top:12pt;">
    <tr>
      <td style="width:62%;"></td>
      <td style="width:38%;">
        <table class="w100">
          <tr><td class="lbl" style="width:78pt;">Reference No.:</td><td class="rule">{{ $no }}</td></tr>
          <tr><td class="lbl" style="padding-top:5pt;">Date:</td><td class="rule" style="padding-top:5pt;">{{ $date }}</td></tr>
        </table>
      </td>
    </tr>
  </table>

  <div class="title" style="margin-top:14pt;font-size:11.5pt;">PERMIT TO USE SCHOOL FACILITIES</div>

  {{-- Requestor block --}}
  <table class="w100" style="margin-top:14pt;">
    <tr>
      <td class="lbl" style="width:42%;">Name and Signature of Requestor:</td>
      <td class="rule" style="padding:0;">
        <table style="margin:0 auto;"><tr>
          <td style="vertical-align:bottom;height:22pt;">@if(!empty($reqSig['uri']))<img src="{{ $reqSig['uri'] }}" class="sig-img" style="max-height:22pt;" alt="">@endif</td>
          <td style="vertical-align:bottom;padding:0 6pt 1pt;font-size:10pt;font-weight:bold;">{{ strtoupper($reqSig['name']) }}</td>
          @if(!empty($reqSig['signed_at']))
          <td style="vertical-align:bottom;">@include('partials.signature.stamp', ['signedAt' => $reqSig['signed_at'], 'historical' => $reqSig['historical'], 'size' => 'sm', 'left' => true])</td>
          @endif
        </tr></table>
      </td>
    </tr>
    <tr><td class="lbl" style="padding-top:6pt;">Name of Club/Organization/Division/Unit:</td><td class="rule" style="padding-top:6pt;">{{ $unit }}</td></tr>
    <tr><td class="lbl" style="padding-top:6pt;">Activity:</td><td class="rule" style="padding-top:6pt;">{{ $request->activity }}</td></tr>
    <tr><td class="lbl" style="padding-top:6pt;">Purpose:</td><td class="rule" style="padding-top:6pt;">{{ $request->purpose }}</td></tr>
  </table>

  <table class="w100" style="margin-top:6pt;">
    <tr>
      <td class="lbl" style="width:42%;">Nature of Activity (please tick one)</td>
      <td style="width:19%;">{!! U::box($nature === 'Curricular') !!} Curricular</td>
      <td style="width:19%;">{!! U::box($nature === 'Co-Curricular') !!} Co-Curricular</td>
      <td>{!! U::box($nature === 'Others') !!} Others <span class="hint">(please specify)</span></td>
    </tr>
    <tr>
      <td colspan="3"></td>
      <td class="rule" style="padding-top:8pt;">{{ $natureOther }}</td>
    </tr>
  </table>

  <table class="w100" style="margin-top:14pt;">
    <tr>
      <td class="lbl" style="width:16%;">Date/s Needed:</td>
      <td class="rule" style="width:34%;">{{ $dates }}</td>
      <td style="width:6%;"></td>
      <td class="lbl" style="width:15%;">Time Needed:</td>
      <td class="rule">{{ $times }}</td>
    </tr>
    <tr>
      <td class="lbl" style="padding-top:7pt;">Participants:</td>
      <td class="rule" colspan="4" style="padding-top:7pt;">{{ $request->participants }}</td>
    </tr>
  </table>

  <table class="w100" style="margin-top:7pt;">
    <tr>
      <td class="lbl" style="width:11%;"># of Pax:</td>
      <td style="width:6%;">Male</td>
      <td class="rule" style="width:20%;text-align:center;">{{ $request->male }}</td>
      <td style="width:6%;"></td>
      <td style="width:10%;">Female:</td>
      <td class="rule" style="width:20%;text-align:center;">{{ $request->female }}</td>
      <td></td>
    </tr>
  </table>

  {{-- Venue --}}
  <table class="w100" style="margin-top:11pt;">
    <tr>
      <td class="lbl" style="width:11%;vertical-align:top;">Venue:</td>
      <td>
        <table class="grid w100">
          @foreach(array_chunk($venueOptions, 4) as $row)
          <tr>
            @foreach($row as $label)
              <td style="width:25%;">{!! U::box(in_array($label, $venueChecked, true)) !!} {{ $label }}</td>
            @endforeach
            @if(count($row) < 4)
              @for($i = count($row); $i < 4; $i++)<td></td>@endfor
            @endif
          </tr>
          @endforeach
          <tr>
            <td>{!! U::box(in_array('Dormitory', $venueChecked, true)) !!} Dormitory</td>
            <td colspan="3">{!! U::box($venueOther !== '') !!} Others <span style="border-bottom:.5pt solid #000;padding:0 4pt;">{{ $venueOther ?: '                              ' }}</span></td>
          </tr>
        </table>
      </td>
    </tr>
  </table>

  {{-- Equipment --}}
  <div class="lbl" style="margin-top:9pt;">List of Equipment/Facilities Needed:</div>
  <table class="grid w100" style="margin-top:4pt;margin-left:60pt;width:90%;">
    @foreach($equipmentRows as $pair)
    <tr>
      @foreach($pair as $item)
        @if($item)
        <td style="width:50%;">{!! U::box($item['checked']) !!} {{ $item['label'] }}
          <span style="border-bottom:.5pt solid #000;">&nbsp;{{ $item['qty'] ?: '' }}@if(!$item['qty'])&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;@endif&nbsp;</span> pieces</td>
        @else
        <td></td>
        @endif
      @endforeach
    </tr>
    @endforeach
    <tr>
      <td colspan="2">{!! U::box($othersText !== '') !!} Others <span style="border-bottom:.5pt solid #000;padding:0 4pt;">{{ $othersText ?: '                                                                    ' }}</span></td>
    </tr>
  </table>

  <table class="w100" style="margin-top:8pt;">
    <tr>
      <td class="lbl" style="width:34pt;vertical-align:top;">Note:</td>
      <td style="font-size:8.5pt;">Separate form shall be filled for request for security, janitorial and IT services for the activity.</td>
    </tr>
  </table>

  <table class="w100" style="margin-top:12pt;">
    <tr><td class="lbl" style="width:62pt;">REMARKS:</td><td class="rule">{{ $request->remarks }}</td></tr>
  </table>

  {{-- Signatories --}}
  <table class="w100" style="margin-top:14pt;">
    <tr>
      <td style="width:50%;padding-left:6pt;"><span class="lbl">Recommending Approval:</span></td>
      <td><span class="lbl">Approved:</span></td>
    </tr>
    <tr>
      <td style="padding:0 40pt 0 6pt;">
        @include('gsu-forms._sig', ['signer' => $dcSig, 'h' => 32])
        <div class="rule name" style="padding:0 0 1pt;">{!! $dcSig['name'] ? e($dcSig['name']) : '&nbsp;' !!}</div>
        <div class="cap" style="text-align:center;">Division Head Concerned</div>
      </td>
      <td style="padding-right:60pt;">
        @include('gsu-forms._sig', ['signer' => $fadSig, 'h' => 32])
        <div class="rule name" style="padding:0 0 1pt;">{!! $fadSig['name'] ? e($fadSig['name']) : '&nbsp;' !!}</div>
        <div class="cap" style="text-align:center;">FAD Chief</div>
      </td>
    </tr>
  </table>

  <div class="code" style="margin-top:14pt;">PSHS-00-F-GSM-02-Ver02-Rev0-02/01/20</div>

  @include('gsu-forms._footer', ['footer' => $footer, 'reference' => 'Facility Permit Ref. ' . $no, 'mt' => 8])

</body>
</html>
