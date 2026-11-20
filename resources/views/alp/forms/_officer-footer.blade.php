{{-- QR + note shown when the ALP President/Treasurer has e-signed this form. $officerFooter from AlpPdfService::officerSignatureData(). --}}
@if(!empty($officerFooter))
<table style="margin-top:6px; width:100%;"><tr>
    <td style="width:60px; vertical-align:top;"><img src="data:image/svg+xml;base64,{{ $officerFooter['qr'] }}" alt="" style="width:52px; height:52px;"></td>
    <td style="font-size:8pt; color:#334155; vertical-align:top;">
        <strong>E-signed by the ALP officer(s).</strong><br>
        Scan the QR code to verify the signatures: {{ $officerFooter['url'] }}
    </td>
</tr></table>
@endif
