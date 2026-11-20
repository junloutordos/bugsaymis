@extends('alp.forms._layout')
@php
    $content = $document->content ?? [];
@endphp
@section('content')
<div class="letter">
@include('alp.forms._header', [
    'title' => 'ACCEPTANCE LETTER OF ADVISERSHIP',
    'periodLine' => 'S.Y. '.$cycle->schoolYear->name,
    'grid' => true,
])

<p class="grid-line">Date: <span class="fill">{{ data_get($content, 'date') ?: now()->format('F j, Y') }}</span></p>
@include('alp.forms._gap', ['lines' => 1])
<p class="grid-line"><strong>{{ $signatories['adviser'] ?? '' }}</strong><br>{{ $signatories['adviser_designation'] ?? 'ALP Adviser' }}</p>
@include('alp.forms._gap', ['lines' => 1])
<p class="grid-line">Dear Sir/Ma'am,</p>
@include('alp.forms._gap', ['lines' => 1])
<p class="grid-line">Greetings of integrity, excellence, and service!</p>
@include('alp.forms._gap', ['lines' => 1])
@foreach(['introduction', 'purpose', 'closing'] as $field)
@include('alp.forms._rich', ['value' => data_get($content, $field), 'class' => 'body-justify'])
@include('alp.forms._gap', ['lines' => 1])
@endforeach
<p class="grid-line">Respectfully,</p>

@include('alp.forms._officer-footer')
@include('alp.forms._signatures', ['gapLines' => 2, 'rowGap' => 4, 'rows' => [
    [['action' => '', 'name' => $signatories['president'] ?? null, 'role' => $signatories['president_title'] ?? 'ALP President', 'signature' => $officerSignatures['president']['image'] ?? null, 'signed_at' => $officerSignatures['president']['signed_at'] ?? null]],
    [
        ['action' => 'Accepted by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null],
    ],
    [
        ['action' => 'Recommended by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null],
        ['action' => 'Approved by:', 'name' => $signatories['campus_director'] ?? null, 'role' => 'Campus Director', 'signature' => $signatureImages['campus_director'] ?? null, 'signed_at' => $signatureDates['campus_director'] ?? null],
    ],
]])
</div>
@endsection
