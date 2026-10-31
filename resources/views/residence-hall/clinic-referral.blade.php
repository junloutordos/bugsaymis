<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    * { font-family: 'dejavusans', sans-serif; }
    body { font-size: 10px; color: #111; }
    .center { text-align: center; }
    .muted { color: #555; }
    .org { font-size: 11px; font-weight: bold; }
    h1.title { font-size: 14px; letter-spacing: 1px; margin: 8px 0 2px; }
    table.form { width: 100%; border-collapse: collapse; margin-top: 10px; }
    table.form td { border: 1px solid #333; padding: 6px 8px; vertical-align: top; }
    .label { font-size: 8px; text-transform: uppercase; letter-spacing: .4px; color: #555; display: block; margin-bottom: 2px; }
    .value { font-size: 10.5px; min-height: 12px; }
    .section-head { background: #f0f0f0; font-weight: bold; font-size: 9px; text-transform: uppercase; letter-spacing: .5px; }
    .badge { display: inline-block; padding: 1px 6px; border: 1px solid #999; border-radius: 3px; font-size: 9px; }
    .sign { margin-top: 26px; width: 100%; }
    .sign td { width: 50%; text-align: center; vertical-align: top; padding: 0 14px; }
    .line { border-top: 1px solid #333; margin-top: 30px; padding-top: 3px; font-weight: bold; }
</style>
</head>
<body>
    <div class="center">
        <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
        <div class="muted">Caraga Region Campus (PSHS-CRC) &nbsp;|&nbsp; Residence Hall Unit</div>
        <h1 class="title">DORMERS CLINIC REFERRAL</h1>
        <div class="muted">Ref. {{ $r->reference_no }} &nbsp;|&nbsp; <span class="badge">{{ strtoupper($r->status) }}</span></div>
    </div>

    <table class="form">
        <tr>
            <td style="width:50%"><span class="label">Name of Dormer</span><div class="value">{{ $r->student_name }}</div></td>
            <td><span class="label">Grade &amp; Section</span><div class="value">{{ $r->grade_section ?: '—' }}</div></td>
            <td><span class="label">Residence Hall</span><div class="value">{{ $r->residence_hall === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall' }}</div></td>
        </tr>
        <tr>
            <td><span class="label">Date</span><div class="value">{{ $r->referred_at->format('F j, Y') }}</div></td>
            <td colspan="2"><span class="label">Time</span><div class="value">{{ $r->referred_at->format('g:i A') }}</div></td>
        </tr>
        <tr><td colspan="3" class="section-head">Complaints / Symptoms</td></tr>
        <tr><td colspan="3"><div class="value">{!! nl2br(e($r->complaints)) !!}</div></td></tr>
        <tr><td colspan="3" class="section-head">Medication Given / Intervention Done</td></tr>
        <tr><td colspan="3"><div class="value">{!! nl2br(e($r->intervention)) !!}</div></td></tr>
        <tr>
            <td><span class="label">Referred by</span><div class="value">{{ $r->referred_by_name }}</div></td>
            <td colspan="2"><span class="label">Referred to Clinic Nurse</span><div class="value">{{ $r->referredToUser?->name }}</div></td>
        </tr>
        <tr><td colspan="3"><span class="label">Remarks</span><div class="value">{!! $r->remarks ? nl2br(e($r->remarks)) : '—' !!}</div></td></tr>
        <tr><td colspan="3" class="section-head">Clinic Nurse Acknowledgment</td></tr>
        <tr>
            <td colspan="3">
                @if($r->acknowledged_at)
                    <div class="value"><strong>{{ $r->acknowledger?->name }}</strong> acknowledged this referral on {{ $r->acknowledged_at->format('F j, Y g:i A') }}.
                        @if($r->acknowledged_pin_verified) <span class="muted">(signature PIN verified)</span> @endif</div>
                    @if($r->acknowledgment_remarks)<div class="muted" style="margin-top:3px;">Remarks: {{ $r->acknowledgment_remarks }}</div>@endif
                @else
                    <div class="muted">Not yet acknowledged.</div>
                @endif
            </td>
        </tr>
        <tr><td colspan="3" class="section-head">SSD Chief Concurrence</td></tr>
        <tr>
            <td colspan="3">
                @if($r->concurred_at)
                    <div class="value"><strong>{{ $r->concurrer?->name }}</strong> concurred on {{ $r->concurred_at->format('F j, Y g:i A') }}.
                        @if($r->concurred_pin_verified) <span class="muted">(signature PIN verified)</span> @endif</div>
                    @if($r->concurrence_remarks)<div class="muted" style="margin-top:3px;">Remarks: {{ $r->concurrence_remarks }}</div>@endif
                @else
                    <div class="muted">Not yet concurred.</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="sign">
        <tr>
            <td><div class="line">{{ $r->referred_by_name }}</div>Referred by</td>
            <td><div class="line">{{ $r->concurrer?->name ?? '' }}</div>Concurred by (SSD Chief)</td>
        </tr>
    </table>
</body>
</html>
