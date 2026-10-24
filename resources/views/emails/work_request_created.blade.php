@extends('emails.layouts.base')

@section('header-title','Work Request — Approval Needed')
@section('header-subtitle','GSU Work Requests')
@section('preheader', 'A work request is waiting for your approval.')

@section('content')
<p class="greeting">Hello <strong>{{ $request->gsu_head?->name ?? 'GSU Head' }}</strong>,</p>
<p class="lead">A new work request has been submitted and requires your approval. Please act within <strong>24 hours</strong>.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Request ID</td><td class="val"><strong>#{{ $request->id }}</strong></td></tr>
    <tr><td class="lbl">Issue</td><td class="val">{{ $request->issue ?? '—' }}</td></tr>
    <tr><td class="lbl">Description</td><td class="val">{{ $request->description ?? '—' }}</td></tr>
    <tr><td class="lbl">Priority</td><td class="val"><span class="badge priority-{{ strtolower($request->priority ?? 'normal') }}">{{ ucfirst($request->priority ?? 'Normal') }}</span></td></tr>
    <tr><td class="lbl">Location</td><td class="val">{{ $request->division?->name ?? ($request->location_division_id ?? '—') }}{{ $request->office?->name ? ' / ' . $request->office->name : '' }}</td></tr>
    <tr><td class="lbl">Expected Completion</td><td class="val">{{ $request->expected_completion_date ? \Carbon\Carbon::parse($request->expected_completion_date)->toDateString() : '—' }}</td></tr>
    <tr><td class="lbl">Date Filed</td><td class="val">{{ $request->created_at?->format('F j, Y g:i A') ?? '—' }}</td></tr>
</table>

@if(!empty($approveWithAssign))
<p class="section-label">Quick assign &amp; approve</p>
<div style="margin:0 0 8px;">
    @foreach($skilledUsers as $u)
        @php $link = $approveWithAssign[$u->id] ?? null; @endphp
        @if($link)
        <x-email.button href="{{ $link }}" variant="secondary">Assign to {{ $u->name }}</x-email.button>
        @endif
    @endforeach
</div>
@endif
@endsection

@section('actions')
@if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endsection

@section('footer-note')If you do not have permission to approve this request, you may ignore this email.@endsection
