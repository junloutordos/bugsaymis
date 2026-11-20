@extends('emails.layouts.base')

@section('header-title')Forms waiting for your signature
@endsection
@section('header-subtitle', 'Alternative Learning Program')

@section('content')
<p class="greeting">Dear <strong>{{ $student->full_name }}</strong>,</p>
<p class="lead">As an officer of <strong>{{ $program }}</strong>, your name appears on these forms. Please read and sign them in the Student Portal or in the AtlasGo app:</p>

<ul style="margin:12px 0 18px 18px; padding:0; font-size:14px; color:#334155;">
@foreach($forms as $form)
    <li style="margin-bottom:4px;">{{ $form['title'] }} ({{ $form['form_code'] }}) &middot; as ALP {{ ucfirst($form['slot']) }}@if($form['stale']) &middot; changed since you signed, please sign again @endif</li>
@endforeach
</ul>

<x-email.button :href="$url">Open My ALP</x-email.button>

<p class="muted" style="font-size:12px;">You will need your signature and 6-digit signing PIN. Never share your PIN with anyone.</p>
@endsection
