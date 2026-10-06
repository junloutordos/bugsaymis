<div style="font-family: Arial, Helvetica, sans-serif; font-size: 10pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:12pt;">RECORDS FILING — {{ $d['file_code'] }}</div>
  <div style="text-align:center; font-weight:bold;">Student Evaluation of Teaching Performance</div>
  <div style="text-align:center; margin-bottom:10px;">{{ $d['period']['name'] }} @if($d['period']['school_year']) — SY {{ $d['period']['school_year'] }} @endif @if($d['period']['range']) · {{ $d['period']['range'] }} @endif</div>
  <p style="margin:4px 0;">Filed on {{ $d['filed_on'] }} · Copy furnished to the Human Resource Management Unit.</p>
  <table width="100%" cellspacing="0" cellpadding="4" style="border-collapse:collapse; margin-top:8px;">
    <tr style="background:#eee;"><td style="border:1px solid #333;"><b>Teacher</b></td><td style="border:1px solid #333;"><b>Conference</b></td><td style="border:1px solid #333;"><b>Improvement plan</b></td></tr>
    @foreach ($d['rows'] as $r)
      <tr>
        <td style="border:1px solid #333;">{{ $r['teacher'] }}</td>
        <td style="border:1px solid #333;">{{ $r['conference'] ? ucfirst(str_replace('_', ' ', $r['conference']['status'])).($r['conference']['held_at'] ? ' — '.$r['conference']['held_at'] : '') : '—' }}</td>
        <td style="border:1px solid #333;">{{ $r['plan'] ? ucfirst(str_replace('_', ' ', $r['plan']['status'])) : '—' }}</td>
      </tr>
    @endforeach
  </table>
</div>
