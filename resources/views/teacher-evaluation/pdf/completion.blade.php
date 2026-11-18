<div class="org">Philippine Science High School System · Caraga Region Campus in Butuan City</div>
<div class="title">TEACHER EVALUATION — COMPLETION REPORT</div>
<div class="subtitle">{{ $d['period']['name'] }}@if($d['period']['range']) · {{ $d['period']['range'] }}@endif</div>
<table class="grid" style="margin-bottom:10pt;">
  <tr><th style="width:50%;">Grade level</th><th class="num" style="width:25%;">Done</th><th class="num" style="width:25%;">Total</th></tr>
  @foreach ($d['overview']['by_grade'] as $g)
    <tr><td>Grade {{ $g['grade_level'] }}</td><td class="num">{{ $g['done'] }}</td><td class="num">{{ $g['total'] }}</td></tr>
  @endforeach
</table>
<table class="grid">
  <tr>
    <th style="width:26%;">Teacher</th><th style="width:24%;">Subject</th><th style="width:16%;">Section</th>
    <th class="num" style="width:9%;">Submitted</th><th class="num" style="width:9%;">Excused</th><th class="num" style="width:8%;">Pending</th><th class="num" style="width:8%;">Total</th>
  </tr>
  @foreach ($d['matrix'] as $r)
    <tr>
      <td>{{ $r['teacher'] }}</td><td>{{ $r['subject'] }}</td><td>G{{ $r['grade_level'] }} {{ $r['section'] }}</td>
      <td class="num">{{ $r['submitted'] }}</td><td class="num">{{ $r['excused'] }}</td>
      <td class="num {{ $r['pending'] > 0 ? 'warn' : '' }}">{{ $r['pending'] }}</td><td class="num">{{ $r['total'] }}</td>
    </tr>
  @endforeach
</table>
