@extends('emails.layouts.base')

@section('email-title', $content['type_name'])
@section('header-title', $content['type_name'])
@section('header-subtitle', $content['period_label'])
@section('preheader', $content['subject'])

@php
    $ctaLabels = [
        'approvals' => 'Open approvals inbox', 'announcements' => 'Read announcements', 'calendar' => 'Open my dashboard',
        'my_work' => 'See my requests', 'hr_snapshot' => 'Open my leave', 'campus_snapshot' => 'Open the dashboard', 'whats_new' => 'See what is new',
    ];
@endphp

@section('content')
<p class="muted" style="margin:0 0 14px 0;text-align:right;"><a href="{{ $browserUrl }}" style="color:#64748B;">View in browser</a></p>

<p class="greeting">Hello <strong>{{ $firstName }}</strong>,</p>
<p class="lead">{{ $content['lead'] ?? 'Here is your summary for '.$content['period_label'].'.' }}</p>

@if(!empty($content['editors_note']))
<div class="callout callout-blue">
    <p class="callout-title">A note from the campus</p>
    <p style="margin:0;white-space:pre-line;">{{ $content['editors_note'] }}</p>
</div>
@endif

@if(!empty($content['kpis']))
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0 8px 0;border:1px solid #E3EAF4;border-radius:12px;background-color:#F8FAFD;border-collapse:separate;">
    <tr>
        @foreach($content['kpis'] as $i => $kpi)
        <td align="center" width="{{ floor(100 / count($content['kpis'])) }}%" style="padding:16px 6px;@if($i > 0)border-left:1px solid #E3EAF4;@endif">
            <p style="margin:0;font-size:26px;line-height:32px;font-weight:700;color:#0A2A5E;">{{ $kpi['value'] }}</p>
            <p style="margin:4px 0 0 0;font-size:11px;line-height:15px;font-weight:600;letter-spacing:.05em;text-transform:uppercase;color:#64748B;">{{ $kpi['label'] }}</p>
        </td>
        @endforeach
    </tr>
</table>
@endif

@php $group = null; @endphp
@foreach($content['blocks'] as $block)
    @if(!empty($block['group']) && $block['group'] !== $group)
        @php $group = $block['group']; @endphp
        <p style="margin:32px 0 0 0;padding:0 0 6px 0;border-bottom:2px solid #0A2A5E;font-size:16px;line-height:24px;font-weight:700;color:#0A2A5E;">{{ $group }}</p>
    @endif
    @include($block['view'], ['label' => $block['label'], 'data' => $block['data'], 'ctaLabel' => $ctaLabels[$block['key']] ?? 'Open'])
@endforeach
@endsection

@section('footer-note')
<a href="{{ $preferencesUrl }}" style="color:#6B7A93;">Manage email summaries</a> &nbsp;·&nbsp; <a href="{{ $unsubscribeUrl }}" style="color:#6B7A93;">Unsubscribe from this email</a>
@endsection
