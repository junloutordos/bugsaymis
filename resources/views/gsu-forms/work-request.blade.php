@php
    use App\Support\GsuFormUi as U;
    // Ruled value block: text on the first rule, then blank rules up to $n lines in total.
    $lines = function (?string $text, int $n, int $cap = 88) {
        $text = trim((string) $text);
        $used = $text === '' ? 0 : (int) ceil(mb_strlen($text) / $cap);
        return max(0, $n - max(1, $used));
    };
@endphp
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  @include('gsu-forms._style')
  <style>
    body { font-size: 9pt; }
    .ruled td { border-bottom: .6pt solid #000; height: 12pt; padding: 0 3pt 1pt; font-size: 10pt; }
  </style>
</head>
<body>

  <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
  <div class="campus"><span class="lbl">CAMPUS:</span> <span style="border-bottom:.6pt solid #000;padding:0 14pt;">CARAGA REGION</span></div>
  <div class="title" style="margin-top:8pt;font-size:11.5pt;letter-spacing:.8pt;">WORK REQUEST FORM</div>

  <table class="w100" style="margin-top:3pt;">
    <tr>
      <td style="width:70%;"></td>
      <td class="lbl" style="width:26pt;">No.:</td>
      <td class="rule" style="text-align:center;">{{ $no }}</td>
    </tr>
  </table>

  {{-- A --}}
  <table class="w100" style="margin-top:6pt;">
    <tr>
      <td class="lbl" style="width:22pt;vertical-align:top;">A.</td>
      <td>To be filled up by Equipment end-user/Observer/PPF Representative. Attach copy of email if received by PPF Committee.</td>
    </tr>
  </table>

  <table class="w100 ruled" style="margin-top:8pt;margin-left:22pt;width:94%;">
    <tr><td class="lbl" style="width:48pt;border:none;vertical-align:bottom;">What:</td><td>{{ $request->issue }}</td></tr>
    @for($i = 0; $i < $lines($request->issue, 2); $i++)<tr><td style="border:none;"></td><td>&nbsp;</td></tr>@endfor
  </table>
  <table class="w100 ruled" style="margin-top:8pt;margin-left:22pt;width:94%;">
    <tr><td class="lbl" style="width:48pt;border:none;vertical-align:bottom;">Where:</td><td>{{ $where }}</td></tr>
    @for($i = 0; $i < $lines($where, 2); $i++)<tr><td style="border:none;"></td><td>&nbsp;</td></tr>@endfor
  </table>
  <table class="w100 ruled" style="margin-top:8pt;margin-left:22pt;width:94%;">
    <tr><td class="lbl" style="border:none;">Purpose:</td></tr>
  </table>
  <table class="w100 ruled" style="margin-left:22pt;width:94%;">
    <tr><td style="border:none;width:10pt;"></td><td>{{ $request->description }}</td></tr>
    @for($i = 0; $i < $lines($request->description, 4); $i++)<tr><td style="border:none;"></td><td>&nbsp;</td></tr>@endfor
  </table>

  <table class="w100" style="margin-top:7pt;">
    <tr>
      <td style="width:62%;"></td>
      <td>
        <div class="lbl-i" style="font-weight:normal;font-style:normal;">Requested by:</div>
        @include('gsu-forms._sig', ['signer' => $reqSig, 'h' => 22])
        <div class="rule name" style="padding:0 0 1pt;">{{ $reqSig['name'] }}</div>
        <div class="cap">Signature Over Printed Name</div>
        <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0;width:26pt;">Date:</td><td class="rule" style="font-size:9pt;">{{ $date }}</td></tr></table>
      </td>
    </tr>
  </table>

  {{-- B --}}
  <table class="w100" style="margin-top:7pt;">
    <tr>
      <td class="lbl" style="width:22pt;vertical-align:top;">B.</td>
      <td>To be filed-up by Supplier Officer/designated Custodian of EHCs or PPF Head.</td>
    </tr>
  </table>

  <div style="margin-top:8pt;margin-left:22pt;">Date of Last Maintenance</div>
  <table class="w100 ruled" style="margin-left:34pt;width:90%;">
    @for($i = 0; $i < 3; $i++)<tr><td>&nbsp;</td></tr>@endfor
  </table>
  <div style="margin-top:8pt;margin-left:22pt;">Details of Last Maintenance</div>
  <table class="w100 ruled" style="margin-left:34pt;width:90%;">
    @for($i = 0; $i < 3; $i++)<tr><td>&nbsp;</td></tr>@endfor
  </table>

  <table class="w100" style="margin-top:7pt;margin-left:22pt;width:96%;">
    <tr>
      <td style="width:120pt;">Expected Completion Date:</td>
      <td class="rule">{{ $expected }}</td>
    </tr>
  </table>

  <table class="w100" style="margin-top:8pt;">
    <tr>
      <td style="width:50%;padding-left:22pt;">Received by:</td>
      <td style="padding-left:12pt;">Approved by:</td>
    </tr>
    <tr>
      <td style="padding:0 30pt 0 22pt;">
        @include('gsu-forms._sig', ['signer' => $receivedSig, 'h' => 18])
        <div class="rule name" style="padding:0 0 1pt;text-align:left;">{!! $receivedSig['name'] ? e($receivedSig['name']) : '&nbsp;' !!}</div>
        <div class="cap">FAD Representative</div>
        <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0;width:26pt;">Date:</td><td class="rule" style="font-size:9pt;">{{ $receivedDate }}</td></tr></table>
      </td>
      <td style="padding:0 40pt 0 12pt;">
        @include('gsu-forms._sig', ['signer' => $fadSig, 'h' => 18])
        <div class="rule name" style="padding:0 0 1pt;text-align:left;">{!! $fadSig['name'] ? e($fadSig['name']) : '&nbsp;' !!}</div>
        <div class="cap">FAD CHIEF</div>
        <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0;width:26pt;">Date:</td><td class="rule" style="font-size:9pt;">{{ $fadDate }}</td></tr></table>
      </td>
    </tr>
  </table>

  <div style="margin-top:7pt;border-top:.6pt dashed #000;"></div>

  {{-- C --}}
  <table class="w100" style="margin-top:6pt;">
    <tr>
      <td class="lbl" style="width:22pt;">C.</td>
      <td class="lbl">To be filled-up and signed by FAD/PPF Representative/Inspector:</td>
    </tr>
  </table>
  <table class="w100" style="margin-top:6pt;">
    <tr>
      <td style="width:50%;padding-left:22pt;">Acted by:</td>
      <td style="padding-left:12pt;">Inspected by:</td>
    </tr>
    <tr>
      <td style="padding:0 30pt 0 22pt;">
        @include('gsu-forms._sig', ['signer' => $actedSig, 'h' => 18])
        <div class="rule name" style="padding:0 0 1pt;text-align:left;">{!! $actedSig['name'] ? e($actedSig['name']) : '&nbsp;' !!}</div>
        <div class="cap">FAD/PPF Representative / Date: <span style="font-size:9pt;">{{ $actedDate }}</span></div>
      </td>
      <td style="padding:0 40pt 0 12pt;">
        @include('gsu-forms._sig', ['signer' => $endUserSig, 'h' => 18])
        <div class="rule name" style="padding:0 0 1pt;text-align:left;">{!! $endUserSig['name'] ? e($endUserSig['name']) : '&nbsp;' !!}</div>
        <div class="cap">End User / Date: <span style="font-size:9pt;">{{ $endUserDate }}</span></div>
      </td>
    </tr>
  </table>

  <table class="w100" style="margin-top:7pt;">
    <tr>
      <td style="width:22pt;"></td>
      <td style="width:50pt;vertical-align:top;">Remarks:</td>
      <td style="width:40%;vertical-align:top;">{!! U::box($remarks['completed']) !!} Tasks successfully<br><span style="padding-left:16pt;">completed and</span><br><span style="padding-left:16pt;">functional/working</span></td>
      <td style="vertical-align:top;">{!! U::box($remarks['cannot']) !!} Task cannot be<br><span style="padding-left:16pt;">completed due to</span><br><span style="padding-left:16pt;">irreparable</span></td>
    </tr>
  </table>

  <div class="code" style="margin-top:6pt;">PSHS-00-F-GSM-09-Ver02-Rev1-02/07/22</div>

  @include('gsu-forms._footer', ['footer' => $footer, 'reference' => 'Work Request No. ' . $no, 'mt' => 2])

</body>
</html>
