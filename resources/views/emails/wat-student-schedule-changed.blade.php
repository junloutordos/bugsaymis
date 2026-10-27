@extends('emails.layouts.base')

@section('email-title', 'Your assessment schedule changed')
@section('header-subtitle', 'Weekly Assessment Schedule · ' . $sectionLabel)
@section('header-title', 'Schedule updated')
@section('preheader')
    {{ count($changes) }} {{ \Illuminate\Support\Str::plural('change', count($changes)) }} to your assessments for {{ $weekRange }}
@endsection

@section('content')
@php
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif";
@endphp
<p class="greeting">Hello, {{ $firstName }}!</p>

<p class="lead">
    The assessment schedule of <strong>{{ $sectionLabel }}</strong> for <strong>{{ $weekRange }}</strong> was updated after you were first told about it.
    Please use the dates below instead of the ones you received earlier.
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0;border:1px solid #E8EDF3;border-radius:8px;">
    @foreach($changes as $change)
    <tr>
        <td valign="top" style="padding:14px 16px;{{ ! $loop->last ? 'border-bottom:1px solid #EEF2F6;' : '' }}border-left:3px solid {{ $change['kind'] === 'removed' ? '#94A3B8' : '#0068D6' }};font-family:{{ $font }};">
            <div style="font-size:15px;line-height:22px;font-weight:600;color:#0F172A;">{{ $change['title'] }}</div>
            <div style="font-size:13px;line-height:20px;color:#64748B;margin:0 0 8px 0;">{{ $change['subject'] }}</div>
            @if($change['kind'] === 'moved')
                <div style="font-size:14px;line-height:22px;color:#64748B;"><strong>Was:</strong> {{ $change['from'] }}</div>
                <div style="font-size:14px;line-height:22px;color:#0F172A;"><strong>Now:</strong> {{ $change['to'] }}</div>
            @elseif($change['kind'] === 'added')
                <div style="font-size:14px;line-height:22px;color:#0F172A;"><strong>New:</strong> {{ $change['to'] }}</div>
            @else
                <div style="font-size:14px;line-height:22px;color:#0F172A;"><strong>No longer on:</strong> {{ $change['from'] }}</div>
            @endif
        </td>
    </tr>
    @endforeach
</table>

<div class="callout callout-blue" style="margin-top:24px;">
    <div class="callout-title">Questions?</div>
    Talk to your subject teacher
    @if($coordinatorName)or your Homeroom Coordinator, <strong>{{ $coordinatorName }}</strong>@else or your Homeroom Coordinator @endif.
</div>
@endsection

@section('footer-note')
You are receiving this because you are enrolled in {{ $sectionLabel }}.
@endsection
