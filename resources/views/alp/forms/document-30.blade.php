@extends('alp.forms._layout')
@php
    $activities = $cycle->activities->sortBy('start_date');
@endphp
@section('content')
@include('alp.forms._header', [
    'title' => 'CALENDAR OF ACTIVITIES',
    'periodLine' => ($activities->pluck('semester')->filter()->unique()->count() === 1 ? $activities->pluck('semester')->filter()->first() : '_______').' Semester, S.Y. '.$cycle->schoolYear->name,
])

<table class="bordered">
    <thead><tr><th>Date/Month</th><th>Activity/Program</th><th>Learning Outcome/s</th><th>Target Participants</th><th>Venue</th><th>Budget/Resources needed</th></tr></thead>
    <tbody>
    @foreach($activities as $activity)
        <tr>
            <td>{{ $activity->start_date?->format('M j, Y') }}</td>
            <td>{{ $activity->title }}</td>
            <td>@include('alp.forms._rich', ['value' => $activity->learning_outcomes])</td>
            <td>@include('alp.forms._rich', ['value' => $activity->target_participants])</td>
            <td>{{ $activity->venue }}</td>
            <td>PHP {{ number_format((float) $activity->budget_amount, 2) }}@include('alp.forms._rich', ['value' => $activity->resources_needed])</td>
        </tr>
    @endforeach
    @if($activities->isEmpty())
        @for($i = 0; $i < 2; $i++)
        <tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
        @endfor
    @endif
    </tbody>
</table>



@include('alp.forms._officer-footer')
@include('alp.forms._signatures', ['rows' => [
    [
        ['action' => 'Prepared by:', 'name' => $signatories['president'] ?? null, 'role' => $signatories['president_title'] ?? 'ALP President', 'signature' => $officerSignatures['president']['image'] ?? null, 'signed_at' => $officerSignatures['president']['signed_at'] ?? null],
        ['action' => 'Approved by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null],
    ],
    [
        ['action' => 'Recommended by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null],
    ],
]])

@include('alp.forms._gap', ['lines' => 3])
<div class="note-block">
    <div class="note-title">Note for ALP Coordinator and Adviser:</div>
    <p><strong>Date/month</strong>: Specific day, week, or month (e.g. June 12, First week of June).</p>
    <p><strong>Activity/Program</strong>: Title of activity (e.g. Enlistment, Orientation, Leadership Camp, Drills and Practice, Introduction to PH Agriculture, etc.).</p>
    <p><strong>Learning Outcome/s:</strong> Alignment with ALP's nature and objectives, ALP guidelines, and general capabilities of a PSHS graduate (e.g. leadership, critical thinking, life-long learner, critical thinker, etc.).</p>
    <p><strong>Target Participants</strong>: Must identify involvement of students such as ALP members, Grades 11-12, personnel involved or invited guests (only if applicable).</p>
    <p><strong>Venue</strong>: Identify specific location and classify if inside or outside campus.</p>
    <p><strong>Budget/Resources Needed</strong>: Materials needed, logistics, budget, etc.</p>
</div>
@endsection
