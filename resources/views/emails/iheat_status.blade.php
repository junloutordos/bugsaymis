@extends('emails.layouts.base')

@section('header-title', 'iHEAT · '.$reference)
@section('header-subtitle', 'Hazard Exposure Assessment')
@section('preheader', $headline)

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>

<p class="lead">
@switch($stage)
    @case('submitted') We received your {{ $cycle }} iHEAT assessment. It is now waiting for the Hazard Allowance Committee. @break
    @case('edited') Your changes were saved. The committee will review your updated answers; nothing else is needed from you. @break
    @case('review_started') The Hazard Allowance Committee has started reviewing your {{ $cycle }} iHEAT assessment. @break
    @case('adjusted') While reviewing your assessment, the committee adjusted a score. The result below is <strong>provisional</strong> until every reviewer has signed off. @break
    @case('returned') The committee sent your {{ $cycle }} assessment back so you can correct it and submit again. @break
    @case('declined') The committee declined your {{ $cycle }} assessment. @break
    @case('approved') The committee approved your {{ $cycle }} assessment. Your result is final. @break
@endswitch
</p>

@if(in_array($stage, ['submitted', 'edited', 'adjusted', 'approved'], true))
<table class="details" role="presentation">
    <tr><td class="lbl">{{ $stage === 'approved' ? 'Final index' : ($stage === 'adjusted' ? 'Provisional index' : 'Your declared index') }}</td>
        <td class="val"><strong style="font-size:22px;">{{ in_array($stage, ['submitted', 'edited'], true) ? $declaredIndex : $finalIndex }}</strong> &nbsp; {{ in_array($stage, ['submitted', 'edited'], true) ? $declaredCat : $finalCat }}</td></tr>
    @if($differs && ! in_array($stage, ['submitted', 'edited'], true))
    <tr><td class="lbl">You declared</td><td class="val">{{ $declaredIndex }} ({{ $declaredCat }})</td></tr>
    @endif
    <tr><td class="lbl">Scale</td><td class="val">Above 3.00 is High Risk; 3.00 or below is Low Risk</td></tr>
</table>
@endif

@if($stage === 'submitted')
<p>This is your own answer. It is not final until the committee approves it.</p>
@endif

@if(in_array($stage, ['adjusted', 'approved'], true) && count($changed))
<p><strong>What the committee changed</strong></p>
<table class="details" role="presentation">
    @foreach($changed as $c)
    <tr><td class="lbl">{{ $c['title'] }}</td><td class="val">{{ $c['from'] }} → <strong>{{ $c['to'] }}</strong>@if($c['reason'])<br><span style="color:#64748b;">{{ $c['reason'] }}</span>@endif</td></tr>
    @endforeach
</table>
@endif

@if($remarks && in_array($stage, ['returned', 'declined'], true))
<p><strong>Committee remarks</strong><br>{{ $remarks }}</p>
@endif
@if(count($comments))
<table class="details" role="presentation">
    @foreach($comments as $c)
    <tr><td class="lbl">{{ $c['title'] }}</td><td class="val">{{ $c['text'] }}</td></tr>
    @endforeach
</table>
@endif

@if($stage === 'approved')
<p style="color:#64748b;font-size:13px;">Hazard pay itself still follows DOST’s final certification. This result does not change your hazard risk level.</p>
@endif
@endsection

@section('actions')
<x-email.button href="{{ $viewUrl }}">View my assessment</x-email.button>
@endsection
