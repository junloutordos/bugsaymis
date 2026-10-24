@extends('emails.layouts.base')

@section('header-title', 'Grades Now Available')
@section('header-subtitle', 'Student Grades · S.Y. ' . $schoolYear)

@section('content')
<p class="greeting">Hello, {{ $greetingName }}!</p>

<p class="lead">
    @if($forParent)
        The <strong>{{ $quarterLabel }}</strong> grades of <strong>{{ implode(', ', $studentNames) }}</strong>
        have been officially released and are now available in the AtlasGo app.
    @else
        Your <strong>{{ $quarterLabel }}</strong> grades have been officially released and are now available in the AtlasGo app.
    @endif
</p>

<div class="callout callout-blue">
    <div class="callout-title">How to view</div>
    Open AtlasGo and go to the <strong>Grades</strong> tab. You can also sign in to the Student Portal.
</div>

<p style="font-size:13px;color:#64748b;margin-top:16px;">
    For questions about the grades, please coordinate with the adviser or the Registrar's Office.
</p>
@endsection
