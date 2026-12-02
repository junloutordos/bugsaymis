@extends('emails.layouts.base')

@section('header-title', $label . ' ' . ucfirst($outcome))
@section('header-subtitle', 'Approvals')
@section('preheader', $reference . ' was ' . $outcome . '.')

@section('content')
<p class="greeting">Hello <strong>{{ $requester->name }}</strong>,</p>
<p class="lead">Your {{ strtolower($label) }} <strong>{{ $reference }}</strong> was <strong>{{ $outcome }}</strong>.</p>

@if($details)
<table class="details" role="presentation">
    @foreach($details as $detailLabel => $detailValue)
        <tr><td class="lbl">{{ $detailLabel }}</td><td class="val">{{ $detailValue }}</td></tr>
    @endforeach
</table>
@endif

@if(!empty($remarks))
<div class="callout callout-amber">
    <div class="callout-title">Remarks</div>
    {{ $remarks }}
</div>
@endif
@endsection

@if($url)
@section('actions')
<x-email.button href="{{ $url }}">Open in Atlas</x-email.button>
@endsection

@section('fallback-links')
<p>Open in Atlas: <a href="{{ $url }}">{{ $url }}</a></p>
@endsection
@endif

@section('footer-note')You are receiving this because you filed this request. You will need to sign in to Atlas to open it.@endsection
