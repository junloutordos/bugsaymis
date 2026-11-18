@php
    $n = count($d['sections']);
    $fixed = 16 + 4 + 14 + 5 + 4.5 * $n;
    $remarkW = round((100 - $fixed) / 2, 1);
    $cols = 6 + $n;
@endphp
<div class="org">Philippine Science High School System · Caraga Region Campus in Butuan City</div>
<div class="title">CONSOLIDATED SUMMARY REPORT</div>
<div class="subtitle">{{ $d['period']['name'] }}@if($d['period']['school_year']) · SY {{ $d['period']['school_year'] }}@endif · As of {{ now()->format('F j, Y') }}</div>
<table class="grid">
  <tr>
    <th style="width:16%;">Teacher</th>
    <th class="num" style="width:4%;">Gr.</th>
    <th style="width:14%;">Subject</th>
    @foreach ($d['sections'] as $s)<th class="num" style="width:4.5%;">S{{ $s['number'] }}</th>@endforeach
    <th class="num" style="width:5%;">GWA</th>
    <th style="width:{{ $remarkW }}%;">Positive remarks</th>
    <th style="width:{{ $remarkW }}%;">Suggestions to improve teaching</th>
  </tr>
  @foreach ($d['units'] as $u)
    <tr class="band"><td colspan="{{ $cols }}">{{ strtoupper($u['name']) }}</td></tr>
    @foreach ($u['rows'] as $r)
      <tr>
        <td>{{ $r['teacher'] }}</td>
        <td class="num">{{ $r['grade_level'] }}</td>
        <td>{{ $r['subject'] }}</td>
        @foreach ($r['sections'] as $m)<td class="num">{{ $m === null ? '—' : number_format($m, 2) }}</td>@endforeach
        <td class="num {{ $r['low'] ? 'low' : '' }}"><b>{{ number_format($r['gwa'] ?? 0, 2) }}</b></td>
        <td class="small">{{ $r['positive'] ?: '—' }}</td>
        <td class="small">{{ $r['suggestions'] ?: '—' }}</td>
      </tr>
    @endforeach
  @endforeach
</table>
<p class="note">Shaded GWA: below {{ number_format(config('teacher_evaluation.low_rating_threshold'), 2) }}. S1–S{{ $n }} are the rating sections of the CID-17 form.</p>

@if (! empty($d['annex']))
  <pagebreak />
  <div class="title">ANNEX — STUDENT COMMENTS</div>
  <div class="subtitle">{{ $d['period']['name'] }}@if($d['period']['school_year']) · SY {{ $d['period']['school_year'] }}@endif · anonymous, in random order</div>
  @foreach ($d['annex'] as $u)
    <table class="grid" style="margin-top:8pt;"><tr class="band"><td>{{ strtoupper($u['name']) }}</td></tr></table>
    @foreach ($u['rows'] as $r)
      <div style="margin-top:8pt;">
        <div class="teacher-head">{{ $r['teacher'] }} — {{ $r['subject'] }}</div>
        <p class="muted small" style="margin-bottom:5pt;">Grade {{ $r['grade_level'] }} · {{ $r['respondents'] }} respondents</p>
        @include('teacher-evaluation.pdf.partials.comments', ['comments' => $r['comments'], 'withheld' => $r['withheld']])
      </div>
    @endforeach
  @endforeach
@endif
