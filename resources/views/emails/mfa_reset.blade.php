@extends('emails.layouts.base')

@section('header-title', 'Two-step sign-in was reset')
@section('header-subtitle', now()->format('F j, Y'))

@section('content')
<p class="greeting">Hi {{ $employee->name }},</p>
<p class="lead">
    @if($resetBy)An administrator ({{ $resetBy }}) reset the two-step sign-in on your Atlas account.@else An administrator reset the two-step sign-in on your Atlas account.@endif
    Your authenticator app and recovery codes no longer work, and every trusted browser was removed.
</p>
<p>The next time you sign in with Google, Atlas will ask you to set up two-step sign-in again on your current phone.</p>
<p>If you did not ask for this, contact the MIS administrator right away.</p>
@endsection
