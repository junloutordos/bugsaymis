@extends('emails.layouts.base')

@section('header-title', 'Account suspended')
@section('header-subtitle', 'Account notice')
@section('preheader', 'Your account access has been suspended.')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>

<p class="lead">Your account access has been suspended. You will not be able to sign in until it is reinstated.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Reason</td><td class="val">{{ $reason }}</td></tr>
    <tr><td class="lbl">Until</td><td class="val">{{ $until ? $until->timezone('Asia/Manila')->format('F j, Y g:i A') : 'Until further notice' }}</td></tr>
</table>

<p class="lead">If you believe this is a mistake, please contact the system administrator.</p>
@endsection
