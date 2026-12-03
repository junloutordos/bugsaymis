@extends('alp.forms._layout')
@php
    $rows = data_get($report->data, 'rows', []);
@endphp
@section('content')
@include('alp.forms._header', [
    'title' => 'ATTENDANCE INFRACTIONS',
    'periodLine' => (filled($report->period) ? $report->period.', ' : '').'S.Y. '.$cycle->schoolYear->name,
])

<p class="field-line">Name of ALP: <span class="fill">{{ $cycle->program->name }}</span></p>
<p class="field-line">ALP Adviser: <span class="fill">{{ $signatories['adviser'] ?? '' }}</span></p>

<table class="bordered">
    <thead><tr><th style="width:5%">#</th><th>Names</th><th># of Absences</th><th># of Tardiness</th><th># of Cutting class</th><th style="width:34%">Dates</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
        <tr>
            <td>{{ $loop->iteration }}.</td>
            <td>{{ data_get($row, 'name') }}</td>
            <td style="text-align:center">{{ data_get($row, 'absent') }}</td>
            <td style="text-align:center">{{ data_get($row, 'tardy') }}</td>
            <td style="text-align:center">{{ data_get($row, 'cutting') }}</td>
            <td>{{ implode(', ', data_get($row, 'dates', [])) }}</td>
        </tr>
    @empty
        <tr><td colspan="6" style="text-align:center">No absences, tardiness or cutting class recorded for this period.</td></tr>
    @endforelse
    </tbody>
</table>

@include('alp.forms._signatures', ['rows' => [
    [
        ['action' => 'Prepared by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null],
    ],
    [['action' => 'Approved by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null]],
]])
@endsection
