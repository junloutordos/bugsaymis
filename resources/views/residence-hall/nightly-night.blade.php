<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    * { font-family: 'dejavusans', sans-serif; }
    body { font-size: 9px; color: #111; }
    .center { text-align: center; }
    .muted { color: #555; }
    .org { font-size: 11px; font-weight: bold; }
    h1.title { font-size: 13px; letter-spacing: 1px; margin: 6px 0 2px; }
    h2 { font-size: 10px; margin: 14px 0 3px; background: #f0f0f0; padding: 3px 5px; border: 1px solid #999; }
    table { width: 100%; border-collapse: collapse; }
    td, th { border: 1px solid #333; padding: 3px 4px; vertical-align: top; }
    th { background: #f7f7f7; font-size: 8px; text-transform: uppercase; text-align: left; }
    .late { color: #b45309; font-weight: bold; }
    .none { color: #b91c1c; font-weight: bold; }
    .sign { margin-top: 26px; width: 100%; }
    .sign td { border: 0; width: 50%; text-align: center; padding: 0 30px; }
    .line { border-top: 1px solid #333; margin-top: 26px; padding-top: 3px; font-weight: bold; }
</style>
</head>
<body>
<div class="center">
    <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL – CARAGA REGION CAMPUS</div>
    <div class="muted">Residence Hall Unit — {{ $hall === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall' }}</div>
    <h1 class="title">DORM NIGHTLY MONITORING RECORD</h1>
    <div class="muted">Night of {{ $date->format('l, F j, Y') }}</div>
</div>

@foreach($forms as $type => $f)
    @php $r = $records->get($type); @endphp
    <h2>{{ $f['label'] }} — {{ \Carbon\Carbon::parse($f['time'])->format('g:i A') }}</h2>
    @if(! $r)
        <div class="none">NOT SUBMITTED</div>
    @else
        <table>
            <tr>
                <th style="width:22%">Submitted</th>
                <td style="width:28%">{{ $r->submitted_at->format('M j, Y g:i A') }} @if($r->is_late)<span class="late">(late)</span>@endif</td>
                <th style="width:22%">Checked / Monitored by</th>
                <td>{{ $r->checked_by_name }}</td>
            </tr>
            <tr>
                <th>Photo proof</th><td>{{ count($r->photo_keys ?? []) }} attached</td>
                <th>Remarks</th><td>{{ $r->remarks ?: '—' }}</td>
            </tr>
            @if($type === 'headcount')
            <tr>
                <th>Present</th><td>{{ $r->present_count }}</td>
                <th>Absent</th><td>{{ $r->absent_count }}</td>
            </tr>
            @endif
        </table>
        @if($type === 'headcount' && $r->absent_count > 0)
            <table style="margin-top:4px">
                <tr><th style="width:5%">#</th><th style="width:35%">Absent dormer</th><th style="width:12%">Grade</th><th>Remarks (reason)</th></tr>
                @foreach($r->lines->where('is_present', false)->sortBy('student_name')->values() as $i => $l)
                    <tr><td>{{ $i + 1 }}</td><td>{{ $l->student_name }}</td><td>{{ $l->grade_section }}</td><td>{{ $l->remarks }}</td></tr>
                @endforeach
            </table>
        @endif
    @endif
@endforeach

<h2>SSD Chief review</h2>
@if($review->isConfirmed())
    <table>
        <tr><th style="width:22%">Checked by</th><td style="width:28%">{{ $review->confirmer?->name }}</td>
            <th style="width:22%">Confirmed</th><td>{{ $review->confirmed_at?->format('M j, Y g:i A') }}</td></tr>
        <tr><th>Remarks</th><td colspan="3">{{ $review->review_remarks ?: '—' }}</td></tr>
    </table>
@else
    <div class="none">NOT YET CONFIRMED</div>
@endif

<table class="sign"><tr>
    <td><div class="line">Dormitory Manager</div></td>
    <td><div class="line">SSD Chief</div></td>
</tr></table>
</body>
</html>
