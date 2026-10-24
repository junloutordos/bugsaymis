@extends('emails.layouts.base')

@section('header-title','Facility Request — OCD Action Required')
@section('header-subtitle','Facility Management')
@section('preheader', 'A facility request is waiting for your approval.')

@section('content')
<p class="greeting">Hello,</p>
<p class="lead">A facility request approved by the Division Chief requires OCD action.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Request ID</td><td class="val"><strong>#{{ $request->id }}</strong></td></tr>
    <tr><td class="lbl">Requestor</td><td class="val">{{ $request->requestor ?? '—' }}</td></tr>
    <tr><td class="lbl">Activity / Purpose</td><td class="val">{{ $request->activity }}{{ $request->purpose ? ' — ' . $request->purpose : '' }}</td></tr>
    <tr><td class="lbl">Venue</td><td class="val">{{ $venueDisplay ?? (is_array($request->venue) ? implode(', ', $request->venue) : ($request->venue ?? '—')) }}</td></tr>
    <tr><td class="lbl">Date(s)</td><td class="val">
        @if(!empty($request->date_start))
            {{ \Carbon\Carbon::parse($request->date_start)->toDateString() }}
            @if(!empty($request->date_end)) — {{ \Carbon\Carbon::parse($request->date_end)->toDateString() }} @endif
        @else — @endif
    </td></tr>
</table>
@endsection

@section('actions')
@if(!empty($approveUrl))<x-email.button href="{{ $approveUrl }}">Approve</x-email.button>@endif
@if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endsection

@section('fallback-links')
@if(!empty($approveUrl))<p>Approve: <a href="{{ $approveUrl }}">{{ $approveUrl }}</a></p>@endif
@if(!empty($declineUrl))<p>Decline: <a href="{{ $declineUrl }}">{{ $declineUrl }}</a></p>@endif
@endsection

@section('footer-note')If you do not have permission to act on this request, you may ignore this email.@endsection
