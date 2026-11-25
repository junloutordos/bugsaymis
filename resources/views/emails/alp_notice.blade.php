@extends('emails.layouts.base')

@section('header-title', $summary['category_label'])
@section('header-subtitle', 'Alternative Learning Program')

@section('content')
<p class="greeting">Hello, {{ $greetingName }}!</p>

<p class="lead">There is a new notice for your ALP club.</p>

<table class="details" role="presentation">
    @if($summary['clubs'])<tr><td class="lbl">Club</td><td class="val">{{ $summary['clubs'] }}</td></tr>@endif
    <tr><td class="lbl">Notice</td><td class="val"><strong>{{ $summary['title'] }}</strong></td></tr>
    @if($summary['memo_no'])<tr><td class="lbl">Memo no.</td><td class="val">{{ $summary['memo_no'] }}</td></tr>@endif
    @if($summary['effectivity'])<tr><td class="lbl">Effective</td><td class="val"><strong>{{ $summary['effectivity'] }}</strong></td></tr>@endif
</table>

@if($summary['excerpt'])
<p style="font-size:14px;color:#334155;margin-top:16px;">{{ $summary['excerpt'] }}</p>
@endif

<div class="callout callout-blue">
    <div class="callout-title">Where to read it</div>
    Open the Student Portal and go to <strong>My ALP</strong> to read the full notice and open the attached memo.
</div>
@endsection

@section('actions')
<x-email.button href="{{ route('student-portal.alp') }}">Open My ALP</x-email.button>
@endsection
