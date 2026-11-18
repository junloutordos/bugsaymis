<div class="org">Philippine Science High School System · Caraga Region Campus in Butuan City</div>
<div class="title">RESULT OF TEACHING PERFORMANCE EVALUATION BY STUDENTS</div>
<div class="rule"></div>
<table class="meta">
  <tr><td class="k">Faculty</td><td class="v">{{ $d['teacher'] }}</td><td class="k">Period</td><td class="v">{{ $d['period']['range'] ?: $d['period']['name'] }}</td></tr>
  <tr><td class="k">Subject</td><td class="v">{{ $d['subject'] }}</td><td class="k">Class</td><td class="v">Grade {{ $d['grade_level'] }} · {{ $d['respondents'] }}</td></tr>
</table>
<p class="legend">Rating scale: 5 Outstanding · 4 Very Satisfactory · 3 Satisfactory · 2 Fair · 1 Poor</p>
<table class="grid">
  <tr><th style="width:86%;">Qualities</th><th class="num" style="width:14%;">Rating</th></tr>
  @foreach ($d['sections'] as $s)
    <tr class="band"><td colspan="2">Section {{ $s['number'] }} — {{ $s['title'] }}</td></tr>
    @foreach ($s['items'] as $i)
      <tr><td>{{ $i['number'] }}. {{ $i['text'] }}</td><td class="num">{{ number_format($i['mean'] ?? 0, 2) }}</td></tr>
    @endforeach
    <tr class="avg"><td>Section {{ $s['number'] }} average</td><td class="num">{{ number_format($s['mean'] ?? 0, 2) }}</td></tr>
  @endforeach
  <tr class="total"><td>GWA</td><td class="num">{{ number_format($d['gwa'] ?? 0, 2) }}</td></tr>
</table>

@if ($d['remarks'])
  <p class="block-title">Summary of remarks</p>
  @if ($d['remarks']['positive'])<p class="remark"><b>Strengths.</b> {{ $d['remarks']['positive'] }}</p>@endif
  @if ($d['remarks']['suggestions'])<p class="remark"><b>Suggestions.</b> {{ $d['remarks']['suggestions'] }}</p>@endif
@endif

@include('teacher-evaluation.pdf.partials.release_signature', ['sigs' => array_filter([$d['release_signature'] ?? null])])

<pagebreak />
<div class="teacher-head">{{ $d['teacher'] }} — {{ $d['subject'] }}</div>
<p class="muted small" style="margin-bottom:8pt;">Grade {{ $d['grade_level'] }} · {{ $d['respondents'] }} respondents · {{ $d['period']['name'] }}</p>
@include('teacher-evaluation.pdf.partials.comments', ['comments' => $d['comments'], 'withheld' => $d['comments_withheld']])
