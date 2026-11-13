@props(['href', 'variant' => 'primary'])
{{--
    Bulletproof email button: the padded table cell carries the colour so the
    whole button stays filled in Outlook desktop (which ignores <a> padding).
    variant: primary (Atlas Blue, one per email) | secondary (outlined, navy) | danger (outlined, red text)
--}}
@php
    $primary = $variant === 'primary';
    $textColor = match ($variant) {
        'danger' => '#B91C1C',
        'secondary' => '#0A2A5E',
        default => '#FFFFFF',
    };
@endphp
<table role="presentation" class="btn-table" cellpadding="0" cellspacing="0" border="0" style="display:inline-block;margin:0 8px 8px 0;vertical-align:middle;">
    <tr>
        <td class="{{ $primary ? 'btn-cell' : 'btn-cell-secondary' }}" align="center" bgcolor="{{ $primary ? '#0068D6' : '#FFFFFF' }}" style="border-radius:8px;">
            <a href="{!! e($href, false) !!}" class="btn btn-{{ $primary ? 'primary' : ($variant === 'danger' ? 'danger' : 'secondary') }}" target="_blank" rel="noopener" style="color:{{ $textColor }}!important;">{{ $slot }}</a>
        </td>
    </tr>
</table>
