@extends('emails.layouts.base')

@section('header-title', 'Your letter has been released')
@section('header-subtitle', 'RMU Correspondence')
@section('preheader', 'Reference ' . $correspondence->reference_no)

@section('content')
<p class="greeting">Hello <strong>{{ $correspondence->requester?->name }}</strong>,</p>

<p class="lead">The Records Management Unit has released your letter to the parent/guardian.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Reference no.</td><td class="val">{{ $correspondence->reference_no }}</td></tr>
    <tr><td class="lbl">Subject</td><td class="val">{{ $correspondence->subject }}</td></tr>
    <tr><td class="lbl">Released</td><td class="val">{{ $correspondence->released_at?->timezone('Asia/Manila')->format('F j, Y g:i A') }}</td></tr>
    <tr><td class="lbl">Notified</td><td class="val">{{ $recipientCount }} {{ \Illuminate\Support\Str::plural('parent/guardian', $recipientCount) }}</td></tr>
</table>
@endsection

@section('actions')
<x-email.button href="{{ $url }}">Track delivery</x-email.button>
@endsection
