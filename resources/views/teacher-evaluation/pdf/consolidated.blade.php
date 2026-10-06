<div style="font-family: Arial, Helvetica, sans-serif; font-size: 7.5pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:10pt;">CONSOLIDATED SUMMARY REPORT</div>
  <div style="text-align:center; font-weight:bold;">{{ $d['period']['name'] }} @if($d['period']['school_year']) — SY {{ $d['period']['school_year'] }} @endif</div>
  <div style="text-align:center; margin-bottom:6px;">As of {{ now()->format('F j, Y') }}</div>
  <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;">
    <tr style="background:#eee;">
      <td style="border:1px solid #333;" align="center"><b>Name of Teacher</b></td>
      <td style="border:1px solid #333;" align="center"><b>Grade</b></td>
      <td style="border:1px solid #333;" align="center"><b>Subject</b></td>
      @foreach ($d['sections'] as $s)<td style="border:1px solid #333;" align="center" width="38"><b>Sec {{ $s['number'] }}</b></td>@endforeach
      <td style="border:1px solid #333;" align="center" width="42"><b>GWA</b></td>
      <td style="border:1px solid #333;" align="center"><b>Positive Remarks</b></td>
      <td style="border:1px solid #333;" align="center"><b>Suggestion to improve teaching</b></td>
    </tr>
    @foreach ($d['units'] as $u)
      <tr><td colspan="{{ 6 + count($d['sections']) }}" style="border:1px solid #333; background:#f6e9e9;"><b>{{ strtoupper($u['name']) }}</b></td></tr>
      @foreach ($u['rows'] as $r)
        <tr>
          <td style="border:1px solid #333;">{{ $r['teacher'] }}</td>
          <td style="border:1px solid #333;" align="center">{{ $r['grade_level'] }}</td>
          <td style="border:1px solid #333;">{{ $r['subject'] }}</td>
          @foreach ($r['sections'] as $m)<td style="border:1px solid #333;" align="center">{{ $m === null ? '—' : number_format($m, 2) }}</td>@endforeach
          <td style="border:1px solid #333; @if($r['low']) background:#fbdcdc; @endif" align="center"><b>{{ number_format($r['gwa'] ?? 0, 2) }}</b></td>
          <td style="border:1px solid #333;">{{ $r['positive'] }}</td>
          <td style="border:1px solid #333;">{{ $r['suggestions'] }}</td>
        </tr>
      @endforeach
    @endforeach
  </table>
  <p style="margin-top:6px; color:#555;">Shaded GWA: below {{ number_format(config('teacher_evaluation.low_rating_threshold'), 2) }}.</p>
</div>
