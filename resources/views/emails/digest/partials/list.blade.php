{{-- Shared section: heading, rows (optionally split into labelled groups), one call to action. Prints whitelisted fields only. --}}
@php $groups = $data['groups'] ?? [['label' => $label, 'items' => $data['items'] ?? [], 'count' => $data['count'] ?? null]]; @endphp
@foreach($groups as $part)
<p class="section-label" style="margin:28px 0 8px 0;">{{ $part['label'] }}@if(!empty($part['count'])) <span style="color:#0068D6;">· {{ $part['count'] }}</span>@endif</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid #E3EAF4;">
    @foreach($part['items'] as $item)
    <tr>
        <td style="padding:11px 0;border-bottom:1px solid #E3EAF4;">
            <a href="{{ $item['url'] }}" style="color:#0F172A;font-weight:600;text-decoration:none;">{{ $item['title'] }}</a>
            @if(!empty($item['meta']))<br><span class="muted" style="color:#64748B;font-size:13px;line-height:20px;">{{ $item['meta'] }}</span>@endif
        </td>
    </tr>
    @endforeach
</table>
@endforeach
@include('emails.digest.partials.rollup', ['data' => $data])
<p style="margin:12px 0 0 0;"><a href="{{ $data['cta_url'] }}" style="color:#0068D6;font-weight:600;text-decoration:none;">{{ $ctaLabel }} &rarr;</a></p>
