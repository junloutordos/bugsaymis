<div style="font-family: Arial, Helvetica, sans-serif; font-size: 10pt; color: #111;">
  <div style="font-weight:bold; font-size:11pt;">SUMMARY RESULT OF TEACHER’S PERFORMANCE RATING SCALE</div>
  <p style="margin:4px 0;"><b>RATING PERIOD:</b> {{ $d['period']['name'] }} @if($d['period']['range']) ({{ $d['period']['range'] }}) @endif</p>
  <p style="margin:4px 0;"><b>TEACHER:</b> {{ $d['teacher'] }}</p>
  <p style="margin:4px 0 10px 0;"><b>SUBJECTS HANDLED:</b> {{ collect($d['rows'])->map(fn ($r) => $r['subject'])->implode(', ') }}</p>
  @foreach ($d['rows'] as $r)
    <table width="100%" cellspacing="0" cellpadding="5" style="border-collapse:collapse; margin-bottom:8px;">
      <tr><td colspan="2" style="border-bottom:2px solid #333;"><b>{{ $r['subject'] }}</b> (Grade {{ $r['grade_level'] }}, {{ $r['respondents'] }} respondents)</td></tr>
      <tr><td style="border:1px solid #333; background:#f3f3f3;" align="right"><b>MEAN TOTAL</b></td><td width="120" style="border:1px solid #333; background:#f3f3f3;" align="center"><b>{{ number_format($r['gwa'] ?? 0, 2) }}</b></td></tr>
    </table>
  @endforeach
  <table width="100%" cellspacing="0" cellpadding="6" style="border-collapse:collapse; margin-top:14px;">
    <tr><td style="border:2px solid #333; background:#f3f3f3;" align="center"><b>OVERALL MEAN</b></td><td width="120" style="border:2px solid #333; background:#f3f3f3;" align="center"><b>{{ number_format($d['overall'] ?? 0, 2) }}</b></td></tr>
  </table>
  @foreach ($d['remarks'] as $m)
    <p style="margin:12px 0 2px 0;"><b>{{ $m['subject'] }} — remarks</b></p>
    @if ($m['positive'])<p style="margin:0 0 3px 0;"><b>Strengths:</b> {{ $m['positive'] }}</p>@endif
    @if ($m['suggestions'])<p style="margin:0;"><b>Suggestions:</b> {{ $m['suggestions'] }}</p>@endif
  @endforeach
</div>
