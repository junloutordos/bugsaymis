@extends('emails.layouts.base')

@section('header-title', 'Set up two-step sign-in')
@section('header-subtitle', 'Atlas')

@section('content')
<p class="greeting">Hi {{ $employee->name }},</p>
<p class="lead">
    @if($dateLabel)
        Two-step sign-in becomes required on <strong>{{ $dateLabel }}</strong>. You haven't set it up yet.
    @else
        You haven't set up two-step sign-in for Atlas yet.
    @endif
    It takes about a minute, and you only do it once.
</p>
<p>After you sign in with Google, Atlas asks for a 6-digit code from an authenticator app on your phone. This keeps payroll, HR records and student data safe even if someone gets into a Google account.</p>
<p><a href="{{ $setupUrl }}">Set it up now</a></p>
@if($videoUrl)
<p>Prefer to watch? <a href="{{ $videoUrl }}">Watch the 2-minute video guide</a>. It shows every step.</p>
<p>You can also read the <a href="{{ $guideUrl }}">step-by-step guide</a>, or ask the MIS administrator for help.</p>
@else
<p>Not sure how? Read the <a href="{{ $guideUrl }}">step-by-step guide</a>, or ask the MIS administrator for help.</p>
@endif
@endsection
