{{-- Signature image + digital-signature stamp, bottom-aligned so it sits on the rule below it. --}}
@php $h = $h ?? 36; @endphp
<table style="margin:0 auto;"><tr>
  <td style="height:{{ $h }}pt;vertical-align:bottom;text-align:center;">
    @if(!empty($signer['uri']))<img src="{{ $signer['uri'] }}" alt="" class="sig-img">@else<span>&nbsp;</span>@endif
  </td>
  @if(!empty($signer['signed_at']))
  <td style="vertical-align:bottom;padding-left:4pt;">
    @include('partials.signature.stamp', ['signedAt' => $signer['signed_at'], 'historical' => $signer['historical'] ?? false, 'size' => 'sm', 'left' => true])
  </td>
  @endif
</tr></table>
