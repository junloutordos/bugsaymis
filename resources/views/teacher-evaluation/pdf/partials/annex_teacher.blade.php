<div style="margin-top:8pt;">
  <div class="teacher-head">{{ $r['teacher'] }} — {{ $r['subject'] }}</div>
  <p class="muted small" style="margin-bottom:5pt;">Grade {{ $r['grade_level'] }} · {{ $r['respondents'] }} respondents</p>
  @include('teacher-evaluation.pdf.partials.comments', ['comments' => $r['comments'], 'withheld' => $r['withheld']])
</div>
