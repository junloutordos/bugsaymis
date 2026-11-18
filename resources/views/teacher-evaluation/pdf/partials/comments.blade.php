{{-- Individual student comments, anonymous. $comments = ['strengths'=>[], 'suggestions'=>[]]; $withheld => show the small-class notice. --}}
@if ($withheld)
  <p class="note">Individual comments are not shown because fewer than {{ config('teacher_evaluation.min_respondents_for_comments') }} students evaluated this subject.</p>
@else
  <p class="q">Strong points of the teacher</p>
  @forelse ($comments['strengths'] as $c)<div class="comment">{{ $c }}</div>@empty<p class="muted small" style="margin-bottom:6pt;">No comments.</p>@endforelse
  <p class="q" style="margin-top:10pt;">Suggestions to improve the teaching of the course</p>
  @forelse ($comments['suggestions'] as $c)<div class="comment">{{ $c }}</div>@empty<p class="muted small">No comments.</p>@endforelse
@endif
