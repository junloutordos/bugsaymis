@extends('alp.forms._layout')
@php
    $d = $report->data ?? [];
    $club = $cycle->program->name;
    $money = fn ($v) => number_format((float) $v, 2);
    $dash = fn ($v) => ((float) $v) > 0 ? number_format((float) $v, 2) : '';
    $needsFunds = (bool) ($d['funds_required'] ?? false);
    $president = $signatories['president'] ?? null;
@endphp
@section('content')
<div class="form-header">
    <div class="system">PHILIPPINE SCIENCE HIGH SCHOOL</div>
    <div class="campus">CAMPUS: CARAGA REGION</div>
    <h1>ACTIVITY PROPOSAL FORM</h1>
</div>
<table class="plain"><tr><td style="width:55%"></td><td style="text-align:right">AP NO.: <strong>{{ $report->form_no ?? '______________' }}</strong><div style="font-size:7.5pt">(EC/CC-YYYY-NNN-VVV)</div></td></tr></table>

<p class="field-line"><strong>TITLE OF ACTIVITY:</strong> {{ $d['title'] ?? '' }}</p>
<p style="margin-top:6px"><strong>RATIONALE:</strong></p>
@include('alp.forms._rich', ['value' => $d['rationale'] ?? '', 'class' => 'body-justify'])
<p style="margin-top:6px"><strong>BRIEF DESCRIPTION OF ACTIVITY:</strong></p>
@include('alp.forms._rich', ['value' => $d['description'] ?? '', 'class' => 'body-justify'])
<p style="margin-top:6px"><strong>VENUE:</strong> {{ $d['venue'] ?? '' }}</p>
<p><strong>DURATION AND SCHEDULE:</strong> {{ $d['schedule'] ?? '' }}</p>

<p style="margin-top:6px"><strong>INTENDED PARTICIPANTS:</strong> <span style="font-size:8pt">(Specify the number of male and female participants)</span></p>
<table class="bordered compact">
    <thead>
        <tr><th rowspan="2" style="width:46%">Participants</th><th colspan="2" style="text-align:center">Sex Disaggregation</th><th rowspan="2" style="text-align:center">Total</th></tr>
        <tr><th style="text-align:center">Male</th><th style="text-align:center">Female</th></tr>
    </thead>
    <tbody>
    @foreach(($d['participants'] ?? []) as $row)
        <tr><td>{{ $row['group'] }}</td><td style="text-align:center">{{ $row['male'] }}</td><td style="text-align:center">{{ $row['female'] }}</td><td style="text-align:center">{{ $row['total'] }}</td></tr>
    @endforeach
        <tr><td><strong>Total</strong></td><td style="text-align:center"><strong>{{ $d['participant_totals']['male'] ?? 0 }}</strong></td><td style="text-align:center"><strong>{{ $d['participant_totals']['female'] ?? 0 }}</strong></td><td style="text-align:center"><strong>{{ $d['participant_totals']['total'] ?? 0 }}</strong></td></tr>
    </tbody>
</table>

<p style="margin-top:6px"><strong>BUDGETARY REQUIREMENT:</strong></p>
<table class="bordered compact">
    <thead>
        <tr><th rowspan="2" style="width:30%">Items</th><th rowspan="2" style="text-align:center">Quantity</th><th colspan="2" style="text-align:center">Source of Funds</th><th rowspan="2" style="text-align:right">Total</th><th rowspan="2">Remarks</th></tr>
        <tr><th style="text-align:right">PSHS</th><th style="text-align:right">Other sources*</th></tr>
    </thead>
    <tbody>
    @forelse(($d['budget'] ?? []) as $row)
        <tr><td>{{ $row['item'] }}</td><td style="text-align:center">{{ $row['quantity'] ?: '' }}</td><td style="text-align:right">{{ $dash($row['pshs']) }}</td><td style="text-align:right">{{ $dash($row['other']) }}</td><td style="text-align:right">{{ $money($row['total']) }}</td><td>{{ $row['remarks'] }}</td></tr>
    @empty
        <tr><td colspan="6" style="text-align:center">No funds required</td></tr>
    @endforelse
        <tr><td><strong>Total</strong></td><td></td><td style="text-align:right"><strong>{{ $money($d['budget_totals']['pshs'] ?? 0) }}</strong></td><td style="text-align:right"><strong>{{ $money($d['budget_totals']['other'] ?? 0) }}</strong></td><td style="text-align:right"><strong>{{ $money($d['budget_totals']['total'] ?? 0) }}</strong></td><td></td></tr>
    </tbody>
</table>
@if(filled($d['funds_note'] ?? null))<p style="font-size:8pt">* Note: {{ $d['funds_note'] }}</p>@else<p style="font-size:8pt">* Note: Indicate source of funds for outside funding; indicate if there is contribution/collection from students.</p>@endif

