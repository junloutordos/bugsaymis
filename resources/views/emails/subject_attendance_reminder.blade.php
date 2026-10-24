@extends('emails.layouts.base')

@section('header-title', $headerTitle)
@section('header-subtitle', 'Homeroom Advisory')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>
<p class="lead">{{ $lead }}</p>

@if(!empty($details))
<table class="details" role="presentation">
    @foreach($details as [$label, $value])
    <tr><td class="lbl">{{ $label }}</td><td class="val">{{ $value }}</td></tr>
    @endforeach
</table>
@endif

@if($actionUrl)
<p><x-email.button href="{{ $actionUrl }}">{{ $actionLabel ?? 'Open Class Record' }}</x-email.button></p>
@endif
@endsection
