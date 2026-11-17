{{-- Six-column base grid: 1 signatory spans all six (centred), 2 span three each, 3 span two each, so every row
     is spread evenly across the page and the rows line up with each other. Signed roles show the signer's
     drawn signature and a "Digitally signed" stamp above their name; the name is the signer's own. --}}
@if (! empty($blocks['prepared']['name']) || ! empty($blocks['checked']))
  <table class="sigs">
    <tr>@for ($i = 0; $i < 6; $i++)<td width="16.667%" style="height:0; font-size:1pt;">&nbsp;</td>@endfor</tr>
    @if (! empty($blocks['prepared']['name']))
      <tr class="sigs-gap"><td colspan="6">&nbsp;</td></tr>
      <tr><td colspan="6" class="sigs-lbl">Prepared by</td></tr>
      <tr>@include('scm._signature_slot', ['p' => $blocks['prepared'], 'span' => 3])
        <td colspan="3" style="vertical-align:bottom; text-align:right; padding-right:8mm;">
          @if (! empty($sigFooter))
            {{-- The verification QR sits in the free half of this row, so it never costs the page extra height. --}}
            <table align="right" style="border-collapse:collapse;"><tr>
              <td style="border:none; padding:0 2mm 0 0; vertical-align:middle; text-align:right;"><div style="font-size:7pt; font-weight:bold; color:#0b2545;">Digitally signed document</div><div style="font-size:6pt; color:#52657a;">{{ $sigFooter['count'] }} signature{{ $sigFooter['count'] === 1 ? '' : 's' }} · scan to verify</div></td>
              <td style="border:none; padding:0; vertical-align:middle;"><img src="data:image/svg+xml;base64,{{ $sigFooter['qr'] }}" style="width:14mm; height:14mm;" alt="Verification QR"></td>
            </tr></table>
          @endif
        </td></tr>
    @endif
    @if (! empty($blocks['checked']))
      <tr class="sigs-gap"><td colspan="6">&nbsp;</td></tr>
      <tr><td colspan="6" class="sigs-lbl">Checked by</td></tr>
      @foreach ($blocks['checked'] as $row)
        @php($n = min(count($row), 3))
        <tr>@foreach (array_slice($row, 0, 3) as $p)@include('scm._signature_slot', ['p' => $p, 'span' => intdiv(6, $n)])@endforeach</tr>
      @endforeach
    @endif
  </table>
@endif
