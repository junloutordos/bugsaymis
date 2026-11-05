@extends('emails.layouts.base')

@section('header-title','Personal Item for You')
@section('header-subtitle','Records Unit')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>
<p class="lead">Records has received a personal item addressed to you. Please pick it up at the Records office.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Item</td><td class="val">{{ $description }}</td></tr>
    <tr><td class="lbl">Received On</td><td class="val">{{ $receivedOn }}</td></tr>
    <tr><td class="lbl">Logged By</td><td class="val">{{ $loggedBy }}</td></tr>
</table>
@endsection

@section('actions')
<x-email.button href="{{ $viewUrl }}">View Record</x-email.button>
@endsection
