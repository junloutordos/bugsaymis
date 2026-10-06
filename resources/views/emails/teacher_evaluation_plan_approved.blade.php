@extends('emails.layouts.base')

@section('header-title')Improvement Plan Approved@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">The improvement plan for <strong>{{ $plan->teacher->name }}</strong> ({{ $plan->period->name }}) has been agreed by the teacher, confirmed by the Academic Unit Head and approved by the CID Chief. Progress will be monitored against the actions below.</p>

<table class="details" role="presentation">
    @foreach($plan->actions as $action)
    <tr>
        <td class="lbl">{{ $action->focus }}</td>
        <td class="val">{{ $action->action }}@if($action->due_date) <br><span style="color:#64748b;">Due {{ $action->due_date->format('F j, Y') }}</span>@endif</td>
    </tr>
    @endforeach
</table>
@endsection
