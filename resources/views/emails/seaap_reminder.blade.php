@extends('emails.layouts.base')

@section('header-title')ALP adviser evaluation
@endsection
@section('header-subtitle', 'Alternative Learning Program')

@section('content')
<p class="greeting">Dear <strong>{{ $student->full_name }}</strong>,</p>
<p class="lead">You have not yet answered the <strong>{{ $periodName }}</strong> evaluation of your ALP adviser. It takes a few minutes, and your answers are kept confidential.</p>

@if($closesOn)
<div class="callout callout-blue">
    <div class="callout-title">Closing date</div>
    {{ \Carbon\Carbon::parse($closesOn)->format('F j, Y') }}. Once it closes, it can no longer be answered.
</div>
@endif

<x-email.button :href="$url">Answer the evaluation</x-email.button>

<p class="muted" style="font-size:12px;">You can also answer it in the Student Portal under ALP Evaluation.</p>
@endsection
