@extends('emails.layouts.base')

@section('header-title', $headline)
@section('header-subtitle', 'Calendar of Activities')
@section('preheader', $intro)

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>
<p class="lead">{{ $intro }}</p>

@if(!empty($rows))
<table class="details" role="presentation">
    @foreach($rows as $label => $value)
        <tr><td class="lbl">{{ $label }}</td><td class="val">{{ $value }}</td></tr>
    @endforeach
</table>
@endif

@if(!empty($callout))
<div class="callout callout-amber">
    <div class="callout-title">{{ $calloutTitle ?? 'Please note' }}</div>
    {{ $callout }}
</div>
@endif
@endsection

@section('actions')
<x-email.button href="{{ $url }}">{{ $btnLabel }}</x-email.button>
@endsection
