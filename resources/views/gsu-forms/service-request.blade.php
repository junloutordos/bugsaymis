@php
    use App\Support\GsuFormUi as U;
    $type = strtolower((string) $request->service_type);
@endphp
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

    <div class="title" style="margin-top:4pt;">REQUEST FOR SERVICES</div>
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

    {{-- Service requested --}}
    <table class="w100" style="margin-top:4pt;">
      <tr>
        <td class="lbl" style="width:24%;vertical-align:top;">Service Requested:</td>
        <td style="width:34%;vertical-align:top;">{!! U::box($type === 'reproduction') !!} Reproduction</td>
        <td style="width:18%;vertical-align:top;">{!! U::box($type === 'security') !!} Security</td>
        <td style="vertical-align:top;">{!! U::box($type === 'janitorial') !!} Janitorial</td>
      </tr>
      <tr>
        <td></td>
        <td colspan="3" style="padding-top:3pt;">
          <table><tr>
            <td class="rule" style="width:46pt;text-align:center;">{{ $type === 'reproduction' ? $request->copies : '' }}</td>
            <td class="hint" style="padding-left:4pt;">No. of copies</td>
          </tr></table>
        </td>
      </tr>
      <tr>
        <td></td>
        <td colspan="3" style="padding-top:3pt;">
          <table><tr>
            <td class="rule" style="width:46pt;text-align:center;">{{ $type === 'reproduction' ? $request->sheets_per_set : '' }}</td>
            <td class="hint" style="padding-left:4pt;">No. of sheets per set (for multiple copies)</td>
          </tr></table>
        </td>
      </tr>
    </table>

    {{-- Date / time --}}
    <table class="w100" style="margin-top:4pt;">
      <tr>
        <td class="lbl" style="width:24%;">Date/s Needed:</td>
        <td class="rule" style="width:26%;">{{ $dates }}</td>
        <td style="width:6%;"></td>
        <td class="lbl" style="width:15%;">Time Needed:</td>
        <td class="rule">{{ U::time($request->time_needed) }}</td>
      </tr>
    </table>

    <table class="w100" style="margin-top:4pt;">
      <tr><td class="lbl" style="width:24%;vertical-align:top;">Purpose/s:</td><td class="rule">{{ $request->purposes }}</td></tr>
    </table>
    <table class="w100" style="margin-top:4pt;">
      <tr><td class="lbl" style="width:24%;vertical-align:top;">Details:</td><td class="rule">{{ $request->details }}</td></tr>
    </table>

    {{-- Requested by / Recommending approval --}}
    <table class="w100" style="margin-top:6pt;">
      <tr>
        <td style="width:50%;padding-left:22pt;"><span class="lbl-i">Requested by:</span></td>
        <td style="width:50%;"><span class="lbl-i">Recommending Approval:</span></td>
      </tr>
      <tr>
        <td style="padding-left:22pt;padding-right:30pt;">
          @include('gsu-forms._sig', ['signer' => $reqSig, 'h' => 18])
          <div class="rule name" style="padding:0 0 1pt;">{{ $reqSig['name'] }}</div>
          <div class="cap">Name &amp; Signature of Requisitioner</div>
          <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0 3pt 0 0;width:34pt;">Position:</td><td class="rule" style="font-size:8pt;">{{ $reqSig['position'] }}</td></tr></table>
        </td>
        <td style="padding-right:18pt;">
          @include('gsu-forms._sig', ['signer' => $dcSig, 'h' => 18])
          <div class="rule name" style="padding:0 0 1pt;">{{ $dcSig['name'] }}</div>
          <div class="cap">Name &amp; Signature of Division Chief</div>
        </td>
      </tr>
    </table>

    {{-- FAD Chief / End user --}}
    <table class="w100" style="margin-top:4pt;">
      <tr>
        <td style="width:50%;padding-left:22pt;"><span class="lbl-i">{!! U::blank($marks['fad_approved']) !!} Approved / {!! U::blank($marks['fad_disapproved']) !!}Disapproved:</span></td>
        <td style="width:50%;"><span class="lbl">Acknowledged by the End User:</span></td>
      </tr>
      <tr>
        <td style="padding-left:22pt;">
          @include('gsu-forms._sig', ['signer' => $fadSig, 'h' => 18])
          <div class="name" style="text-align:left;">{!! $fadSig['name'] ? e($fadSig['name']) : '&nbsp;' !!}</div>
          <div class="cap">FAD Chief</div>
        </td>
        <td>
          @include('gsu-forms._sig', ['signer' => $endUserSig, 'h' => 18])
          <div class="name" style="text-align:left;">{!! $endUserSig['name'] ? e($endUserSig['name']) : '&nbsp;' !!}</div>
          <div class="cap">End User</div>
        </td>
      </tr>
    </table>

    {{-- Remarks --}}
    <table class="w100" style="margin-top:4pt;">
      <tr>
        <td style="width:46%;"></td>
        <td class="cap" style="width:10%;vertical-align:top;padding-top:1pt;">Remarks:</td>
        <td style="width:22%;vertical-align:top;font-size:8.5pt;">{!! U::box($remarks['completed']) !!} Task successfully completed</td>
        <td style="vertical-align:top;font-size:8.5pt;">{!! U::box($remarks['cannot']) !!} Task cannot be completed<br>
          <span class="hint">Reason:</span> <span style="border-bottom:.5pt solid #000;">{{ $remarks['reason'] ?: '__________' }}</span></td>
      </tr>
      <tr>
        <td></td><td></td>
        <td colspan="2" style="padding-top:5pt;font-size:8.5pt;">{!! U::box($remarks['other'] !== '') !!} Other:
          <span style="border-bottom:.5pt solid #000;">{{ $remarks['other'] ?: '_______________' }}</span></td>
      </tr>
    </table>

    <div class="code" style="margin-top:4pt;">PSHS-00-F-GSM-01-Ver02-Rev1 05/08/2026</div>
  </div>
@endforeach

@include('gsu-forms._footer', ['footer' => $footer, 'reference' => 'Request for Services No. ' . $no, 'mt' => 0])

</body>
</html>