<p style="margin-top:6px"><strong>TARGET ACCOMPLISHMENTS:</strong></p>
@include('alp.forms._rich', ['value' => $d['target_accomplishments'] ?? '', 'class' => 'body-justify'])

<p style="margin-top:6px"><strong>OTHER SCHOOL RESOURCES NEEDED:</strong></p>
<table class="bordered compact">
    <thead><tr><th style="width:50%">Materials</th><th>Purpose</th></tr></thead>
    <tbody>@forelse(($d['materials'] ?? []) as $row)<tr><td>{{ $row['item'] }}</td><td>{{ $row['purpose'] }}</td></tr>@empty<tr><td colspan="2" style="text-align:center">None</td></tr>@endforelse</tbody>
</table>
<table class="bordered compact">
    <thead><tr><th style="width:50%">Personnel</th><th>Involvement</th></tr></thead>
    <tbody>@forelse(($d['personnel'] ?? []) as $row)<tr><td>{{ $row['name'] }}</td><td>{{ $row['involvement'] }}</td></tr>@empty<tr><td colspan="2" style="text-align:center">None</td></tr>@endforelse</tbody>
</table>

<p style="margin-top:6px"><strong>Risk Assessment and Management Plan:</strong></p>
<table class="bordered compact">
    <thead><tr><th style="width:30%">Potential Hazard/Risk</th><th style="width:30%">Impact/Consequence</th><th>Management/Mitigation Plan</th></tr></thead>
    <tbody>@foreach(($d['risks'] ?? []) as $row)<tr><td>{{ $row['hazard'] }}</td><td>{{ $row['impact'] }}</td><td>{{ $row['mitigation'] }}</td></tr>@endforeach</tbody>
</table>

<div style="page-break-inside: avoid">
@include('alp.forms._signatures', ['rowGap' => 14, 'gapLines' => 2, 'rows' => [
    [
        ['action' => 'Prepared by:', 'name' => $president, 'role' => ($signatories['president_title'] ?? 'President').', '.$club, 'signature' => $officerSignatures['president']['image'] ?? null, 'signed_at' => $officerSignatures['president']['signed_at'] ?? null, 'date' => true],
        ['action' => 'Noted by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser, '.$club, 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null, 'date' => true],
    ],
    [
        ['action' => "\u{00A0}", 'name' => null, 'role' => "\u{00A0}"],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null, 'date' => true],
    ],
    [
        ['action' => 'Recommending Approval:', 'name' => $stageNames['cid_chief'] ?? null, 'role' => 'DSA Chief/CID Chief', 'signature' => $signatureImages['cid_chief'] ?? null, 'signed_at' => $signatureDates['cid_chief'] ?? null, 'date' => true],
        ['action' => "\u{00A0}", 'name' => 'Not applicable', 'role' => 'RPAD Chief (For OED-initiated activity)'],
    ],
]])
@if($needsFunds)
@include('alp.forms._signatures', ['rowGap' => 14, 'gapLines' => 2, 'rows' => [
    [
        ['action' => 'Certificate of Availability of Fund:', 'name' => $stageNames['accountant'] ?? null, 'role' => 'Accountant', 'signature' => $signatureImages['accountant'] ?? null, 'signed_at' => $signatureDates['accountant'] ?? null, 'date' => true],
        ['action' => "\u{00A0}", 'name' => $stageNames['budget_officer'] ?? null, 'role' => 'Budget Officer', 'signature' => $signatureImages['budget_officer'] ?? null, 'signed_at' => $signatureDates['budget_officer'] ?? null, 'date' => true],
    ],
    [['action' => "\u{00A0}", 'name' => $stageNames['fad_chief'] ?? null, 'role' => 'FAD Chief', 'signature' => $signatureImages['fad_chief'] ?? null, 'signed_at' => $signatureDates['fad_chief'] ?? null, 'date' => true]],
]])
@else
<p style="margin-top:10px"><strong>Certificate of Availability of Fund:</strong> Not applicable (no funds required).</p>
@endif
@include('alp.forms._signatures', ['rowGap' => 14, 'gapLines' => 2, 'rows' => [
    [
        ['action' => 'Approving Authority:', 'name' => $signatories['campus_director'] ?? null, 'role' => 'Campus Director (For campus-initiated activity)', 'signature' => $signatureImages['campus_director'] ?? null, 'signed_at' => $signatureDates['campus_director'] ?? null, 'date' => true],
        ['action' => 'Approving Authority:', 'name' => 'Not applicable', 'role' => 'Executive Director (For OED-initiated activity)'],
    ],
]])
</div>
@endsection
