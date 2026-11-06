{{-- Gate pass facts for an approver. $g is the array from App\Services\HR\GatePassPresenter::present(). --}}
<table class="details" role="presentation">
    <tr><td class="lbl">Control No.</td><td class="val"><strong>{{ $g['controlno'] ?? '—' }}</strong></td></tr>
    <tr><td class="lbl">Employee</td><td class="val">{{ $g['requester_name'] ?? '—' }}@if(!empty($g['requester_position']))<br><span style="color:#64748B;font-size:12px;">{{ $g['requester_position'] }}</span>@endif</td></tr>
    <tr><td class="lbl">Division</td><td class="val">{{ $g['division_name'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Gate Pass Type</td><td class="val">{{ $g['type'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Gate Pass Date</td><td class="val"><strong>{{ $g['date_label'] ?? '—' }}</strong>@if(!empty($g['when']) && in_array($g['when']['key'], ['today', 'tomorrow'], true)) <span style="color:#B45309;font-weight:600;">({{ $g['when']['label'] }})</span>@endif</td></tr>
    <tr><td class="lbl">Time Out / In</td><td class="val">{{ $g['time_range'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Destination</td><td class="val">{{ $g['destination'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Purpose</td><td class="val">{{ $g['purpose'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Date Filed</td><td class="val">{{ $g['filed_label'] ?? '—' }}</td></tr>
    @if(!empty($g['dc_approved_label']))<tr><td class="lbl">Division Chief Approved</td><td class="val">{{ $g['dc_approved_label'] }}</td></tr>@endif
</table>
