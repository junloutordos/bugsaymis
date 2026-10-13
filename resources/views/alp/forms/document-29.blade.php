@extends('alp.forms._layout')
@php
    $members = $cycle->memberships->where('status', 'active');
@endphp
@section('content')
@include('alp.forms._header', [
    'title' => 'OFFICIAL CLASS LIST',
    'periodLine' => 'S.Y. '.$cycle->schoolYear->name,
])

<p class="field-line">Alternative Learning Program: <span class="fill">{{ $cycle->program->name }}</span></p>

<table class="bordered compact">
    <thead><tr><th style="width:6%">#</th><th style="width:32%">Name/s</th><th style="width:10%">Sex</th><th style="width:20%">Grade and Section</th><th style="width:32%">Signature/s</th></tr></thead>
    <tbody>
    @foreach($members as $member)
        <tr>
            <td style="white-space:nowrap">{{ $loop->iteration }}.</td>
            <td>{{ \App\Services\ALP\AlpNameFormatter::format($member->student->full_name) }}</td>
            <td>{{ $member->student->sex }}</td>
            <td>{{ $member->enrollment?->grade_level }} - {{ $member->enrollment?->section?->sectionname }}</td>
            <td>&nbsp;</td>
        </tr>
    @endforeach
    </tbody>
</table>

@include('alp.forms._signatures', ['rows' => [
    [
        ['action' => 'Prepared by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null],
    ],
    [
        ['action' => 'Recommended by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null],
        ['action' => 'Approved by:', 'name' => $signatories['campus_director'] ?? null, 'role' => 'Campus Director', 'signature' => $signatureImages['campus_director'] ?? null, 'signed_at' => $signatureDates['campus_director'] ?? null],
    ],
]])
@endsection
