@extends('emails.layouts.base')

@section('header-title', $announcement->title)
@section('header-subtitle', 'Announcement')
@section('preheader', \Illuminate\Support\Str::limit(strip_tags($announcement->body), 110))

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>

@if(!empty($poster))
<p style="margin:0 0 20px 0;">
    <img src="{{ $message->embedData($poster['data'], 'announcement-poster', $poster['mime']) }}" alt="{{ $announcement->title }}" width="520" style="display:block;width:100%;max-width:520px;height:auto;border-radius:8px;border:1px solid #E3E8EF;">
</p>
@endif

<p class="lead" style="white-space:pre-line;">{{ $announcement->body }}</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Posted</td><td class="val">{{ $announcement->published_at?->timezone('Asia/Manila')->format('F j, Y') }}</td></tr>
    @if($announcement->createdBy)
    <tr><td class="lbl">From</td><td class="val">{{ $announcement->createdBy->name }}</td></tr>
    @endif
</table>
@endsection

@section('actions')
@if(!empty($viewUrl))
<x-email.button href="{{ $viewUrl }}">View announcement</x-email.button>
@endif
@endsection
