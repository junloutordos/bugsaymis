<p class="section-label" style="margin:28px 0 8px 0;">{{ $label }}</p>
<table role="presentation" class="details" width="100%" cellpadding="0" cellspacing="0" border="0">
    @foreach($data['kpis'] as $kpi)
    <tr><td class="lbl" style="padding:10px 14px;">{{ $kpi['label'] }}</td><td class="val" style="padding:10px 14px;font-weight:600;">{{ $kpi['value'] }}</td></tr>
    @endforeach
</table>
@include('emails.digest.partials.rollup', ['data' => $data])
<p style="margin:12px 0 0 0;"><a href="{{ $data['cta_url'] }}" style="color:#0068D6;font-weight:600;text-decoration:none;">{{ $ctaLabel }} &rarr;</a></p>
