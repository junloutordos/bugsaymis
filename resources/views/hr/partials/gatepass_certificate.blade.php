{{-- Certificate of Appearance (lower half of the gate pass sheet). mPDF-safe: tables and inline styles only.
     @param string $rev    'rev1' | 'rev2'
     @param string $footer form code line --}}
@php
    $line = 'border-bottom:1px solid #000;';
    $blank = fn ($n) => str_repeat('&nbsp;', $n);
@endphp
<table style="width:100%;border:1px solid #000;border-collapse:collapse;margin-top:6px;">
  <tr><td style="padding:7px 10px 0;text-align:center;font-weight:bold;font-size:11pt;">CERTIFICATE OF APPEARANCE</td></tr>
  <tr><td style="padding:6px 10px 0;font-size:9pt;line-height:1.7;">
    This is to certify that I attended to Mr./ Ms. <span style="{{ $line }}">{!! $blank(34) !!}</span><br>
    @if($rev === 'rev1')
      of PSH-CRC &nbsp; on <span style="{{ $line }}">{!! $blank(16) !!}</span> at <span style="{{ $line }}">{!! $blank(16) !!}</span> a.m./p.m.
    @else
      of PSHS - <span style="{{ $line }}">{!! $blank(14) !!}</span> on <span style="{{ $line }}">{!! $blank(18) !!}</span> at <span style="{{ $line }}">{!! $blank(14) !!}</span> a.m./p.m.
    @endif
    <br>when he/she transacted business with my Agency/ Company.
  </td></tr>
  <tr><td style="padding:22px 10px 0;">
    <table style="width:100%;border-collapse:collapse;"><tr>
      <td style="width:45%;">&nbsp;</td>
      <td style="width:55%;border-top:1px solid #000;font-size:9pt;padding-top:2px;">
        Signature over Printed Name<br>of Attending Employee/ Position<br><br>
        Date <span style="{{ $line }}">{!! $blank(30) !!}</span>
      </td>
    </tr></table>
  </td></tr>
  <tr><td style="padding:8px 10px 0;font-size:9pt;line-height:2.1;">
    Name of Agency/ies: <span style="{{ $line }}">{!! $blank(70) !!}</span><br>
    <span style="{{ $line }}">{!! $blank(88) !!}</span><br>
    Address: <span style="{{ $line }}">{!! $blank(80) !!}</span><br>
    <span style="{{ $line }}">{!! $blank(88) !!}</span><br>
    Tel. No.: <span style="{{ $line }}">{!! $blank(60) !!}</span>
  </td></tr>
  <tr><td style="padding:8px 10px 0;font-size:8pt;">In case an employee buys office supplies, said employee shall attach an authenticated copy of OR of purchase.</td></tr>
  <tr><td style="padding:4px 10px 6px;font-size:8pt;">{{ $footer }}</td></tr>
</table>
