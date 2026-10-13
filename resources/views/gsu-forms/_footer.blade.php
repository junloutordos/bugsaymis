{{-- Compact uniform verification footer (QR + caption) — only when digital signatures exist. --}}
@if(!empty($footer) && ($footer['count'] ?? 0) > 0)
<table class="w100" style="margin-top:{{ $mt ?? 8 }}pt;border-top:.4pt solid #bbb;">
  <tr>
    <td style="width:36pt;padding-top:2pt;vertical-align:middle;">
      <img src="data:image/svg+xml;base64,{{ $footer['qr'] }}" style="width:32pt;height:32pt;" alt="Verification QR">
    </td>
    <td style="padding:2pt 0 0 6pt;vertical-align:middle;">
      <div style="font-size:8pt;font-weight:bold;">Digitally Signed Document</div>
      <div style="font-size:7pt;color:#444;">@if(!empty($reference)){{ $reference }} &mdash; @endif{{ $footer['count'] }} digital signature{{ $footer['count'] === 1 ? '' : 's' }} on record</div>
      <div style="font-size:6.5pt;color:#666;">Scan the QR code to verify all digital signatures and their authenticity.</div>
    </td>
  </tr>
</table>
@endif
