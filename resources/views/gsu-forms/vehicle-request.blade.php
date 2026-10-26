@php use App\Support\GsuFormUi as U; @endphp
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  @include('gsu-forms._style')
</head>
<body>

@foreach([1, 2] as $copy)
  <div style="{{ $copy === 2 ? 'margin-top:2pt;padding-top:4pt;border-top:.4pt dashed #999;' : '' }}">

    <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
    <div class="campus"><span class="lbl">Campus:</span> <span style="border-bottom:.6pt solid #000;padding:0 14pt;">CARAGA REGION</span></div>

    <div class="title" style="margin-top:8pt;">PERMIT TO USE SCHOOL VEHICLE</div>
    <table class="w100" style="margin-top:1pt;">
      <tr>
        <td style="width:62%;"></td>
        <td style="width:38%;">
          <table class="w100">
            <tr><td class="lbl" style="width:28pt;">No:</td><td class="rule">{{ $no }}</td></tr>
            <tr><td class="lbl" style="padding-top:4pt;">Date:</td><td class="rule" style="padding-top:4pt;">{{ $date }}</td></tr>
          </table>
        </td>
      </tr>
    </table>

    <table class="w100" style="margin-top:9pt;">
      <tr>
        <td class="lbl" style="width:22%;">Vehicle Requested:</td>
        <td class="rule" style="width:34%;">{{ $request->vehicle_type }}</td>
        <td></td>
      </tr>
    </table>

    <table class="w100" style="margin-top:9pt;">
      <tr>
        <td style="width:50%;padding-right:14pt;vertical-align:top;">
          <table class="w100">
            <tr><td class="lbl" style="width:34%;">Date of Trip:</td><td class="rule">{{ $dates }}</td></tr>
            <tr><td class="lbl" style="padding-top:4pt;">No. of Passengers:</td><td class="rule" style="padding-top:4pt;">{{ $request->passengers }}</td></tr>
            <tr><td class="lbl" style="padding-top:4pt;vertical-align:top;">Destination/s:</td><td class="rule" style="padding-top:4pt;">{{ $request->destination }}</td></tr>
            @for($i = 0; $i < max(0, 3 - (int) (ceil(mb_strlen((string) $request->destination) / 34) - 1)); $i++)<tr><td></td><td class="rule" style="padding-top:2pt;font-size:7pt;">&nbsp;</td></tr>@endfor
          </table>
        </td>
        <td style="width:50%;vertical-align:top;">
          <table class="w100">
            <tr><td class="lbl" style="width:34%;">Time of Departure:</td><td class="rule">{{ U::time($request->time_of_departure) }}</td></tr>
            <tr><td class="lbl" style="padding-top:4pt;">Time of Arrival:</td><td class="rule" style="padding-top:4pt;">{{ U::time($request->eta) }}</td></tr>
            <tr><td class="lbl" style="padding-top:4pt;vertical-align:top;">Purpose/s:</td><td class="rule" style="padding-top:4pt;">{{ $request->purpose }}</td></tr>
            @for($i = 0; $i < max(0, 3 - (int) (ceil(mb_strlen((string) $request->purpose) / 34) - 1)); $i++)<tr><td></td><td class="rule" style="padding-top:2pt;font-size:7pt;">&nbsp;</td></tr>@endfor
          </table>
        </td>
      </tr>
    </table>

    <div style="margin-top:8pt;padding-left:22pt;"><span class="lbl-i">Requested by:</span></div>
    <table class="w100">
      <tr>
        <td style="width:50%;padding-left:22pt;padding-right:40pt;">
          @include('gsu-forms._sig', ['signer' => $reqSig, 'h' => 26])
          <div class="rule name" style="padding:0 0 1pt;">{{ $reqSig['name'] }}</div>
          <div class="cap">Name &amp; Signature of Requisitioner</div>
          <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0 3pt 0 0;width:34pt;">Position:</td><td class="rule" style="font-size:8pt;">{{ $reqSig['position'] }}</td></tr></table>
        </td>
        <td></td>
      </tr>
    </table>

    <table class="w100" style="margin-top:12pt;">
      <tr>
        <td style="width:50%;padding-left:22pt;"><span class="lbl-i">Recommending {!! U::blank($marks['dc_approved']) !!} Approval / {!! U::blank($marks['dc_disapproved']) !!}Disapproval:</span></td>
        <td style="width:50%;"><span class="lbl-i">{!! U::blank($marks['fad_approved']) !!} Approved / {!! U::blank($marks['fad_disapproved']) !!}Disapproved:</span></td>
      </tr>
      <tr>
        <td style="padding-left:22pt;">
          @include('gsu-forms._sig', ['signer' => $dcSig, 'h' => 26])
          <div class="name" style="text-align:left;">{!! $dcSig['name'] ? e($dcSig['name']) : '&nbsp;' !!}</div>
          <div class="cap">Division Chief</div>
        </td>
        <td>
          @include('gsu-forms._sig', ['signer' => $fadSig, 'h' => 26])
          <div class="name" style="text-align:left;">{!! $fadSig['name'] ? e($fadSig['name']) : '&nbsp;' !!}</div>
          <div class="cap">FAD Chief</div>
        </td>
      </tr>
    </table>

    <div class="code" style="margin-top:8pt;">PSHS-00-F-GSM-03-Ver02-Rev1 05/08/2026</div>
  </div>
@endforeach

@include('gsu-forms._footer', ['footer' => $footer, 'reference' => 'Vehicle Permit No. ' . $no, 'mt' => 0])

{{-- Page 2: the driver's trip ticket (the verification footer above already covers this document) --}}
<pagebreak />
@include('gsu-forms._trip-ticket')

</body>
</html>
