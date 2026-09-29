@extends('emails.layouts.base')

@section('header-title', "What's New in v{$version->version}")
@section('header-subtitle', $version->date->format('F j, Y'))

@section('content')
<p class="greeting">Hi {{ $employee->name }},</p>
<p class="lead">{{ $version->remarks }}</p>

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
<a href="{{ route('changelog.index') }}#version-{{ $version->version }}" class="btn btn-primary">See Full Changelog</a>
@endsection

@section('footer-note', "You're receiving this because you have an active Atlas account.")
