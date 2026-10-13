{{--
  Signature image with its "Digitally signed" label in ONE row: [ image ] [ ✓ Digitally signed / date · time ].
  Use this wherever a drawn signature sits on a form line, so the label can never drift away from the image.
  Table-based + inline styles (mPDF has no flex/grid; also renders in browser-print views).

  @param string|null $image       signature image data URI (null → label only)
  @param mixed       $signedAt    Carbon|string|null — formatted by DigitalSignatureService::formatSignedAt()
  @param bool        $signed      show the label even when $signedAt is unknown
  @param bool        $historical  signature recorded after the fact (neutral label)
  @param string|null $name        optional name inside the label (only where the name isn't printed nearby)
  @param bool        $center      center the row in its container (default: left)
  @param string      $imgHeight   max image height, CSS length (default 14mm)
  @param string      $imgWidth    max image width, CSS length (default 36mm)
  @param string|null $imgClass    CSS class for the <img>; when given, no inline size is applied (the page's CSS sizes it)
  @param string|null $boxHeight   reserve a fixed row height (kept even when unsigned); content is bottom-aligned
                                  so it sits on the line below
--}}
@php
    $__hasImg = !empty($image);
    $__label  = !empty($signed) || !empty($signedAt);
    $__cell   = 'border:none;padding:0;vertical-align:bottom;' . (!empty($boxHeight) ? 'height:' . $boxHeight . ';' : '');
    $__imgSty = empty($imgClass) ? 'max-height:' . ($imgHeight ?? '14mm') . ';max-width:' . ($imgWidth ?? '36mm') . ';' : '';
@endphp
@if($__hasImg || $__label || !empty($boxHeight))
<table style="border-collapse:collapse;margin:0 {{ !empty($center) ? 'auto' : '0' }};">
  <tr>
    @if($__hasImg)
    <td style="{{ $__cell }}{{ $__label ? 'padding-right:5px;' : '' }}">
      <img src="{{ $image }}" alt="Signature" @if(!empty($imgClass)) class="{{ $imgClass }}" @endif style="{{ $__imgSty }}">
    </td>
    @endif
    @if($__label)
    <td style="{{ $__cell }}">
      @include('partials.signature.stamp', ['signedAt' => $signedAt ?? null, 'historical' => $historical ?? false, 'name' => $name ?? null, 'size' => 'sm', 'flush' => true])
    </td>
    @endif
    @if(!$__hasImg && !$__label)
    <td style="{{ $__cell }}">&nbsp;</td>
    @endif
  </tr>
</table>
@endif
