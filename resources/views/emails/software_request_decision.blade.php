@extends('emails.layouts.base')

@section('header-title','Software Request Update')
@section('header-subtitle','Atlas MIS — Software Requests')

@section('content')
<p class="greeting">Dear <strong>{{ $softwareRequest->reporter?->name }}</strong>,</p>
<p class="lead">There is an update on your software request.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Request No.</td><td class="val"><strong style="font-family:monospace;">{{ $softwareRequest->request_no }}</strong></td></tr>
    <tr><td class="lbl">Title</td><td class="val"><strong>{{ $softwareRequest->title }}</strong></td></tr>
    <tr><td class="lbl">Decision</td><td class="val"><span class="badge badge-blue">{{ $label }}</span></td></tr>
</table>

@if($note)
<div class="callout callout-blue">
    <div class="callout-title">Note from the MIS administrator</div>
    {!! nl2br(e($note)) !!}
</div>
@endif

<p style="font-size:13px;color:#475569;">You can view the full request and reply at {{ route('software-requests.show', $softwareRequest) }}.</p>
@endsection
