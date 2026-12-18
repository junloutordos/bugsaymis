@extends('emails.layouts.base')

@section('email-title', 'Your assessments this week')
@section('header-subtitle', 'Weekly Assessment Schedule · S.Y. ' . $schoolYear)
@section('header-title', $weekRange)
@section('preheader')
    {{ $counts['total'] }} {{ \Illuminate\Support\Str::plural('assessment', $counts['total']) }} scheduled for you this week · {{ $sectionLabel }} · approved by the CID Chief
@endsection


@section('content')
@php
    /* Inline styles for the schedule blocks — the shared layout owns the page chrome, these are specific to this mail. */
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif";
    $badge = fn (string $bg, string $fg) => "display:inline-block;margin:0 6px 4px 0;padding:2px 10px;border-radius:999px;background-color:{$bg};color:{$fg};font-size:11px;line-height:18px;font-weight:600;white-space:nowrap;";
@endphp
<p class="greeting">Hello, {{ $firstName }}!</p>

<p class="lead">
    The Weekly Assessment Tracker of <strong>{{ $sectionLabel }}</strong> for
    <strong>{{ $weekRange }}</strong> has been approved by the Curriculum and Instruction Division Chief.
    Here are the assessments scheduled for you this week.
</p>

{{-- At a glance --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 8px 0;border:1px solid #E3E8EF;border-radius:10px;background-color:#F8FAFC;">
    <tr>
        <td width="34%" align="center" style="padding:16px 8px;font-family:{{ $font }};">
            <div style="font-size:26px;line-height:32px;font-weight:700;color:#0A2A5E;">{{ $counts['total'] }}</div>
            <div style="font-size:11px;line-height:16px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#64748B;">{{ \Illuminate\Support\Str::plural('Assessment', $counts['total']) }}</div>
        </td>
        <td width="33%" align="center" style="padding:16px 8px;border-left:1px solid #E3E8EF;font-family:{{ $font }};">
            <div style="font-size:26px;line-height:32px;font-weight:700;color:#047857;">{{ $counts['graded'] }}</div>
            <div style="font-size:11px;line-height:16px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#64748B;">Graded</div>
        </td>
        <td width="33%" align="center" style="padding:16px 8px;border-left:1px solid #E3E8EF;font-family:{{ $font }};">
            <div style="font-size:26px;line-height:32px;font-weight:700;color:#B45309;">{{ $counts['major'] }}</div>
            <div style="font-size:11px;line-height:16px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#64748B;">Major</div>
        </td>
    </tr>
</table>

@if($portalUrl)
<div style="margin:18px 0 4px 0;">
    <x-email.button href="{{ $portalUrl }}">Open in Student Portal</x-email.button>
</div>
@endif

{{-- Day by day --}}
@foreach($days as $day)
    <p class="section-label" style="margin-top:28px;">
        {{ $day['label'] }}
        @if(count($day['items']))
            <span style="font-weight:500;letter-spacing:0;text-transform:none;color:#94A3B8;"> · {{ count($day['items']) }} {{ \Illuminate\Support\Str::plural('assessment', count($day['items'])) }}</span>
        @endif
    </p>

    @if(count($day['items']))
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #E8EDF3;border-radius:8px;">
            @foreach($day['items'] as $item)
            <tr>
                <td width="104" valign="top" style="padding:12px 12px 12px 14px;{{ ! $loop->last ? 'border-bottom:1px solid #EEF2F6;' : '' }}background-color:#F8FAFC;font-family:{{ $font }};font-size:12px;line-height:18px;font-weight:600;color:#0A2A5E;">
                    {{ $item['time'] ?? '—' }}
                </td>
                <td valign="top" style="padding:12px 14px;{{ ! $loop->last ? 'border-bottom:1px solid #EEF2F6;' : '' }}border-left:3px solid {{ $item['is_major'] ? '#FDA707' : '#0068D6' }};font-family:{{ $font }};">
                    <div style="font-size:15px;line-height:22px;font-weight:600;color:#0F172A;">{{ $item['title'] }}</div>
                    <div style="font-size:13px;line-height:20px;color:#64748B;margin:0 0 6px 0;">
                        {{ $item['subject'] }}@if($item['teacher']) · {{ $item['teacher'] }}@endif
                    </div>
                    <div>
                        @if($item['type'])<span style="{{ $badge('#EAF2FD', '#0054B0') }}">{{ $item['type'] }}</span>@endif
                        @if($item['is_major'])<span style="{{ $badge('#FEF5E1', '#92400E') }}">Major</span>@endif
                        @if($item['is_graded'])<span style="{{ $badge('#E7F6EE', '#047857') }}">Graded</span>@else<span style="{{ $badge('#EEF2F6', '#475569') }}">Not graded</span>@endif
                    </div>
                </td>
            </tr>
            @endforeach
        </table>
    @else
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px dashed #D5DCE6;border-radius:8px;">
            <tr><td style="padding:12px 14px;font-family:{{ $font }};font-size:13px;line-height:20px;color:#94A3B8;">No assessments scheduled.</td></tr>
        </table>
    @endif
@endforeach

<div class="callout callout-blue" style="margin-top:28px;">
    <div class="callout-title">Plan ahead</div>
    Assessments marked <strong>Major</strong> carry more weight, so set aside time to review for them.
    If anything looks off, or you have questions about an assessment, please talk to your subject teacher
    @if($coordinatorName)or your Homeroom Coordinator, <strong>{{ $coordinatorName }}</strong>@else or your Homeroom Coordinator @endif.
</div>
@endsection

@section('footer-note')
You are receiving this because you are enrolled in {{ $sectionLabel }} for S.Y. {{ $schoolYear }}.
@endsection
