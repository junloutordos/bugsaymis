@extends('emails.layouts.base')

@php
    $headline = match ($phase) {
        'requested' => 'Possible new date — waiting for approval',
        'confirmed' => 'New date confirmed',
        default => 'No change to the schedule',
    };
@endphp

@section('email-title', $headline)
@section('header-subtitle', 'Weekly Assessment Schedule · ' . $sectionLabel)
@section('header-title', $headline)
@section('preheader')
    {{ $subjectName }} — {{ $title }}: @if($phase === 'declined') stays on {{ $fromLabel }} @else {{ $fromLabel }} → {{ $toLabel }} @endif
@endsection

@section('content')
@php
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif";
    $accent = match ($phase) { 'requested' => '#FDA707', 'confirmed' => '#0068D6', default => '#94A3B8' };
@endphp
<p class="greeting">Hello, {{ $firstName }}!</p>

<p class="lead">
    @if($phase === 'requested')
        @if($teacherName)<strong>{{ $teacherName }}</strong>@else Your subject teacher @endif has asked to move the assessment below to a later date.
        This is <strong>not final yet</strong> — it needs the Homeroom Coordinator's approval. Keep the original date until you hear that it is confirmed; you will get another notice either way.
    @elseif($phase === 'confirmed')
        The move was approved. Please note the new date below.
    @else
        The requested move was not approved, so the assessment stays on its original date.
    @endif
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0;border:1px solid #E8EDF3;border-radius:8px;">
    <tr>
        <td valign="top" style="padding:14px 16px;border-left:3px solid {{ $accent }};font-family:{{ $font }};">
            <div style="font-size:15px;line-height:22px;font-weight:600;color:#0F172A;">{{ $title }}</div>
            <div style="font-size:13px;line-height:20px;color:#64748B;margin:0 0 10px 0;">{{ $subjectName }}@if($teacherName) · {{ $teacherName }}@endif</div>
            @if($phase === 'declined')
                <div style="font-size:14px;line-height:22px;color:#0F172A;"><strong>Stays on:</strong> {{ $fromLabel }}</div>
            @else
                <div style="font-size:14px;line-height:22px;color:#64748B;"><strong>Original date:</strong> {{ $fromLabel }}</div>
                <div style="font-size:14px;line-height:22px;color:#0F172A;"><strong>{{ $phase === 'confirmed' ? 'New date:' : 'Proposed date:' }}</strong> {{ $toLabel }}</div>
            @endif
            <div style="font-size:13px;line-height:20px;color:#64748B;margin-top:8px;">Reason: {{ $reason }}</div>
        </td>
    </tr>
</table>

<div class="callout callout-blue" style="margin-top:24px;">
    <div class="callout-title">Questions?</div>
    Talk to your subject teacher or your Homeroom Coordinator.
</div>
@endsection

@section('footer-note')
You are receiving this because you are enrolled in {{ $sectionLabel }}.
@endsection
