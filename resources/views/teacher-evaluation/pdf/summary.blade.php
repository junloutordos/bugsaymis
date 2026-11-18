<div class="org">Philippine Science High School System · Caraga Region Campus in Butuan City</div>
<div class="title">SUMMARY RESULT OF TEACHER’S PERFORMANCE RATING SCALE</div>
<div class="rule"></div>
<table class="meta">
  <tr><td class="k">Teacher</td><td class="v">{{ $d['teacher'] }}</td><td class="k">Rating period</td><td class="v">{{ $d['period']['name'] }}@if($d['period']['range']) ({{ $d['period']['range'] }})@endif</td></tr>
  <tr><td class="k">Subjects</td><td class="v" colspan="3">{{ collect($d['rows'])->map(fn ($r) => $r['subject'])->implode(', ') }}</td></tr>
</table>
<table class="grid">
  <tr><th style="width:54%;">Subject</th><th class="num" style="width:14%;">Grade</th><th class="num" style="width:16%;">Respondents</th><th class="num" style="width:16%;">Mean</th></tr>
  @foreach ($d['rows'] as $r)
    <tr><td>{{ $r['subject'] }}</td><td class="num">{{ $r['grade_level'] }}</td><td class="num">{{ $r['respondents'] }}</td><td class="num"><b>{{ number_format($r['gwa'] ?? 0, 2) }}</b></td></tr>
  @endforeach
  <tr class="total"><td colspan="3">Overall mean</td><td class="num">{{ number_format($d['overall'] ?? 0, 2) }}</td></tr>
</table>
@foreach ($d['remarks'] as $m)
  <p class="block-title">{{ $m['subject'] }} — remarks</p>
  @if ($m['positive'])<p class="remark"><b>Strengths.</b> {{ $m['positive'] }}</p>@endif
  @if ($m['suggestions'])<p class="remark"><b>Suggestions.</b> {{ $m['suggestions'] }}</p>@endif
@endforeach
@include('teacher-evaluation.pdf.partials.release_signature', ['sigs' => $d['release_signatures'] ?? []])
