{{-- Gate pass facts for the standalone email-link pages. $details is GatePassPresenter::present() output. --}}
<dl class="details">
    <div><dt>Control No.</dt><dd class="mono">{{ $details['controlno'] ?? '—' }}</dd></div>
    <div><dt>Employee</dt><dd>{{ $details['requester_name'] ?? '—' }}@if(!empty($details['requester_position']))<br><span style="color:#64748B;font-size:12px;">{{ $details['requester_position'] }}</span>@endif</dd></div>
    <div><dt>Division</dt><dd>{{ $details['division_name'] ?? '—' }}</dd></div>
    <div><dt>Gate Pass Type</dt><dd>{{ $details['type'] ?? '—' }}</dd></div>
    <div><dt>Gate Pass Date</dt><dd><strong>{{ $details['date_label'] ?? '—' }}</strong>@if(!empty($details['when']) && $details['when']['key'] !== 'upcoming') <span class="badge">{{ $details['when']['label'] }}</span>@endif</dd></div>
    <div><dt>Time Out / In</dt><dd>{{ $details['time_range'] ?? '—' }}</dd></div>
    <div><dt>Destination</dt><dd>{{ $details['destination'] ?? '—' }}</dd></div>
    <div><dt>Purpose</dt><dd>{{ $details['purpose'] ?? '—' }}</dd></div>
    <div><dt>Date Filed</dt><dd>{{ $details['filed_label'] ?? '—' }}</dd></div>
    @if(!empty($details['dc_approved_label']))<div><dt>Division Chief Approved</dt><dd>{{ $details['dc_approved_label'] }}</dd></div>@endif
</dl>
