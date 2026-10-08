@extends('emails.layouts.base')

@section('header-title'){{ $headline }}@endsection
@section('header-subtitle','Atlas — Class Record')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>
<p class="lead">{!! $intro !!}</p>

<table class="details" role="presentation">
    @foreach($extraRows ?? [] as $label => $val)
    <tr><td class="lbl">{{ $label }}</td><td class="val">{{ $val }}</td></tr>
    @endforeach
</table>
@endsection

@section('actions')
<a class="btn btn-primary" href="{{ $viewUrl }}" style="background:{{ $headerColor ?? '#6366f1' }}">{{ $btnLabel ?? 'View Class Record' }} →</a>
@endsection
