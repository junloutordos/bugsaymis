{{-- One signatory cell: the drawn signature (with its "Digitally signed" stamp) above the line, else blank space for a wet signature. --}}
<td colspan="{{ $span }}" width="{{ round($span * 100 / 6, 3) }}%">
  <div style="height:11mm;">
    @if (! empty($p['sig']))
      @include('partials.signature.signed-image', ['image' => $p['sig']['image'], 'signedAt' => $p['sig']['signed_at'], 'signed' => true, 'center' => true, 'imgHeight' => '9mm', 'imgWidth' => '26mm', 'boxHeight' => '11mm'])
    @else
      &nbsp;
    @endif
  </div>
  <table align="center" style="width:52mm; border-collapse:collapse;"><tr><td class="sigs-line"><div class="sigs-name">{{ $p['name'] }}</div><div class="sigs-role">{{ $p['title'] }}</div></td></tr></table>
</td>
