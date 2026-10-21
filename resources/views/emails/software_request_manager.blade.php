@extends('emails.layouts.base')

@section('header-title','Software Request')
@section('header-subtitle','Atlas MIS — Software Requests')

@section('content')
<p class="greeting">Dear <strong>{{ $manager->name }}</strong>,</p>
<p class="lead">A software request needs your attention.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Request No.</td><td class="val"><strong style="font-family:monospace;">{{ $softwareRequest->request_no }}</strong></td></tr>
    <tr><td class="lbl">Title</td><td class="val"><strong>{{ $softwareRequest->title }}</strong></td></tr>
    <tr><td class="lbl">Requested by</td><td class="val">{{ $softwareRequest->reporter?->name }}</td></tr>
    <tr><td class="lbl">Update</td><td class="val"><span class="badge badge-blue">{{ $label }}</span></td></tr>
</table>

@if($note)
<div class="callout callout-blue">
    {!! nl2br(e($note)) !!}
</div>
@endif

<p style="font-size:13px;color:#475569;">Review it at {{ route('software-requests.manage.review', $softwareRequest) }}.</p>
@endsection
