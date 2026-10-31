<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    * { font-family: 'dejavusans', sans-serif; }
    body { font-size: 7.5px; color: #111; }
    .center { text-align: center; }
    .muted { color: #555; }
    .org { font-size: 11px; font-weight: bold; }
    h1.title { font-size: 13px; letter-spacing: 1px; margin: 6px 0 2px; }
    table.reg { width: 100%; border-collapse: collapse; margin-top: 8px; }
    table.reg th { background: #f0f0f0; border: 1px solid #333; padding: 3px; font-size: 7px; text-transform: uppercase; }
    table.reg td { border: 1px solid #333; padding: 2px 3px; vertical-align: top; }
    .late { color: #b45309; }
    .none { color: #b91c1c; }
    h2 { font-size: 10px; margin: 14px 0 0; }
    .sign { margin-top: 22px; width: 100%; }
    .sign td { width: 50%; text-align: center; vertical-align: top; padding: 0 30px; }
    .line { border-top: 1px solid #333; margin-top: 24px; padding-top: 3px; font-weight: bold; }
</style>
</head>
<body>
<div class="center">
    <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL – CARAGA REGION CAMPUS</div>
    <div class="muted">Residence Hall Unit — {{ $hall === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall' }}</div>
    <h1 class="title">DORM NIGHTLY MONITORING REGISTER</h1>
    <div class="muted">{{ $month->format('F Y') }}</div>
</div>

<table class="reg">
    <thead>
    <tr>
        <th rowspan="2" style="width:3%">Day</th>
        <th colspan="4">6:00 PM Headcount</th>
        <th colspan="3">7:00 PM Study Time</th>
        <th colspan="3">10:00 PM Lights Off</th>
        <th colspan="2">SSD Chief</th>
    </tr>
    <tr>
        <th style="width:5%">Time</th><th style="width:4%">Pres.</th><th style="width:4%">Abs.</th><th style="width:9%">Checked by</th>
        <th style="width:5%">Time</th><th style="width:9%">Checked by</th><th style="width:15%">Remarks</th>
        <th style="width:5%">Time</th><th style="width:9%">Checked by</th><th style="width:15%">Remarks</th>
        <th style="width:9%">Checked by</th><th>Remarks</th>
    </tr>
    </thead>
    <tbody>
    @for($d = 1; $d <= $days; $d++)
        @php
            $date = $month->copy()->day($d);
            $rv = $reviews->get($date->toDateString());
            $rec = fn ($t) => $rv?->records->firstWhere('form_type', $t);
        @endphp
        <tr>
            <td>{{ $d }}</td>
            @php $h = $rec('headcount'); @endphp
            <td class="{{ $h?->is_late ? 'late' : '' }}">{!! $h ? $h->submitted_at->format('g:i A') : '<span class="none">—</span>' !!}</td>
            <td>{{ $h?->present_count }}</td><td>{{ $h?->absent_count }}</td><td>{{ $h?->checked_by_name }}</td>
            @foreach(['study_time', 'lights_off'] as $t)
                @php $r = $rec($t); @endphp
                <td class="{{ $r?->is_late ? 'late' : '' }}">{!! $r ? $r->submitted_at->format('g:i A') : '<span class="none">—</span>' !!}</td>
                <td>{{ $r?->checked_by_name }}</td><td>{{ $r?->remarks }}</td>
            @endforeach
            <td>{{ $rv?->confirmer?->name }}</td><td>{{ $rv?->review_remarks }}</td>
        </tr>
    @endfor
    </tbody>
</table>

@php
    $absences = collect();
    foreach ($reviews->sortKeys() as $date => $rv) {
        $h = $rv->records->firstWhere('form_type', 'headcount');
        foreach ($h?->lines->where('is_present', false)->sortBy('student_name') ?? [] as $l) {
            $absences->push(['date' => $date, 'name' => $l->student_name, 'grade' => $l->grade_section, 'why' => $l->remarks]);
        }
    }
@endphp
<h2>Absences recorded at the headcount</h2>
@if($absences->isEmpty())
    <div class="muted">None this month.</div>
@else
    <table class="reg">
        <tr><th style="width:8%">Night</th><th style="width:30%">Dormer</th><th style="width:10%">Grade</th><th>Reason</th></tr>
        @foreach($absences as $a)
            <tr><td>{{ \Carbon\Carbon::parse($a['date'])->format('M j') }}</td><td>{{ $a['name'] }}</td><td>{{ $a['grade'] }}</td><td>{{ $a['why'] }}</td></tr>
        @endforeach
    </table>
@endif

<table class="sign"><tr>
    <td><div class="line">Prepared by: Dormitory Manager</div></td>
    <td><div class="line">Noted by: SSD Chief</div></td>
</tr></table>
</body>
</html>
