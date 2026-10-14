{{-- Template footer for a class-record quarter. Neutral document styling; mPDF-safe (tables, no flex). --}}
@php
    $cell = 'vertical-align:top; padding:0 6px;';
    $activities = collect($footer['legend']['activities']);
    $perColumn = (int) max(1, ceil($activities->count() / 2));
    $sigCount = count($footer['signatories']);
    $sigWidth = floor(100 / $sigCount);
    // Shared records print one signature block per teacher: widen the "Prepared by" column to fit them.
    $teacherCount = max(1, count($footer['signatories'][0]['teachers'] ?? []));
    $preparedWidth = $teacherCount > 1 ? min(55, (int) round($sigWidth * (1 + 0.8 * ($teacherCount - 1)))) : $sigWidth;
    $otherWidth = $sigCount > 1 ? floor((100 - $preparedWidth) / ($sigCount - 1)) : 100;
@endphp
<div style="page-break-inside: avoid; margin-top:10px; font-size:7pt; color:#111;">
    <table style="width:100%; border-collapse:collapse;" autosize="1">
        <tr>
            <td style="{{ $cell }} width:{{ $preparedWidth }}%;"><b>{{ $footer['signatories'][0]['label'] }}</b></td>
            <td style="{{ $cell }} width:{{ 100 - $preparedWidth }}%;" colspan="{{ $sigCount - 1 }}"><b>{{ $footer['signatories'][1]['label'] }}</b></td>
        </tr>
        <tr>
            @foreach ($footer['signatories'] as $s)
                @php $blocks = $s['teachers'] ?? []; @endphp
                <td style="{{ $cell }} padding-top:2mm; width:{{ $s['key'] === 'prepared' ? $preparedWidth : $otherWidth }}%;">
                    @if (count($blocks) > 1)
                        <table style="width:100%; border-collapse:collapse;"><tr>
                            @foreach ($blocks as $t)
                                <td style="vertical-align:top; padding:0 6px 0 0; width:{{ floor(100 / count($blocks)) }}%;">
                                    @include('partials.signature.signed-image', [
                                        'image'     => $t['signature_uri'],
                                        'signed'    => (bool) $t['signed'],
                                        'signedAt'  => $t['signed_at_raw'] ?? null,
                                        'boxHeight' => '18mm',
                                        'imgHeight' => '15mm',
                                        'imgWidth'  => '34mm',
                                    ])
                                    <div style="font-weight:bold; text-transform:uppercase;">{{ $t['name'] ?: ' ' }}</div>
                                    <div>{{ $t['position'] }}</div>
                                </td>
                            @endforeach
                        </tr></table>
                    @else
                        @include('partials.signature.signed-image', [
                            'image'     => $s['signature_uri'],
                            'signed'    => (bool) $s['signed'],
                            'signedAt'  => $s['signed_at_raw'] ?? null,
                            'boxHeight' => '18mm',
                            'imgHeight' => '15mm',
                            'imgWidth'  => '34mm',
                        ])
                        <div style="font-weight:bold; text-transform:uppercase;">{{ $s['name'] ?: ' ' }}</div>
                        <div>{{ $s['position'] }}</div>
                    @endif
                    @if (! $s['signed'] && ! empty($s['pending']))
                        <div style="font-size:6pt; color:#444;">Pending approval</div>
                    @endif
                    @foreach ($s['dates'] as $d)
                        <div>{{ $d['label'] }} <span style="border-bottom:0.4pt solid #666;">{!! $d['value'] !== '' ? e($d['value']) : str_repeat('&nbsp;', 22) !!}</span></div>
                    @endforeach
                </td>
            @endforeach
        </tr>
    </table>

    <div style="margin-top:8px; line-height:1.5;">
        @foreach ($footer['certifications'] as $i => $text)
            <div>{{ chr(97 + $i) }}. {{ $text }}</div>
        @endforeach
    </div>

    <table style="width:100%; border-collapse:collapse; margin-top:8px;" autosize="1">
        <tr>
            <td style="width:30%; vertical-align:top; padding-right:10px;">
                <b>Legend:</b>
                <table style="border-collapse:collapse; margin-top:2px;">
                    @foreach ($footer['legend']['abbreviations'] as $a)
                        <tr><td style="padding:0 8px 0 0; font-weight:bold;">{{ $a['abbr'] }}</td><td style="padding:0;">{{ $a['meaning'] }}</td></tr>
                    @endforeach
                </table>
            </td>
            @foreach ($activities->chunk($perColumn) as $chunk)
                <td style="width:30%; vertical-align:top; padding-right:10px;">
                    <table style="border-collapse:collapse; width:100%;">
                        <tr><td style="padding-right:6px; font-weight:bold;">Activity</td><td style="padding-right:6px; font-weight:bold;">Title</td><td style="font-weight:bold;">Date</td></tr>
                        @foreach ($chunk as $act)
                            <tr><td style="padding-right:6px;">{{ $act['label'] }}</td><td style="padding-right:6px;">{{ $act['title'] }}</td><td>{{ $act['date'] }}</td></tr>
                        @endforeach
                    </table>
                </td>
            @endforeach
            @if ($footer['has_signature'])
                <td style="vertical-align:top; text-align:right; width:10%;">
                    <img src="data:image/svg+xml;base64,{{ $footer['qr_svg_base64'] }}" style="width:70px; height:70px;">
                    <div style="font-size:5.5pt; color:#444;">Scan to verify authenticity</div>
                </td>
            @endif
        </tr>
    </table>
</div>
