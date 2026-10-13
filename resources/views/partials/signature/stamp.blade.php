{{--
  Compact "Digitally signed" stamp for form-faithful documents (the signature image stays on the
  form's own signature line — this only replaces the old green pill / plain text line).

  @param mixed       $signedAt    Carbon|string|null
  @param bool        $historical  signature recorded after the fact
  @param string|null $name        optional — pass only where the name isn't already printed on the form
  @param string      $size        'md' (default) | 'sm'
  @param bool        $center      center in its container (default: left-aligned, so it can't float away from the signature)
  @param bool        $flush       no top margin — set when the stamp sits in a row beside the signature image
--}}
@php
    $__when = \App\Services\DigitalSignatureService::formatSignedAt($signedAt ?? null);
    $__sm   = ($size ?? 'md') === 'sm';
    $__lbl  = !empty($historical) ? 'Recorded signature' : 'Digitally signed';
@endphp
<table style="border-collapse:collapse;margin:{{ !empty($flush) ? '0' : '3px' }} {{ !empty($center) ? 'auto' : '0' }} 0;font-family:Arial,Helvetica,sans-serif;">
  <tr>
    <td style="border:none;border-left:2px solid #475569;padding:1px 6px;text-align:left;line-height:1.25;">
      <div style="font-size:{{ $__sm ? '5.5pt' : '6.5pt' }};font-weight:bold;letter-spacing:.2px;color:#475569;">&#10003;&nbsp;{{ $__lbl }}@if(!empty($name)) &middot; {{ $name }}@endif</div>
      @if($__when)
        <div style="font-size:{{ $__sm ? '6pt' : '7pt' }};color:#64748b;">{{ $__when }}</div>
      @endif
    </td>
  </tr>
</table>
