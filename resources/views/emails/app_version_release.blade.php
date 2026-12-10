@extends('emails.layouts.base')

@section('header-title', "What's New in v{$version->version}")
@section('header-subtitle', $version->date->format('F j, Y'))

@section('content')
<p class="greeting">Hi {{ $employee->name }},</p>
<p class="lead">{{ $version->remarks }}</p>

@php $preview = $version->changes['preview'] ?? null; @endphp
@if($preview && !empty($preview['title']))
<div class="preview-callout">
    <span class="preview-pill">{{ $preview['label'] ?? 'Preview' }}</span>
    <p class="preview-title">{{ $preview['title'] }}</p>
    @if(!empty($preview['note']))<p class="preview-note">{{ $preview['note'] }}</p>@endif
    @if(!empty($preview['details']))
    <ul class="preview-list">
        @foreach($preview['details'] as $detail)<li>{{ $detail }}</li>@endforeach
    </ul>
    @endif
</div>
@endif

@php
    $slides = $highlights ?? [];
    $slideCards = array_slice($slides, 0, 4); // hero + up to 3 cards
@endphp
@foreach($slideCards as $i => $slide)
@php
    // Attached inline (cid:) like the logo; a link only when there is no local file.
    $src = ! empty($slide['email_file']) && isset($message) && method_exists($message, 'embed')
        ? $message->embed(public_path($slide['email_file']))
        : ($slide['email_image'] ?? $slide['image']);
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:{{ $i === 0 ? '4px' : '22px' }} 0 0 0;">
    <tr>
        <td>
            <img src="{{ $src }}" alt="{{ $slide['alt'] }}" width="520" style="display:block;width:100%;max-width:520px;height:auto;border:1px solid #E2E8F0;border-radius:10px;background-color:#EFF8FF;">
        </td>
    </tr>
    <tr>
        <td style="padding-top:10px;">
            <p style="margin:0;font-size:{{ $i === 0 ? '18px' : '16px' }};line-height:24px;font-weight:700;color:#0F172A;">{{ $slide['title'] }}</p>
            @if(!empty($slide['body']))<p style="margin:4px 0 0 0;font-size:14px;line-height:22px;color:#475569;">{{ $slide['body'] }}</p>@endif
        </td>
    </tr>
</table>
@endforeach
@if(count($slideCards))
<hr class="divider">
<p style="margin:0 0 4px 0;font-size:15px;line-height:22px;font-weight:600;color:#0F172A;">Also in this release</p>
@endif

@php
    $groups = [
        ['key' => 'features', 'label' => 'Features', 'dot' => 'change-dot-blue'],
        ['key' => 'fixes', 'label' => 'Fixes', 'dot' => 'change-dot-slate'],
        ['key' => 'improvements', 'label' => 'Improvements', 'dot' => 'change-dot-slate'],
    ];
@endphp

@foreach($groups as $group)
    @php $items = $version->changes[$group['key']] ?? []; @endphp
    @if(count($items))
    <div class="change-group">
        <p class="change-group-title">{{ $group['label'] }}</p>
        <ul class="change-list">
            @foreach($items as $item)
            <li class="change-item"><span class="{{ $group['dot'] }}"></span>{{ $item }}</li>
            @endforeach
        </ul>
    </div>
    @endif
@endforeach
@endsection

@section('actions')
<x-email.button href="{{ route('changelog.index') }}#version-{{ $version->version }}">{{ empty($highlights) ? 'See Full Changelog' : 'Open in Atlas' }}</x-email.button>
@endsection

@section('footer-note', "You're receiving this because you have an active Atlas account.")
