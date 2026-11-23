@php($g = fn ($v) => $v === null ? '—' : \App\Services\SCM\ScmDocumentTables::gradeText($v))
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
      <tbody>@foreach ($e['breakdown'] as $b)<tr><td>{{ $b['label'] }}</td><td class="r">{{ $b['score'] }}</td><td class="r">{{ \App\Services\SCM\ScmDocumentTables::gradeText($b['weighted']) }}</td></tr>@endforeach</tbody>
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
  @php($teacherSigs = collect($e['teachers'] ?? [])->map(fn ($t) => ['name' => $t['name'], 'sig' => $signed[\App\Services\SCM\ScmSigningService::teacherKey((int) $t['id'])] ?? null]))
  @php($adviserSig = $signed['adviser'] ?? null)
  <table class="sig"><tr>
    <td width="25%">
      {{-- Subject teacher(s): the drawn signature once they have signed the packet, else the name over a blank line. --}}
      @forelse ($teacherSigs as $t)
        <div style="height:11mm;">@if ($t['sig'])@include('partials.signature.signed-image', ['image' => $t['sig']['image'], 'signedAt' => $t['sig']['signed_at'], 'signed' => true, 'center' => true, 'imgHeight' => '9mm', 'imgWidth' => '26mm', 'boxHeight' => '11mm'])@else&nbsp;@endif</div>
        <div class="signame">{{ $t['sig']['name'] ?? $t['name'] }}</div>
      @empty
        <br><br><br><br><div class="signame">&nbsp;</div>
      @endforelse
      <div class="sigrole">Subject Teacher</div>
    </td>
    <td width="25%">
      <div style="height:11mm;">@if ($adviserSig)@include('partials.signature.signed-image', ['image' => $adviserSig['image'], 'signedAt' => $adviserSig['signed_at'], 'signed' => true, 'center' => true, 'imgHeight' => '9mm', 'imgWidth' => '26mm', 'boxHeight' => '11mm'])@else&nbsp;@endif</div>
      @php($adviserShown = $adviserSig['name'] ?? $adviserName)
      <div class="signame">@if ($adviserShown !== ''){{ $adviserShown }}@else&nbsp;@endif</div>
      <div class="sigrole">Adviser</div>
    </td>
    @foreach (['Life Coach', 'Dorm Manager'] as $role)<td width="25%"><br><br><br><br><div class="signame">&nbsp;</div><div class="sigrole">{{ $role }}</div></td>@endforeach
  </tr></table>
@empty
  <p class="c" style="margin-top:8mm;">NONE</p>
@endforelse
