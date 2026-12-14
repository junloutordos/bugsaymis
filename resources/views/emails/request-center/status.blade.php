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
<p><a href="{{ $link }}">Open your request</a></p>
@if ($event === 'released')
<p>Please tell us how our service was. Open your request and choose "Rate our service".</p>
@endif
@endsection
