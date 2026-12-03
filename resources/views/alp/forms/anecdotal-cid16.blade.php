<style>
    body { font-family: Calibri, Arial, sans-serif; color: #000; font-size: 10.5pt; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: bottom; padding: 1mm 0; }
    .center { text-align: center; }
    .fill { border-bottom: 1px solid #000; }
    .body { margin-top: 7mm; min-height: 110mm; line-height: 1.5; text-align: justify; }
    .line { border-top: 1px solid #000; padding-top: 1mm; }
    .sig { height: 14mm; text-align: center; }
    .sig img { max-height: 14mm; max-width: 55mm; }
</style>
<div class="center"><strong>PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM<br>CAMPUS: <u>CARAGA REGION CAMPUS</u></strong></div>
<div class="center" style="margin: 4mm 0 5mm"><strong>ANECDOTAL REPORT<br>S.Y. <u>{{ $report->cycle->schoolYear->name }}</u></strong></div>
<table>
    <tr><td style="width:27%"><strong>Name of Student:</strong></td><td class="fill" style="width:38%">{{ $report->membership->student?->full_name }}</td><td style="width:5%"></td><td style="width:15%"><strong>Quarter:</strong></td><td class="fill">{{ $report->quarter }}</td></tr>
    <tr><td><strong>Name of Science Specialist:</strong></td><td class="fill">{{ $report->cycle->adviser?->name }}</td><td></td><td><strong>Subject Taught:</strong></td><td class="fill">{{ $report->cycle->program->name }}</td></tr>
</table>

<div class="body">{!! nl2br(e($report->narrative)) !!}</div>

<table style="margin-top: 8mm">
    <tr>
        <td class="sig" style="width:45%">@if($adviserImage)<img src="{{ $adviserImage }}" alt="">@endif<br><strong>{{ mb_strtoupper((string) $report->cycle->adviser?->name) }}</strong></td>
        <td style="width:10%"></td>
        <td class="sig">@if($report->parent_signed_at)<strong>{{ $report->parent_name }}</strong><br><span style="font-size:8pt">{{ $report->parent_relationship }} · signed electronically {{ $report->parent_signed_at->format('M j, Y g:i A') }}</span>@endif</td>
    </tr>
    <tr>
        <td class="line"><strong>Signature of Subject Teacher/Adviser</strong>@if($report->adviser_signed_at)<br><span style="font-size:8pt">Signed {{ $report->adviser_signed_at->format('M j, Y') }}</span>@endif</td>
        <td></td>
        <td class="line"><strong>Signature of Parent/Student over Printed Name</strong></td>
    </tr>
</table>

<table style="margin-top: 8mm">
    <tr>
        <td style="width:45%; vertical-align:top">
            <strong>Noted by:</strong>
            <div class="sig">@if($cidImage)<img src="{{ $cidImage }}" alt="">@else&nbsp;@endif<br><strong>{{ mb_strtoupper((string) $cidName) }}</strong></div>
            <table><tr><td class="line center">CID Chief @if($report->noted_at)<br><span style="font-size:8pt">Signed {{ $report->noted_at->format('M j, Y') }}</span>@endif</td></tr></table>
        </td>
        <td style="width:10%"></td>
        <td style="vertical-align:top">@if($report->cid_remarks)<strong>Remarks:</strong><br>{!! nl2br(e($report->cid_remarks)) !!}@endif</td>
    </tr>
</table>
<p style="margin-top: 10mm; font-size: 8pt"><strong>PSHS-00-F-CID-16-Ver02-Rev0-02/01/20</strong></p>
