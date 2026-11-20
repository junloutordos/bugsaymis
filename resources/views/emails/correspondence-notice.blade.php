@extends('emails.layouts.base')

@section('header-title', 'A letter is ready for you')
@section('header-subtitle', 'PSHS-CRC Records Office')
@section('preheader', 'The Records Office has released a letter for you to read in Atlas.')

@section('content')
<p class="greeting">Dear Parent/Guardian,</p>

<p class="lead">The Records Office of the Philippine Science High School – Caraga Region Campus has released an official letter concerning your child. For privacy, the letter is not included in this email. Please open it through your personal secure link.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Reference</td><td class="val">{{ $reference }}</td></tr>
    <tr><td class="lbl">Link valid until</td><td class="val">{{ $expiresAt->format('F j, Y') }}</td></tr>
</table>

<p style="margin:16px 0 0 0;">You will be asked to confirm your child's date of birth before the letter is shown.</p>
<p style="margin:12px 0 0 0;color:#64748B;font-size:13px;">If you are not the parent or guardian of a PSHS-CRC scholar, please do not open the link and let the school know that this message reached you by mistake.</p>
@endsection

@section('actions')
<x-email.button href="{{ $viewUrl }}">Open the letter</x-email.button>
@endsection
