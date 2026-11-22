@extends('alp.forms._layout')
@php
    $content = $document->content ?? [];
@endphp
@section('content')
<div class="constitution">
@include('alp.forms._header', [
    'title' => 'CONSTITUTION AND BY LAWS – '.$cycle->program->name,
    'periodLine' => 'S.Y. '.$cycle->schoolYear->name,
])

<h2 style="text-align:center">ALP Preamble</h2>
@include('alp.forms._rich', ['value' => data_get($content, 'preamble')])

<div class="article-heading article-heading-centered">Article I. Declaration of the Organization</div>
<div class="article-section"><span class="section-label">Section 1: Name and Logo</span>@include('alp.forms._rich', ['value' => data_get($content, 'a1_name_and_logo')])</div>
<div class="article-section"><span class="section-label">Section 2: Purpose and Rationale</span>@include('alp.forms._rich', ['value' => data_get($content, 'a1_purpose_rationale')])</div>
<div class="article-section"><span class="section-label">Section 3: Mission</span>@include('alp.forms._rich', ['value' => data_get($content, 'a1_mission')])</div>
<div class="article-section"><span class="section-label">Section 4: Objectives</span>
    <ul>@foreach((array) data_get($content, 'a1_objectives', []) as $item)<li>{{ $item }}</li>@endforeach</ul>
</div>

<div class="article-heading article-heading-centered">Article II. Membership</div>
<div class="article-section">
    <span class="section-label">Section 1: Eligibility/membership requirements</span>
    @include('alp.forms._rich', ['value' => data_get($content, 'a2_eligibility')])
    <p class="boxed"><strong class="inline-label">No Hazing Provision:</strong> {{ data_get($content, 'no_hazing_provision') ? 'Hazing or initiation in any form is prohibited as a requirement for membership.' : 'Not yet provided.' }}</p>
</div>
<div class="article-section"><span class="section-label">Section 2: Active members</span>@include('alp.forms._rich', ['value' => data_get($content, 'a2_active_members')])</div>
<div class="article-section"><span class="section-label">Section 3: Termination of membership</span>@include('alp.forms._rich', ['value' => data_get($content, 'a2_termination')])</div>

<div class="article-heading article-heading-centered">Article III. Provision of Rights and Privileges</div>
<div class="article-section"><span class="section-label">Section 1: Equal opportunity</span>@include('alp.forms._rich', ['value' => data_get($content, 'a3_equal_opportunity')])</div>
<div class="article-section"><span class="section-label">Section 2: Right to petition</span>@include('alp.forms._rich', ['value' => data_get($content, 'a3_right_to_petition')])</div>
<div class="article-section"><span class="section-label">Section 3: Freedom of Expression</span>@include('alp.forms._rich', ['value' => data_get($content, 'a3_freedom_of_expression')])</div>
<div class="article-section"><span class="section-label">Section 4: Right to Public Information</span>@include('alp.forms._rich', ['value' => data_get($content, 'a3_right_to_public_information')])</div>

<div class="article-heading article-heading-centered">Article IV. Executive Board/Officers</div>
<div class="article-section"><span class="section-label">Section 1: Members of the Executive Board/Officers</span>@include('alp.forms._rich', ['value' => data_get($content, 'a4_members_board')])</div>
<div class="article-section"><span class="section-label">Section 2: Role of the Executive Board/Officers</span>@include('alp.forms._rich', ['value' => data_get($content, 'a4_role_board')])</div>
<div class="article-section"><span class="section-label">Section 3: Procedure for the appointment of the Executive Board/Officers</span>@include('alp.forms._rich', ['value' => data_get($content, 'a4_appointment_procedure')])</div>
<div class="article-section"><span class="section-label">Section 4: Duties of the Adviser</span>@include('alp.forms._rich', ['value' => data_get($content, 'a4_adviser_duties')])</div>

<div class="article-heading article-heading-centered">Article V. Meetings</div>
<div class="article-section"><span class="section-label">Section 1: Schedule</span>@include('alp.forms._rich', ['value' => data_get($content, 'a5_schedule')])</div>
<div class="article-section"><span class="section-label">Section II: Meeting process</span>@include('alp.forms._rich', ['value' => data_get($content, 'a5_meeting_process')])</div>
<div class="article-section"><span class="section-label">Section III: Absenteeism</span>@include('alp.forms._rich', ['value' => data_get($content, 'a5_absenteeism')])</div>

</div>

{{-- Article VI + officer footer + signatures stay together, so the last page never holds signatures alone. --}}
<div class="sig-keep constitution">
<div class="article-heading article-heading-centered">Article VI. Amendments</div>
<div class="article-section"><span class="section-label">Section 1: Procedure of amendments</span>@include('alp.forms._rich', ['value' => data_get($content, 'a6_amendments')])</div>

@include('alp.forms._officer-footer')
@include('alp.forms._signatures', ['rows' => [
    [['action' => 'Prepared by:', 'name' => $signatories['president'] ?? null, 'role' => $signatories['president_title'] ?? 'ALP President', 'signature' => $officerSignatures['president']['image'] ?? null, 'signed_at' => $officerSignatures['president']['signed_at'] ?? null]],
    [
        ['action' => 'Approved by:', 'name' => $signatories['adviser'] ?? null, 'role' => 'ALP Adviser', 'signature' => $signatureImages['adviser'] ?? null, 'signed_at' => $signatureDates['adviser'] ?? null],
        ['action' => 'Noted by:', 'name' => $signatories['coordinator'] ?? null, 'role' => 'ALP Coordinator', 'signature' => $signatureImages['coordinator'] ?? null, 'signed_at' => $signatureDates['coordinator'] ?? null],
    ],
    [['action' => 'Recommended by:', 'name' => $signatories['dsa_chief'] ?? null, 'role' => 'Assistant CID Chief for Student Affairs/DSA Chief', 'signature' => $signatureImages['dsa_chief'] ?? null, 'signed_at' => $signatureDates['dsa_chief'] ?? null]],
]])
</div>
@endsection
