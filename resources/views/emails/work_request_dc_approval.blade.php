@extends('emails.layouts.base')

@section('header-title','Work Request — Division Chief Approval Needed')
@section('header-subtitle','GSU Work Requests')
@section('preheader', 'A work request is waiting for your approval.')

@section('content')
<p class="greeting">Hello <strong>{{ $chief?->name ?? 'Division Chief' }}</strong>,</p>
<p class="lead">A work request has been submitted by a member of your division and requires your approval before it proceeds to GSU for assignment.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Request ID</td><td class="val"><strong>#{{ $request->id }}</strong></td></tr>
    <tr><td class="lbl">Requested By</td><td class="val">{{ $request->requester?->name ?? '—' }}</td></tr>
    <tr><td class="lbl">Issue</td><td class="val">{{ $request->issue ?? '—' }}</td></tr>
    <tr><td class="lbl">Description</td><td class="val">{{ $request->description ?? '—' }}</td></tr>
    <tr><td class="lbl">Priority</td><td class="val"><span class="badge priority-{{ strtolower($request->priority ?? 'normal') }}">{{ ucfirst($request->priority ?? 'Normal') }}</span></td></tr>
    <tr><td class="lbl">Location</td><td class="val">{{ $request->division?->name ?? ($request->location_division_id ?? '—') }}{{ $request->office?->name ? ' / ' . $request->office->name : '' }}</td></tr>
    <tr><td class="lbl">Expected Completion</td><td class="val">{{ $request->expected_completion_date ? \Carbon\Carbon::parse($request->expected_completion_date)->toDateString() : '—' }}</td></tr>
    <tr><td class="lbl">Date Filed</td><td class="val">{{ $request->created_at?->format('F j, Y g:i A') ?? '—' }}</td></tr>
</table>
@endsection

@section('actions')
@if(!empty($approveUrl))<x-email.button href="{{ $approveUrl }}">Approve</x-email.button>@endif
@if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endsection

@section('fallback-links')
@if(!empty($approveUrl))<p>Approve: <a href="{{ $approveUrl }}">{{ $approveUrl }}</a></p>@endif
@endsection

@section('footer-note')If you do not have permission to approve this request, you may ignore this email.@endsection
