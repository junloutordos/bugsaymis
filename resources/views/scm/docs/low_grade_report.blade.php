@php($g = fn ($v) => $v === null ? '—' : number_format($v, 3))
@forelse ($doc['entries'] as $e)
  @if (! $loop->first)
    <pagebreak />
    @include('scm._header', ['title' => \App\Services\SCM\ScmDocuments::TITLES['low_grade_report']])
  @endif
  <table class="grid">
    <tr><th class="l" width="16%">Name</th><td width="34%">{{ $e['name'] }}</td><th class="l" width="16%">Subject</th><td>{{ $e['subject'] }}</td></tr>
    <tr><th class="l">Present grade</th><td>{{ $g($e['present_grade']) }}</td><th class="l">Previous grade</th><td>{{ $g($e['previous_grade']) }}</td></tr>
  </table>
  @if ($e['breakdown'])
    <table class="grid">
      <thead><tr><th class="l">Grade breakdown</th><th class="r" width="18%">Score</th><th class="r" width="18%">Weighted</th></tr></thead>
      <tbody>@foreach ($e['breakdown'] as $b)<tr><td>{{ $b['label'] }}</td><td class="r">{{ $b['score'] }}</td><td class="r">{{ number_format($b['weighted'], 4) }}</td></tr>@endforeach</tbody>
    </table>
  @endif
  <div class="box"><b>Observable signs — academic</b><br>{!! nl2br(e($e['observable']['academic'])) !!}</div>
  <div class="box"><b>Observable signs — behavioral</b><br>{!! nl2br(e($e['observable']['behavioral'])) !!}</div>
  <div class="box"><b>Observable signs — attendance</b><br>{!! nl2br(e($e['observable']['attendance'])) !!}</div>
  <div class="box"><b>Underlying reasons as expressed by the student</b><br>{!! nl2br(e($e['reasons'])) !!}</div>
  <table class="grid">
    <thead><tr><th colspan="5" class="c">Actions taken within the quarter when the low grade was incurred</th></tr>
      <tr><th>Student</th><th>Subject teacher</th><th>Adviser</th><th>Life coach designate</th><th>Dorm manager</th></tr></thead>
    <tbody><tr>
      @foreach (['student', 'teacher', 'adviser', 'life_coach', 'dorm_manager'] as $who)<td width="20%">{!! nl2br(e($e['actions'][$who])) !!}</td>@endforeach
    </tr></tbody>
  </table>
  <table class="sig"><tr>
    @foreach (['Subject Teacher', 'Adviser', 'Life Coach', 'Dorm Manager'] as $role)<td width="25%"><div style="height:9mm;font-size:1pt;">&nbsp;</div><div class="sigline">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</div><div class="sigrole">{{ $role }}</div></td>@endforeach
  </tr></table>
@empty
  <p class="c" style="margin-top:8mm;">NONE</p>
@endforelse
