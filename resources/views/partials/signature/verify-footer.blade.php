{{--
  Uniform "Digitally Signed Document" verification footer — QR + caption, same on every document.

  @param array       $footer     DigitalSignatureService::documentFooter() result ['qr','url','count']
  @param string|null $reference  optional document reference, e.g. "ITJRF #2026-0042"
  @param bool        $compact    slimmer box for forms that must stay on one page
--}}
@if(!empty($footer) && ($footer['count'] ?? 0) > 0)
@php($qrSize = !empty($compact) ? 42 : 65)
<div style="margin-top:{{ !empty($compact) ? 4 : 10 }}px;border:1px solid #e2e8f0;border-radius:5px;padding:{{ !empty($compact) ? '4px 10px' : '8px 12px' }};font-family:Arial,Helvetica,sans-serif;">
  <table style="width:100%;border:none;border-collapse:collapse;">
    <tr>
      <td style="border:none;padding:0;width:{{ $qrSize + 5 }}px;vertical-align:middle;">
        <img src="data:image/svg+xml;base64,{{ $footer['qr'] }}" style="width:{{ $qrSize }}px;height:{{ $qrSize }}px;display:block;" alt="Verification QR">
      </td>
      <td style="border:none;padding:0 0 0 10px;vertical-align:middle;">
        <div style="font-size:9px;font-weight:bold;color:#1e293b;margin-bottom:2px;">Digitally Signed Document</div>
        <div style="font-size:7.5px;color:#64748b;">@if(!empty($reference)){{ $reference }} &mdash; @endif{{ $footer['count'] }} digital signature{{ $footer['count'] === 1 ? '' : 's' }} on record</div>
        <div style="font-size:7px;color:#94a3b8;margin-top:2px;">Scan the QR code to verify all digital signatures and their authenticity</div>
      </td>
    </tr>
  </table>
</div>
@endif
