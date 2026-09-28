@extends('alp.forms._layout')
@php
    $content = $document->content ?? [];
@endphp
@section('content')
@include('alp.forms._header', [
    'title' => 'APPLICATION LETTER FOR RECOGNITION',
    'periodLine' => 'S.Y. '.$cycle->schoolYear->name,
])

<p class="field-line">Date: <span class="fill">{{ data_get($content, 'date') ?: now()->format('F j, Y') }}</span></p>
@include('alp.forms._gap', ['lines' => 4])
<p><strong>{{ $signatories['coordinator'] ?? '' }}</strong><br>ALP Coordinator</p>
@include('alp.forms._gap', ['lines' => 4])
<p>Greetings of integrity, excellence, and service!</p>

<p>{{ data_get($content, 'background') }}</p>
<p>{{ data_get($content, 'purpose') }}</p>
<p>{{ data_get($content, 'membership_information') }}</p>
<p>{{ data_get($content, 'commitment') }}</p>
<p>{{ data_get($content, 'closing') }}</p>

<p style="margin-top:10px">Respectfully,</p>

@include('alp.forms._signatures', ['rows' => [
    [['action' => '', 'name' => $signatories['president'] ?? null, 'role' => 'ALP President']],
    [
        ['action' => 'Prepared by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null],
    ],
    [
        ['action' => 'Recommended by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null],
        ['action' => 'Approved by:', 'name' => $signatories['campus_director'] ?? null, 'role' => 'Campus Director', 'signature' => $signatureImages['campus_director'] ?? null],
    ],
]])
@endsection
