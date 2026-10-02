@php
  $months = $doc['months'];
  $series = $doc['series'];
  $palette = ['Perfect Attendance' => '#111827', 'Tardies' => '#6b7280', 'Cutting Class' => '#9ca3af', 'Absences' => '#d1d5db'];
  $max = max(1, ...array_values(array_map(fn ($v) => max($v ?: [0]), $series)));
  $w = 640; $h = 250; $padL = 34; $padB = 30; $padT = 12; $padR = 8;
  $plotW = $w - $padL - $padR; $plotH = $h - $padB - $padT;
  $groupW = $plotW / max(1, count($months));
  $barW = $groupW / (count($series) + 1);
  $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'">';
  $svg .= '<rect width="'.$w.'" height="'.$h.'" fill="#ffffff"/>';
  for ($i = 0; $i <= 4; $i++) {
      $val = (int) round($max * $i / 4);
      $y = $padT + $plotH - ($plotH * $i / 4);
      $svg .= '<line x1="'.$padL.'" y1="'.$y.'" x2="'.($w - $padR).'" y2="'.$y.'" stroke="#e5e7eb" stroke-width="0.6"/>';
      $svg .= '<text x="'.($padL - 4).'" y="'.($y + 3).'" font-size="8" text-anchor="end" fill="#374151">'.$val.'</text>';
  }
  foreach ($months as $mi => $label) {
      $gx = $padL + $mi * $groupW + $barW / 2;
      $si = 0;
      foreach ($series as $name => $values) {
          $v = $values[$mi] ?? 0;
          $bh = $plotH * $v / $max;
          $svg .= '<rect x="'.($gx + $si * $barW).'" y="'.($padT + $plotH - $bh).'" width="'.($barW - 1.5).'" height="'.$bh.'" fill="'.$palette[$name].'" stroke="#111827" stroke-width="0.3"/>';
          $svg .= '<text x="'.($gx + $si * $barW + ($barW - 1.5) / 2).'" y="'.($padT + $plotH - $bh - 2).'" font-size="7" text-anchor="middle" fill="#111827">'.$v.'</text>';
          $si++;
      }
      $svg .= '<text x="'.($padL + $mi * $groupW + $groupW / 2).'" y="'.($h - 12).'" font-size="9" text-anchor="middle" fill="#111827">'.e($label).'</text>';
  }
  $svg .= '<line x1="'.$padL.'" y1="'.($padT + $plotH).'" x2="'.($w - $padR).'" y2="'.($padT + $plotH).'" stroke="#111827" stroke-width="0.8"/></svg>';
@endphp
<div style="text-align:center;margin-top:4mm;"><img src="data:image/svg+xml;base64,{{ base64_encode($svg) }}" width="{{ $w }}" height="{{ $h }}"></div>
<div style="text-align:center;font-size:7.5pt;margin-top:1mm;">
  @foreach ($palette as $name => $color)
    <span style="background-color:{{ $color }};">&nbsp;&nbsp;&nbsp;&nbsp;</span> {{ $name }} &nbsp;&nbsp;
  @endforeach
</div>
@include('scm._tables', ['tables' => $tables['attendance_graph']])
