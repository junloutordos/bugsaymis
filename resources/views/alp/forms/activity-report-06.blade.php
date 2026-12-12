@extends('alp.forms._layout')
@php
    $d = $report->data ?? [];
    $club = $cycle->program->name;
    $photos = $photoUris ?? [];
@endphp
@section('content')
<div class="form-header">
    <div class="system">PHILIPPINE SCIENCE HIGH SCHOOL</div>
    <div class="campus">CAMPUS: CARAGA REGION</div>
    <h1>ACTIVITY REPORT FORM</h1>
</div>
<table class="plain"><tr><td style="width:55%"></td><td style="text-align:right">AR NO.: <strong>{{ $report->form_no ?? '______________' }}</strong><div style="font-size:7.5pt">(EC/CC-YYYY-NNN)</div></td></tr></table>

<p class="field-line"><strong>TITLE OF ACTIVITY:</strong> {{ $d['title'] ?? '' }}</p>
<p class="field-line"><strong>DATE OF ACTIVITY:</strong> {{ $d['activity_date'] ?? '' }}</p>

<p style="margin-top:6px"><strong>HIGHLIGHTS OF ACTIVITY:</strong></p>
@include('alp.forms._rich', ['value' => $d['highlights'] ?? '', 'class' => 'body-justify'])
<p style="margin-top:6px"><strong>SPECIFIC ACCOMPLISHMENT:</strong></p>
@include('alp.forms._rich', ['value' => $d['accomplishments'] ?? '', 'class' => 'body-justify'])
<p style="margin-top:6px"><strong>RECOMMENDATIONS:</strong></p>
@include('alp.forms._rich', ['value' => $d['recommendations'] ?? '', 'class' => 'body-justify'])

@if(count($photos))
<p style="margin-top:8px"><strong>Snapshots:</strong></p>
<table class="plain" style="width:100%">
    @foreach(array_chunk($photos, 2) as $pair)
    <tr>
        @foreach($pair as $photo)
        <td style="width:50%; padding:4px; text-align:center; vertical-align:top">
            <img src="{{ $photo['uri'] }}" style="max-width:100%; max-height:200px">
            @if(filled($photo['caption']))<div style="font-size:8pt; margin-top:2px">{{ $photo['caption'] }}</div>@endif
        </td>
        @endforeach
        @if(count($pair) === 1)<td style="width:50%"></td>@endif
    </tr>
    @endforeach
</table>
@endif

<div style="page-break-inside: avoid">
@include('alp.forms._signatures', ['rowGap' => 14, 'gapLines' => 2, 'rows' => [
    [
        ['action' => 'Prepared by:', 'name' => $signatories['president'] ?? null, 'role' => ($signatories['president_title'] ?? 'President').', '.$club, 'signature' => $officerSignatures['president']['image'] ?? null, 'signed_at' => $officerSignatures['president']['signed_at'] ?? null, 'date' => true],
        ['action' => 'Noted by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser, '.$club, 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null, 'date' => true],
    ],
    [
        ['action' => "\u{00A0}", 'name' => null, 'role' => "\u{00A0}"],
        ['action' => "\u{00A0}", 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null, 'date' => true],
    ],
    [['action' => 'Submitted to:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'DSA Chief/Asst. Division Chief for Student Affairs', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null, 'date' => true]],
]])
</div>
@endsection
