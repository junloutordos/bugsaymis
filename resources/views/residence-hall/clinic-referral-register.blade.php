<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    * { font-family: 'dejavusans', sans-serif; }
    body { font-size: 8.5px; color: #111; }
    .center { text-align: center; }
    .muted { color: #555; }
    .org { font-size: 11px; font-weight: bold; }
    h1.title { font-size: 13px; letter-spacing: 1px; margin: 6px 0 2px; }
    table.reg { width: 100%; border-collapse: collapse; margin-top: 10px; }
    table.reg th { background: #f0f0f0; border: 1px solid #333; padding: 4px; font-size: 8px; text-transform: uppercase; }
    table.reg td { border: 1px solid #333; padding: 4px; vertical-align: top; }
    .sign { margin-top: 28px; width: 100%; }
    .sign td { width: 50%; text-align: center; vertical-align: top; padding: 0 30px; }
    .line { border-top: 1px solid #333; margin-top: 28px; padding-top: 3px; font-weight: bold; }
</style>
</head>
<body>
    <div class="center">
        <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL – CARAGA REGION CAMPUS</div>
        <div class="muted">Residence Hall Unit{{ $hall ? ' — ' . ($hall === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall') : '' }}</div>
        <h1 class="title">DORMERS CLINIC REFERRAL REGISTER</h1>
        <div class="muted">{{ $month->format('F Y') }}</div>
    </div>

    <table class="reg">
        <thead>
        <tr>
            <th style="width:6%">Date</th><th style="width:5%">Time</th><th style="width:13%">Name of Dormer</th>
            <th style="width:8%">Grade &amp; Section</th><th style="width:18%">Complaints / Symptoms</th>
            <th style="width:16%">Medication Given / Intervention Done</th><th style="width:9%">Referred by</th>
            <th style="width:9%">Referred to Clinic Nurse</th><th style="width:10%">Remarks</th><th style="width:6%">Status</th>
        </tr>
        </thead>
        <tbody>
        @forelse($rows as $r)
            <tr>
                <td>{{ $r->referred_at->format('M j, Y') }}</td>
                <td>{{ $r->referred_at->format('g:i A') }}</td>
                <td>{{ $r->student_name }}</td>
                <td>{{ $r->grade_section }}</td>
                <td>{!! nl2br(e($r->complaints)) !!}</td>
                <td>{!! nl2br(e($r->intervention)) !!}</td>
                <td>{{ $r->referred_by_name }}</td>
                <td>{{ $r->referredToUser?->name }}</td>
                <td>{!! nl2br(e(trim(($r->remarks ?? '') . ($r->acknowledgment_remarks ? "\nNurse: " . $r->acknowledgment_remarks : '') . ($r->concurrence_remarks ? "\nSSD Chief: " . $r->concurrence_remarks : '')))) !!}</td>
                <td>{{ ucfirst($r->status) }}</td>
            </tr>
        @empty
            <tr><td colspan="10" class="center muted" style="padding:14px;">No referrals recorded for this month.</td></tr>
        @endforelse
        </tbody>
    </table>

    <table class="sign">
        <tr>
            <td>Prepared by:<div class="line">&nbsp;</div>BRH Dormitory Manager</td>
            <td>Concurred by:<div class="line">&nbsp;</div>SSD Chief</td>
        </tr>
    </table>
</body>
</html>
