@extends('emails.layouts.base')

@section('header-title', $title)
@section('header-subtitle', 'Good Housekeeping Checklist')
@section('preheader', $lead)

@section('content')
<p class="greeting">Hello <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">{{ $lead }}</p>

@if(! empty($rows))
<table class="details" role="presentation">
    @foreach($rows as $r)
        <tr><td class="lbl">{{ $r['label'] }}</td><td class="val">{{ $r['value'] }}</td></tr>
    @endforeach
</table>
@endif
@endsection

@section('actions')
<x-email.button href="{{ $url }}">{{ $button }}</x-email.button>
@endsection

@section('fallback-links')
<p>{{ $button }}: <a href="{{ $url }}">{{ $url }}</a></p>
@endsection

@section('footer-note')You need to sign in to Atlas to open this.@endsection
