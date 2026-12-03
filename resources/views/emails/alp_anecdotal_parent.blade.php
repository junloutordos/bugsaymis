@extends('emails.layouts.base')

@section('header-title')A report is waiting for your signature
@endsection
@section('header-subtitle', 'Alternative Learning Program')

@section('content')
<p class="greeting">Dear Parent/Guardian,</p>
<p class="lead">The adviser of <strong>{{ $program }}</strong> has written an anecdotal report about your child. Please open it, read it and sign it. You will be asked for your child's date of birth.</p>

<x-email.button :href="$url">Open the report</x-email.button>

<p class="muted" style="font-size:12px;">This personal link works until {{ $expires }}. Please do not forward it.</p>
@endsection
