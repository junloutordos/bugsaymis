@extends('emails.layouts.base')

@section('email-title', $title)
@section('header-title', $title)
@section('header-subtitle', 'Registrar Request Center')

@section('content')
<p>Hello {{ $record->requester_name }},</p>
<p>Request <strong>{{ $record->number }}</strong> for the record of {{ $record->scholar_name }}: {{ $record->items->pluck('name')->join(', ') }}.</p>
@if ($event === 'returned' || $event === 'disapproved')
<p><strong>Reason:</strong> {{ $record->status_reason }}</p>
@endif
@if ($event === 'ready')
<p>Please claim it in person and bring a valid ID. {{ $claimLocation }}</p>
@endif
@if ($surveyUrl)
<p>Please tell us how our service was. It takes about a minute.</p>
<p><a href="{{ $surveyUrl }}" style="display:inline-block;background:#0068D6;color:#ffffff;padding:10px 20px;border-radius:8px;text-decoration:none;font-weight:bold">Rate our service</a></p>
@endif
<p><a href="{{ $link }}">Open your request</a></p>
@endsection
