@extends('emails.layouts.base')
@section('header-title', 'Document Dispatched')
@section('header-subtitle','Document Tracking System')
@section('preheader', $slip && ! empty($slip->actions) ? 'FOR '.mb_strtoupper(implode(', ', $slip->actions)) : 'A document has been dispatched to you.')
@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>
<p class="lead">
    @if($officeName)
        A document has been dispatched to your office (<strong>{{ $officeName }}</strong>) by <strong>{{ $senderName }}</strong> of the Records Unit.
    @else
        A document has been dispatched to you by <strong>{{ $senderName }}</strong> of the Records Unit.
    @endif
</p>
<table class="details" role="presentation">
    <tr><td class="lbl">Tracking No.</td><td class="val"><strong>{{ $document->tracking_no }}</strong></td></tr>
    <tr><td class="lbl">Subject</td><td class="val">{{ $document->subject }}</td></tr>
    @if($document->source_office)
    <tr><td class="lbl">From</td><td class="val">{{ $document->source_office }}{{ $document->sender_name ? ' — '.$document->sender_name : '' }}</td></tr>
    @endif
    @if($document->document_number)
    <tr><td class="lbl">Reference No.</td><td class="val">{{ $document->document_number }}</td></tr>
    @endif
    @if($slip && ! empty($slip->actions))
    <tr><td class="lbl">Action</td><td class="val"><strong>{{ implode(', ', $slip->actions) }}</strong></td></tr>
    @endif
    @if($slip && filled($slip->instructions))
    <tr><td class="lbl">Instructions</td><td class="val">{!! nl2br(e($slip->instructions)) !!}</td></tr>
    @endif
    @if($slip && $slip->due_date)
    <tr><td class="lbl">Due Date</td><td class="val"><strong>{{ $slip->due_date->format('F j, Y') }}</strong></td></tr>
    @endif
</table>
@if($officeName)
    @if($attached)
    <p style="font-size:13px;color:#64748b;margin-top:12px;">The document and its annotated routing slip are attached as one PDF.</p>
    @elseif($document->is_confidential)
    <div class="callout callout-amber">
        <div class="callout-title">Confidential document</div>
        This document is confidential and is not attached. Please contact the Records Unit to receive it.
    </div>
    @else
    <div class="callout callout-amber">
        <div class="callout-title">Document not attached</div>
        The document could not be attached to this email. Please contact the Records Unit and quote tracking no. <strong>{{ $document->tracking_no }}</strong>.
    </div>
    @endif
@else
<p style="font-size:13px;color:#64748b;margin-top:12px;">Log in to Atlas to view the document, record your action, and mark it complete.</p>
@if($driveFiles->isNotEmpty())
<p style="font-size:13px;color:#64748b;margin-top:12px;">You can also open the file in Google Drive with your official @crc.pshs.edu.ph account:</p>
@foreach($driveFiles as $f)
<p style="font-size:13px;margin:4px 0;"><a href="{{ $f->gdrive_link }}">{{ $f->file_name }}</a></p>
@endforeach
@endif
@endif
@endsection
@section('actions')
@if($viewUrl)
<x-email.button href="{{ $viewUrl }}">View Document in System</x-email.button>
@endif
@endsection
