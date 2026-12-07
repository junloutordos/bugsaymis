<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: dejavusans, sans-serif; font-size: 8pt; color: #111; }
    .hd { text-align: center; font-weight: bold; }
    .hd .org { font-size: 10pt; }
    .hd .ttl { font-size: 11pt; margin-top: 6px; }
    table.grid { border-collapse: collapse; width: 100%; margin-top: 8px; }
    table.grid td, table.grid th { border: 0.6pt solid #333; padding: 2.2pt 3pt; }
    th.day { text-align: center; font-weight: normal; }
    th.sc, td.sc { text-align: center; width: 4.6mm; padding: 2pt 0; }
    td.no { width: 7mm; text-align: center; }
    tr.head th { background: #d9d9d9; font-weight: bold; }
    td.mark { font-weight: bold; }
    .foot td { border: 0.6pt solid #333; }
    .lbl { text-align: right; border: none !important; padding-right: 6px; }
    .meta { margin-top: 8px; font-size: 7.5pt; }
    .sig img { height: 7mm; }
    .nr { color: #666; }
    .pb { page-break-after: always; }
</style>
</head>
<body>
@php
    $labels = [4 => 'Very Good', 3 => 'Good', 2 => 'Fair', 1 => 'Needs Improvement'];
    $weekEnd = \Carbon\Carbon::parse($week['week_start'])->addDays(4);
@endphp
@forelse($week['rooms'] as $room)
    <div class="{{ ! $loop->last ? 'pb' : '' }}">
        <div class="hd">
            <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
            <div>CAMPUS: Caraga Region Campus &nbsp;·&nbsp; {{ $hall === 'BRH' ? 'Boys' : 'Girls' }} Residence Hall ({{ $hall }})</div>
            <div class="ttl">GOOD HOUSEKEEPING CHECKLIST</div>
        </div>

        <table class="grid">
            <tr>
                <td colspan="2" style="border:none;"><b>Location: Dormitory Room No. {{ $room['room_number'] }}</b>
                    <div class="nr">Week of {{ \Carbon\Carbon::parse($week['week_start'])->format('F j') }} – {{ $weekEnd->format('F j, Y') }}</div></td>
                @foreach($week['days'] as $d)
                    <th class="day" colspan="4">{{ $d['label'] }}<br><span style="font-size:6.5pt;">{{ \Carbon\Carbon::parse($d['date'])->format('M j') }}</span></th>
                @endforeach
            </tr>
            <tr class="head">
                <th class="no">No.</th>
                <th style="text-align:left;">Bedroom, Cabinet, Study Area, Toilet, and Shower</th>
                @foreach($week['days'] as $d) @for($s = 1; $s <= 4; $s++)<th class="sc">{{ $s }}</th>@endfor @endforeach
            </tr>
            @foreach($items as $n => $text)
                <tr>
                    <td class="no">{{ $n }}</td>
                    <td>{{ $text }}</td>
                    @foreach($room['days'] as $day)
                        @for($s = 1; $s <= 4; $s++)
                            <td class="sc mark">{{ $day && ($day['scores']["item_$n"] ?? null) === $s ? '✓' : '' }}</td>
                        @endfor
                    @endforeach
                </tr>
            @endforeach
            <tr class="foot">
                <td colspan="2" class="lbl"><b>Total Score</b></td>
                @foreach($room['days'] as $day)
                    <td colspan="4" style="text-align:center;">{{ $day ? rtrim(rtrim(number_format($day['total'], 2), '0'), '.') : '' }}</td>
                @endforeach
            </tr>
            <tr class="foot">
                <td colspan="2" class="lbl">Average · result</td>
                @foreach($room['days'] as $day)
                    <td colspan="4" style="text-align:center;">{{ $day ? number_format($day['average'], 2) . ' · ' . ($day['passed'] ? 'Passed' : 'Needs improvement') : '' }}</td>
                @endforeach
            </tr>
            <tr class="foot">
                <td colspan="2" class="lbl">Inspected by:</td>
                @foreach($week['days'] as $i => $d)
                    <td colspan="4" style="text-align:center;font-size:7pt;">{{ $room['days'][$i] ? $d['inspected_by'] : '' }}</td>
                @endforeach
            </tr>
            <tr class="foot">
                <td colspan="2" class="lbl">Conforme by:</td>
                @foreach($week['days'] as $i => $d)
                    <td colspan="4" class="sig" style="text-align:center;font-size:7pt;">
                        @if($room['days'][$i] && $d['conformed_by'])
                            @if($d['signature'])<img src="{{ $d['signature'] }}"><br>@endif
                            {{ $d['conformed_by'] }}<br><span class="nr">{{ $d['conformed_at'] }}</span>
                        @endif
                    </td>
                @endforeach
            </tr>
        </table>

        <div class="meta">
            <b>Legend:</b> 4 - Very Good, 3 - Good, 2 - Fair, 1 - Needs Improvement &nbsp;&nbsp; <b>Passing Score:</b> Average of 3<br>
            Note: Check items only that apply to your campus.
        </div>
    </div>
@empty
    <div class="hd"><div class="ttl">No rooms are set up for this hall.</div></div>
@endforelse
</body>
</html>
