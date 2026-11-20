@extends('emails.layouts.base')

@section('header-title')Sign your class list
@endsection
@section('header-subtitle', 'Alternative Learning Program')

@section('content')
<p class="greeting">Dear <strong>{{ $student->full_name }}</strong>,</p>
<p class="lead">You are enlisted in <strong>{{ $program }}</strong>. Please sign next to your name on the Official Class List (PSHS-00-F-DSA-29) in the Student Portal or in the AtlasGo app.</p>

<x-email.button :href="$url">Open My ALP</x-email.button>

<p class="muted" style="font-size:12px;">You will need your signature and 6-digit signing PIN. If you have not set them up yet, you can do that first in My ALP. Never share your PIN with anyone.</p>
@endsection
