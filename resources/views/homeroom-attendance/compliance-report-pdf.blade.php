@php
    use Illuminate\Support\Carbon;
    $fmt = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';
    $short = fn ($d) => Carbon::parse($d)->format('M j');
    $rate = fn ($r) => $r === null ? '—' : $r.'%';
@endphp
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    * { font-family: 'dejavusans', sans-serif; }
    body { font-size: 9.5px; color: #1b2430; }
    .center { text-align: center; }
    .org { font-size: 10px; font-weight: bold; letter-spacing: .3px; }
    .muted { color: #5b6573; }
    h1 { font-size: 14px; margin: 5px 0 1px; }
    h2 { font-size: 11px; margin: 14px 0 4px; padding-bottom: 3px; border-bottom: 1.5px solid #1f2a44; color: #1f2a44; }
    h3 { font-size: 9.5px; margin: 10px 0 3px; color: #1f2a44; text-transform: uppercase; letter-spacing: .4px; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #eef1f6; color: #3a4556; font-size: 8px; text-transform: uppercase; letter-spacing: .3px; text-align: left; padding: 4px 5px; border: 0.5px solid #c5ccd8; }
    td { padding: 4px 5px; border: 0.5px solid #d3d9e3; vertical-align: top; }
    .num { text-align: center; }
    .bad { color: #b42318; font-weight: bold; }
    .ok { color: #067647; font-weight: bold; }
    .warn { color: #b54708; font-weight: bold; }
    .stat td { border: none; padding: 0 8px 0 0; }
    .stat .v { font-size: 15px; font-weight: bold; color: #1f2a44; }
    .stat .l { font-size: 7.5px; text-transform: uppercase; color: #5b6573; letter-spacing: .3px; }
    .note { font-size: 8px; color: #5b6573; margin-top: 3px; }
    .sig td { border: none; padding-top: 26px; width: 50%; }
    .line { border-top: 0.6px solid #333; padding-top: 2px; font-size: 8.5px; }
    .pb { page-break-before: always; }
</style>
</head>
<body>
@foreach($report['sections'] as $i => $s)
    <div class="{{ $i > 0 ? 'pb' : '' }}">
        <div class="center">
            <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM — CARAGA REGION CAMPUS</div>
            <h1>Subject Teacher Attendance Compliance</h1>
            <div class="muted">School Year {{ $report['school_year'] }} · {{ $report['quarter_label'] }}
                @if($s['from']) · {{ $fmt($s['from']) }} – {{ $fmt($s['to']) }} ({{ $s['school_days'] }} school days) @endif</div>
        </div>

        <h2>{{ $s['name'] }}@if($s['adviser']) <span class="muted" style="font-weight:normal;font-size:9px;">· Adviser: {{ $s['adviser'] }}</span>@endif</h2>

        <table class="stat" style="width:100%;margin-top:6px;"><tr>
            <td><div class="v" style="font-size:16px;font-weight:bold;color:#1f2a44;">{{ $rate($s['summary']['rate']) }}</div><div class="l" style="font-size:7.5px;text-transform:uppercase;color:#5b6573;">Compliance rate</div></td>
            <td><div class="v" style="font-size:16px;font-weight:bold;color:#1f2a44;">{{ $s['summary']['expected'] }}</div><div class="l" style="font-size:7.5px;text-transform:uppercase;color:#5b6573;">Class meetings</div></td>
            <td><div class="v" style="font-size:16px;font-weight:bold;color:#1f2a44;">{{ $s['summary']['logged'] }}</div><div class="l" style="font-size:7.5px;text-transform:uppercase;color:#5b6573;">Logged</div></td>
            <td><div class="v {{ $s['summary']['missing'] ? 'bad' : '' }}" style="font-size:16px;font-weight:bold;">{{ $s['summary']['missing'] }}</div><div class="l" style="font-size:7.5px;text-transform:uppercase;color:#5b6573;">Not logged</div></td>
            <td><div class="v" style="font-size:16px;font-weight:bold;color:#1f2a44;">{{ $s['summary']['pending'] }}</div><div class="l" style="font-size:7.5px;text-transform:uppercase;color:#5b6573;">Pending (today)</div></td>
            <td><div class="v" style="font-size:16px;font-weight:bold;color:#1f2a44;">{{ $s['summary']['waived'] ?? 0 }}</div><div class="l" style="font-size:7.5px;text-transform:uppercase;color:#5b6573;">Waived</div></td>
        </tr></table>
        <div class="note">Rate = logged ÷ (logged + not logged). Today and waived meetings are not counted against a teacher.</div>

        <h3>Compliance by subject</h3>
        <table>
            <tr><th>Subject</th><th>Teacher</th><th class="num" style="width:44px">Meetings</th><th class="num" style="width:40px">Logged</th><th class="num" style="width:48px">Not logged</th><th class="num" style="width:40px">Waived</th><th class="num" style="width:38px">Rate</th></tr>
            @forelse($s['subjects'] as $r)
                <tr>
                    <td>{{ $r['subject'] }}</td><td>{{ $r['teacher'] }}</td>
                    <td class="num">{{ $r['expected'] }}</td><td class="num">{{ $r['logged'] }}</td>
                    <td class="num {{ $r['missing'] ? 'bad' : '' }}">{{ $r['missing'] }}</td>
                    <td class="num">{{ $r['waived'] }}</td>
                    <td class="num {{ $r['rate'] === null ? '' : ($r['rate'] >= 90 ? 'ok' : ($r['rate'] >= 70 ? 'warn' : 'bad')) }}">{{ $rate($r['rate']) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">No scheduled subjects found for this section.</td></tr>
            @endforelse
        </table>

        <h3>Attendance still not logged</h3>
        @if($s['missing'])
            <table>
                <tr><th style="width:28%">Teacher</th><th style="width:26%">Subject</th><th>Dates not logged</th></tr>
                @foreach($s['missing'] as $teacher => $items)
                    @foreach($items as $k => $item)
                        <tr>
                            @if($k === 0)<td rowspan="{{ count($items) }}"><strong>{{ $teacher }}</strong></td>@endif
                            <td>{{ $item['subject'] }}</td>
                            <td>{{ collect($item['dates'])->map($short)->implode(', ') }} <span class="muted">({{ count($item['dates']) }})</span></td>
                        </tr>
                    @endforeach
                @endforeach
            </table>
        @else
            <div class="ok">Every scheduled class meeting in this period has been logged.</div>
        @endif

        @if(count($s['none_logged_days']))
            <div class="note bad">Days when no subject teacher logged anything: {{ collect($s['none_logged_days'])->map($short)->implode(', ') }}.</div>
        @endif

        @if(count($s['waivers']))
            <h3>Waived (excused) meetings</h3>
            <table>
                <tr><th style="width:15%">Date</th><th style="width:28%">Teacher</th><th>Reason</th><th style="width:20%">Recorded by</th></tr>
                @foreach($s['waivers'] as $w)
                    <tr><td>{{ $fmt($w['date']) }}</td><td>{{ $w['teacher'] }}</td><td>{{ $w['reason'] }}</td><td>{{ $w['by'] }}</td></tr>
                @endforeach
            </table>
        @endif

        @if(count($s['reminders']))
            <h3>Reminders sent</h3>
            <table>
                <tr><th style="width:26%">When</th><th>Teacher</th><th style="width:16%">Type</th><th style="width:24%">Sent by</th></tr>
                @foreach($s['reminders'] as $r)
                    <tr><td>{{ $r['when'] }}</td><td>{{ $r['teacher'] }}</td><td>{{ $r['kind'] }}</td><td>{{ $r['by'] }}</td></tr>
                @endforeach
            </table>
        @endif

        <table class="sig"><tr>
            <td><div class="line">Prepared by: {{ $report['generated_by'] }}@if($s['adviser'] && $s['adviser'] !== $report['generated_by']) <span class="muted">(Adviser: {{ $s['adviser'] }})</span>@endif</div></td>
            <td><div class="line">Noted by: Homeroom Unit Coordinator</div></td>
        </tr></table>
    </div>
@endforeach
</body>
</html>
