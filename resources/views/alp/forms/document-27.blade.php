@extends('alp.forms._layout')
@php
    $officers = $cycle->officers->sortBy('sort_order');
@endphp
@section('content')
@include('alp.forms._header', [
    'title' => 'OFFICIAL LIST OF OFFICERS',
    'periodLine' => 'S.Y. '.$cycle->schoolYear->name,
])

<p class="field-line">ALP: <span class="fill"><strong>{{ $cycle->program->name }}</strong></span></p>
<p>The following is the list of scholars who will serve as the official officers:</p>

<table class="bordered compact">
    <thead><tr><th>Names</th><th>Sex</th><th>Grade &amp; Section</th><th>Position</th></tr></thead>
    <tbody>
    @foreach($officers as $officer)
        <tr>
            <td>{{ \App\Services\ALP\AlpNameFormatter::format($officer->membership->student->full_name) }}</td>
            <td>{{ $officer->membership->student->sex }}</td>
            <td>{{ $officer->membership->enrollment?->grade_level }} - {{ $officer->membership->enrollment?->section?->sectionname }}</td>
            <td>{{ $officer->position }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

{{-- Landscape sheet: all four signatories in one row so the block stays on the page with the list. --}}
@include('alp.forms._signatures', ['gapLines' => 2, 'rowGap' => 14, 'rows' => [
    [
        ['action' => 'Prepared by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null],
        ['action' => 'Recommended by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null],
        ['action' => 'Approved by:', 'name' => $signatories['campus_director'] ?? null, 'role' => 'Campus Director', 'signature' => $signatureImages['campus_director'] ?? null, 'signed_at' => $signatureDates['campus_director'] ?? null],
    ],
]])
@endsection
