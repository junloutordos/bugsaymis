<div style="font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:10pt;">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
  <div style="text-align:center;">CAMPUS: CARAGA REGION IN BUTUAN CITY</div>
  <div style="text-align:center; font-weight:bold; margin:6px 0;">RESULT OF TEACHING PERFORMANCE EVALUATION BY STUDENTS</div>
  <table width="100%" cellspacing="0" cellpadding="3" style="border:1px solid #333; border-collapse:collapse;">
    <tr><td style="border:1px solid #333;">Name of Faculty: <b>{{ $d['teacher'] }}</b></td><td style="border:1px solid #333;">Date: {{ $d['period']['range'] }}</td></tr>
    <tr><td style="border:1px solid #333;">Subject: <b>{{ $d['subject'] }}</b></td><td style="border:1px solid #333;">Grade Level: {{ $d['grade_level'] }} &nbsp; Respondents: {{ $d['respondents'] }}</td></tr>
  </table>
  <p style="margin:6px 0 2px 0;">Rating scale: 5 — Outstanding · 4 — Very Satisfactory · 3 — Satisfactory · 2 — Fair · 1 — Poor</p>
  <table width="100%" cellspacing="0" cellpadding="3" style="border:1px solid #333; border-collapse:collapse;">
    <tr style="background:#eee;"><td style="border:1px solid #333;"><b>QUALITIES</b></td><td width="70" align="center" style="border:1px solid #333;"><b>RATING</b></td></tr>
    @foreach ($d['sections'] as $s)
      <tr><td colspan="2" align="center" style="border:1px solid #333;"><b>Section {{ $s['number'] }}</b><br><b>{{ $s['title'] }}</b></td></tr>
      @foreach ($s['items'] as $i)
        <tr><td style="border:1px solid #333;">{{ $i['number'] }}. {{ $i['text'] }}</td><td align="center" style="border:1px solid #333;">{{ number_format($i['mean'] ?? 0, 2) }}</td></tr>
      @endforeach
      <tr><td align="right" style="border:1px solid #333;"><i>Section {{ $s['number'] }} Average:</i></td><td align="center" style="border:1px solid #333;"><i>{{ number_format($s['mean'] ?? 0, 2) }}</i></td></tr>
    @endforeach
    <tr><td align="right" style="border:1px solid #333;"><b>GWA:</b></td><td align="center" style="border:1px solid #333;"><b>{{ number_format($d['gwa'] ?? 0, 2) }}</b></td></tr>
  </table>

  @if ($d['remarks'])
    <p style="margin:10px 0 2px 0;"><b>Summary of remarks</b></p>
    @if ($d['remarks']['positive'])<p style="margin:0 0 4px 0;"><b>Strengths:</b> {{ $d['remarks']['positive'] }}</p>@endif
    @if ($d['remarks']['suggestions'])<p style="margin:0;"><b>Suggestions:</b> {{ $d['remarks']['suggestions'] }}</p>@endif
  @endif

  <pagebreak />
  <p style="margin:0 0 4px 0;"><b>Identify the strong points of the teacher:</b></p>
  @if ($d['comments_withheld'])
    <p style="color:#555;">Individual comments are not shown because fewer than {{ config('teacher_evaluation.min_respondents_for_comments') }} students evaluated this subject.</p>
  @else
    @forelse ($d['comments']['strengths'] as $c)<div style="border-bottom:1px solid #ddd; padding:2px 0;">{{ $c }}</div>@empty<p>—</p>@endforelse
    <p style="margin:12px 0 4px 0;"><b>What suggestions can you make to improve the teaching of the course?</b></p>
    @forelse ($d['comments']['suggestions'] as $c)<div style="border-bottom:1px solid #ddd; padding:2px 0;">{{ $c }}</div>@empty<p>—</p>@endforelse
  @endif
</div>
