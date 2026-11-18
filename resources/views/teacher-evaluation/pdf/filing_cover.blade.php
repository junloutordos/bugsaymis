<div class="org">Philippine Science High School System · Caraga Region Campus in Butuan City</div>
<div class="title">RECORDS FILING — {{ $d['file_code'] }}</div>
<div class="subtitle">Student Evaluation of Teaching Performance · {{ $d['period']['name'] }}@if($d['period']['school_year']) · SY {{ $d['period']['school_year'] }}@endif @if($d['period']['range']) · {{ $d['period']['range'] }}@endif</div>
<p class="muted small" style="margin-bottom:8pt;">Filed on {{ $d['filed_on'] }} · Copy furnished to the Human Resource Management Unit.</p>
<table class="grid">
  <tr><th style="width:34%;">Teacher</th><th style="width:36%;">Conference</th><th style="width:30%;">Improvement plan</th></tr>
  @foreach ($d['rows'] as $r)
    <tr>
      <td>{{ $r['teacher'] }}</td>
      <td>{{ $r['conference'] ? ucfirst(str_replace('_', ' ', $r['conference']['status'])).($r['conference']['held_at'] ? ' — '.$r['conference']['held_at'] : '') : '—' }}</td>
      <td>{{ $r['plan'] ? ucfirst(str_replace('_', ' ', $r['plan']['status'])) : '—' }}</td>
    </tr>
  @endforeach
</table>
@include('teacher-evaluation.pdf.partials.release_signature', ['sigs' => $d['release_signatures'] ?? []])
