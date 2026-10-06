<div style="font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:10pt;">TEACHER EVALUATION — COMPLETION REPORT</div>
  <div style="text-align:center; margin-bottom:8px;">{{ $d['period']['name'] }} @if($d['period']['range']) · {{ $d['period']['range'] }} @endif</div>
  <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse; margin-bottom:10px;">
    <tr style="background:#eee;"><td style="border:1px solid #333;"><b>Grade level</b></td><td style="border:1px solid #333;" align="center"><b>Done</b></td><td style="border:1px solid #333;" align="center"><b>Total</b></td></tr>
    @foreach ($d['overview']['by_grade'] as $g)
      <tr><td style="border:1px solid #333;">Grade {{ $g['grade_level'] }}</td><td style="border:1px solid #333;" align="center">{{ $g['done'] }}</td><td style="border:1px solid #333;" align="center">{{ $g['total'] }}</td></tr>
    @endforeach
  </table>
  <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;">
    <tr style="background:#eee;">
      <td style="border:1px solid #333;"><b>Teacher</b></td><td style="border:1px solid #333;"><b>Subject</b></td><td style="border:1px solid #333;"><b>Section</b></td>
      <td style="border:1px solid #333;" align="center"><b>Submitted</b></td><td style="border:1px solid #333;" align="center"><b>Excused</b></td><td style="border:1px solid #333;" align="center"><b>Pending</b></td><td style="border:1px solid #333;" align="center"><b>Total</b></td>
    </tr>
    @foreach ($d['matrix'] as $r)
      <tr>
        <td style="border:1px solid #333;">{{ $r['teacher'] }}</td><td style="border:1px solid #333;">{{ $r['subject'] }}</td><td style="border:1px solid #333;">G{{ $r['grade_level'] }} {{ $r['section'] }}</td>
        <td style="border:1px solid #333;" align="center">{{ $r['submitted'] }}</td><td style="border:1px solid #333;" align="center">{{ $r['excused'] }}</td>
        <td style="border:1px solid #333; @if($r['pending'] > 0) background:#fdf2d6; @endif" align="center">{{ $r['pending'] }}</td><td style="border:1px solid #333;" align="center">{{ $r['total'] }}</td>
      </tr>
    @endforeach
  </table>
</div>
