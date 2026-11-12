@extends('alp.forms._layout')
@section('content')
@include('alp.forms._header', [
    'title' => 'CALENDAR OF ACTIVITIES',
    'periodLine' => ($semester ? $semester : '_______').' Semester, S.Y. '.$schoolYear->name,
    'extraLines' => ['Consolidated — all Alternative Learning Programs'],
])

<table class="bordered">
    <thead><tr><th>Date/Month</th><th>ALP</th><th>Activity/Program</th><th>Learning Outcome/s</th><th>Target Participants</th><th>Venue</th><th>Budget/Resources needed</th></tr></thead>
    <tbody>
    @forelse($activities as $activity)
        <tr>
            <td>{{ $activity->start_date?->format('M j, Y') }}@if($activity->end_date && ! $activity->end_date->isSameDay($activity->start_date)) – {{ $activity->end_date->format('M j, Y') }}@endif</td>
            <td>{{ $activity->cycle->program->name }}</td>
            <td>{{ $activity->title }}</td>
            <td>@include('alp.forms._rich', ['value' => $activity->learning_outcomes])</td>
            <td>@include('alp.forms._rich', ['value' => $activity->target_participants])</td>
            <td>{{ $activity->venue }}{{ $activity->is_off_campus ? ' (off campus)' : '' }}</td>
            <td>PHP {{ number_format((float) $activity->budget_amount, 2) }}@include('alp.forms._rich', ['value' => $activity->resources_needed])</td>
        </tr>
    @empty
        <tr><td colspan="7">No planned activities recorded.</td></tr>
    @endforelse
    </tbody>
</table>

@include('alp.forms._signatures', ['rows' => [
    [
        ['action' => 'Prepared by:', 'name' => null, 'role' => 'ALP Coordinator'],
        ['action' => 'Noted by:', 'name' => $dsaChief ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief'],
    ],
]])
@endsection
