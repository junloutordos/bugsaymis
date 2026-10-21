<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #000; }
    .head { text-align: center; margin-bottom: 4mm; }
    .head .org { font-weight: bold; font-size: 9pt; }
    .head .title { font-weight: bold; font-size: 9pt; margin-top: 6mm; }
    .status { text-align: center; font-size: 7.5pt; color: #b45309; margin-bottom: 2mm; }
    table.plan { width: 100%; border-collapse: collapse; }
    table.plan th, table.plan td { border: 0.6pt solid #000; padding: 2pt 3pt; vertical-align: middle; }
    table.plan th { font-weight: bold; text-align: center; }
    table.plan td.c { text-align: center; }
    table.sign { width: 100%; margin-top: 10mm; border-collapse: collapse; }
    table.sign td { border: none; vertical-align: bottom; }
    .line { border-bottom: 0.6pt solid #000; text-align: center; font-weight: bold; padding-top: 1mm; }
    .cap { text-align: center; font-size: 7.5pt; }
    .box { font-family: dejavusans; font-size: 10pt; }
  </style>
</head>
<body>

<div class="head">
  <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
  <div class="org">CAMPUS: Caraga Region Campus</div>
  <div class="title">Work Substitution Plan</div>
</div>

@if($plan->status !== 'approved')
  <div class="status">{{ $plan->status === 'submitted' ? 'Pending approval' : ucfirst($plan->status) }} &mdash; not yet an approved plan</div>
@endif

<table class="plan">
  <thead>
    <tr>
      <th style="width:10%;">Reason for Substitution</th>
      <th style="width:8%;">Date</th>
      <th style="width:11%;">Substitute Teacher</th>
      <th style="width:9%;">Grade and Section</th>
      <th style="width:10%;">Room/<br>Venue</th>
      <th style="width:10%;">Schedule</th>
      <th style="width:12%;">Activities and Resources</th>
      <th style="width:13%;">Expected Output</th>
      <th style="width:9%;">Accomplished?</th>
      <th style="width:8%;">Remarks<br>(for the Substitute Teacher)</th>
    </tr>
  </thead>
  <tbody>
    @foreach($plan->periods as $p)
      <tr>
        <td>{{ $plan->reason }}</td>
        <td class="c">{{ $p->date->format('M j, Y') }}</td>
        <td>{{ $substituteNames[$p->substitute_user_id] ?? '' }}</td>
        <td>{{ $p->section_label }}</td>
        <td>{{ $p->room_label }}</td>
        <td class="c">{{ \Carbon\Carbon::parse($p->start_time)->format('g:i A') }} to {{ \Carbon\Carbon::parse($p->end_time)->format('g:i A') }}</td>
        <td>{!! nl2br(e($p->activities)) !!}</td>
        <td>{!! nl2br(e($p->expected_output)) !!}</td>
        <td class="c"><span class="box">{{ $p->accomplished ? '☑' : '☐' }}</span></td>
        <td>{{ $p->remarks }}</td>
      </tr>
    @endforeach
  </tbody>
</table>

<table class="sign">
  <tr>
    <td style="width:8%;"><b>Prepared by:</b></td>
    <td style="width:32%;">
      <div style="text-align:center;height:14mm;">
        @include('partials.signature.signed-image', [
          'image' => $sigs['prepared']['uri'] ?? null,
          'signedAt' => $sigs['prepared']['signed_at'] ?? null,
          'center' => true, 'imgHeight' => '13mm', 'imgWidth' => '40mm', 'boxHeight' => '14mm',
        ])
      </div>
      <div class="line">{{ $teacherName }}</div>
      <div class="cap">Teacher's Signature over Printed Name</div>
    </td>
    <td style="width:20%;"></td>
    <td style="width:8%;"><b>Approved by:</b></td>
    <td style="width:32%;">
      <div style="text-align:center;height:14mm;">
        @include('partials.signature.signed-image', [
          'image' => $sigs['approved']['uri'] ?? null,
          'signedAt' => $sigs['approved']['signed_at'] ?? null,
          'center' => true, 'imgHeight' => '13mm', 'imgWidth' => '40mm', 'boxHeight' => '14mm',
        ])
      </div>
      <div class="line">{{ isset($sigs['approved']) ? mb_strtoupper($sigs['approved']['name']) : $approverName }}</div>
      <div class="cap">Supervisor's Signature over Printed Name</div>
    </td>
  </tr>
</table>

@include('gsu-forms._footer', ['footer' => $footer, 'reference' => 'Work Substitution Plan #'.$plan->id, 'mt' => 14])

</body>
</html>
