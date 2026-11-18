{{-- Release signatures, one block per distinct signature. $sigs = list of ReportService::releaseSignatureBlock() arrays; prints nothing when empty (pre-signing releases). --}}
@foreach (($sigs ?? []) as $sig)
@php
    $__n = (int) ($sig['count'] ?? 0);
    $__scope = ($__n > 0 && count($sigs) > 1) ? ' · '.$__n.' '.($__n === 1 ? 'result' : 'results') : '';
@endphp
<table style="width:100%;border-collapse:collapse;margin-top:14pt;page-break-inside:avoid;">
  <tr>
    <td style="width:62%;vertical-align:bottom;border:none;padding:0;">
      <div style="font-size:6.5pt;font-weight:bold;letter-spacing:.3pt;color:#475569;text-transform:uppercase;">Released and digitally signed{{ $__scope }}</div>
      @if (!empty($sig['signature_uri']))<img src="{{ $sig['signature_uri'] }}" alt="Signature" style="max-height:14mm;max-width:42mm;margin-top:3pt;">@endif
      <div style="border-top:0.6pt solid #1e3a5f;width:62mm;margin-top:2pt;padding-top:2pt;">
        <div style="font-size:9pt;font-weight:bold;color:#1e3a5f;">{{ $sig['name'] }}</div>
        <div style="font-size:7.5pt;color:#4b5563;">{{ $sig['title'] }}</div>
        @if ($sig['signed_at'])<div style="font-size:7pt;color:#6b7280;">{{ $sig['signed_at'] }}</div>@endif
      </div>
    </td>
    <td style="width:38%;vertical-align:bottom;text-align:right;border:none;padding:0;">
      <img src="data:image/svg+xml;base64,{{ $sig['qr_svg_base64'] }}" style="width:62px;height:62px;">
      <div style="font-size:5.5pt;color:#6b7280;">Scan to verify authenticity</div>
    </td>
  </tr>
</table>
@endforeach
