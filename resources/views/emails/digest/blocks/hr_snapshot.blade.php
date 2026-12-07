<p class="section-label" style="margin:28px 0 8px 0;">{{ $label }}</p>
<table role="presentation" class="details" width="100%" cellpadding="0" cellspacing="0" border="0">
    @if(!empty($data['leave_balance_note']))
    <tr><td class="lbl" style="padding:10px 14px;">Leave balance</td><td class="val" style="padding:10px 14px;">{{ $data['leave_balance_note'] }}</td></tr>
    @endif
    @if(!empty($data['dtr_status']))
    <tr><td class="lbl" style="padding:10px 14px;">Latest DTR</td><td class="val" style="padding:10px 14px;">{{ $data['dtr_status'] }}</td></tr>
    @endif
</table>
<p style="margin:12px 0 0 0;"><a href="{{ $data['cta_url'] }}" style="color:#0068D6;font-weight:600;text-decoration:none;">{{ $ctaLabel }} &rarr;</a></p>
