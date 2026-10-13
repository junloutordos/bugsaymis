{{--
  Digital signature block — two columns: signature image | "Digitally signed by", name, date & time.
  Table-based (mPDF has no flex/grid); inline styles only so it renders identically in mPDF and browsers.

  @param string|null $image       signature image data URI
  @param string|null $name        signer's name
  @param mixed       $signedAt    Carbon|string|null — formatted by DigitalSignatureService::formatSignedAt()
  @param bool        $historical  signature recorded after the fact (neutral label)
  @param string|null $position    optional line under the name
  @param int         $imgHeight   max signature image height in px (default 44)
  @param bool        $center      center the block (default: left-aligned)
--}}
@php
    $__label = !empty($historical) ? 'Recorded signature by' : 'Digitally signed by';
    $__when  = \App\Services\DigitalSignatureService::formatSignedAt($signedAt ?? null);
    $__h     = $imgHeight ?? 44;
@endphp
<table style="border-collapse:collapse;border:1px solid #cbd5e1;font-family:Arial,Helvetica,sans-serif;margin:{{ !empty($center) ? '0 auto' : '0' }};">
  <tr>
    @if(!empty($image))
    <td style="width:{{ (int) round($__h * 2.6) }}px;padding:6px 10px;border:none;border-right:1px solid #e2e8f0;background:#f8fafc;text-align:center;vertical-align:middle;">
      <img src="{{ $image }}" alt="Digital Signature" style="max-height:{{ $__h }}px;max-width:{{ (int) round($__h * 2.6) }}px;">
    </td>
    @endif
    <td style="padding:6px 12px;border:none;text-align:left;vertical-align:middle;">
      <div style="font-size:7pt;font-weight:bold;letter-spacing:.3px;color:#475569;">&#10003;&nbsp;{{ $__label }}</div>
      <div style="font-size:9.5pt;font-weight:bold;color:#0f172a;margin-top:2px;">{{ $name ?? '—' }}</div>
      @if(!empty($position))
        <div style="font-size:7.5pt;color:#475569;">{{ $position }}</div>
      @endif
      @if($__when)
        <div style="font-size:7.5pt;color:#64748b;margin-top:2px;">{{ $__when }}</div>
      @endif
    </td>
  </tr>
</table>
