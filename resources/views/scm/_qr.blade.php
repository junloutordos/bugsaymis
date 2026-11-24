{{-- The packet's verification QR with its caption: always the LAST thing under the signatory blocks. --}}
<table align="right" style="border-collapse:collapse;"><tr>
  <td style="border:none; padding:0 2mm 0 0; vertical-align:middle; text-align:right;"><div style="font-size:7pt; font-weight:bold; color:#0b2545;">Digitally signed document</div><div style="font-size:6pt; color:#52657a;">@if (isset($sigFooter['total']) && $sigFooter['count'] < $sigFooter['total']){{ $sigFooter['count'] }} of {{ $sigFooter['total'] }} signatures @else{{ $sigFooter['count'] }} signature{{ $sigFooter['count'] === 1 ? '' : 's' }} @endif· scan to verify</div></td>
  <td style="border:none; padding:0; vertical-align:middle;"><img src="data:image/svg+xml;base64,{{ $sigFooter['qr'] }}" style="width:12mm; height:12mm;" alt="Verification QR"></td>
</tr></table>
