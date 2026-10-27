<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    div.L { padding: 0 12mm; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #0f2a43; }
    .title { text-align: center; font-size: 12.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4pt; color: #0b2545; margin: 1mm 0 0.8mm; }
    .rule { width: 18mm; height: 0.6mm; background-color: #1f4e79; margin: 1.2mm auto 1.6mm; }
    .sub { text-align: center; font-size: 8.5pt; color: #3d5266; }
    table.grid { width: 100%; border-collapse: collapse; margin-top: 2mm; }
    table.grid th, table.grid td { border: 0.3pt solid #93a6bb; padding: 0.35mm 1.2mm; font-size: 7.5pt; text-align: center; vertical-align: middle; }
    table.grid th { background-color: #dfe8f1; color: #0b2545; font-weight: bold; font-size: 7pt; }
    table.grid td.lvl { text-align: left; font-weight: bold; }
    table.grid td.sx { color: #3d5266; }
    table.grid tr.first td { border-top: 0.8pt solid #93a6bb; }
    table.grid tr.sub td { font-weight: bold; background-color: #f3f6fa; }
    table.grid tr.total td { background-color: #eaf0f6; }
    table.grid tr.total.first td { border-top: 0.8pt solid #1f4e79; }
    .note { font-size: 7pt; color: #52657a; margin-top: 2mm; }
    .warn { font-size: 7.5pt; color: #8a5a00; margin-top: 2mm; }
    .tent { text-align: center; font-size: 8.5pt; font-weight: bold; color: #8a5a00; letter-spacing: 0.6pt; margin-top: 1mm; }
    table.sig { width: 100%; margin-top: 1mm; page-break-inside: avoid; }
    table.sig td { vertical-align: top; width: 50%; padding: 0 3mm 3mm 0; }
    .siglbl { font-size: 7.5pt; font-weight: bold; color: #1f4e79; text-transform: uppercase; letter-spacing: 0.3pt; }
    .signame { font-weight: bold; font-size: 8pt; color: #0b2545; }
    .sigrole { font-size: 7.5pt; color: #52657a; }
  </style>
</head>
<body>
@php
  $cols = [
    'students' => 'Number of Students', 'directors_list' => 'Students in the Director\'s List', 'good_standing' => 'In Good Standing',
    'substandard_gwa' => 'Students with Substandard GWA', 'substandard_smct' => 'Students with Substandard SMCT Average Lower Than 2.25',
    'low_grade' => 'Students with Low Grade', 'best' => 'Highest GWA', 'worst' => 'Lowest GWA',
    'problems' => 'Students with Academic and Behavioral Problems and Sanctions',
  ];
  $cell = fn ($v, $k) => $v === null ? '—' : (in_array($k, ['best', 'worst'], true) ? number_format($v, 2) : $v);
@endphp
<div class="L">
  <div class="title">Summary Report for the {{ $r['ordinal'] }} Scholarship Committee Meeting</div>
  <div class="rule"></div>
  <div class="sub">{{ $r['ordinal'] }} Quarter, Academic Year {{ $r['school_year']['name'] }}</div>
  @if ($r['tentative'])<div class="tent">TENTATIVE — subject to change as the advisers' packets are finalized</div>@endif

  <table class="grid">
    <thead>
      <tr><th style="width:9%;">Grade Level</th><th style="width:5%;">Sex</th>@foreach ($cols as $label)<th>{{ $label }}</th>@endforeach</tr>
    </thead>
    <tbody>
      @foreach ([...$r['rows'], ['level' => null] + $r['total']] as $row)
        @foreach ([['M', $row['male']], ['F', $row['female']], ['Total', $row]] as $i => [$sexLabel, $src])
          <tr class="{{ $sexLabel === 'Total' ? 'sub' : '' }}{{ $i === 0 ? ' first' : '' }}{{ $row['level'] === null ? ' total' : '' }}">
            @if ($i === 0)<td class="lvl" rowspan="3">{{ $row['level'] === null ? 'TOTAL' : 'Grade '.$row['level'] }}</td>@endif
            <td class="sx">{{ $sexLabel }}</td>
            @foreach (array_keys($cols) as $k)<td>{{ $cell($src[$k], $k) }}</td>@endforeach
          </tr>
        @endforeach
      @endforeach
    </tbody>
  </table>
  <div class="note">Highest GWA is the best (lowest) general weighted average and Lowest GWA the weakest (highest) among the counted students, within each row; grades are truncated to two decimals. M = male, F = female.</div>
  @if ($r['tentative'])
    <div class="warn">{{ $r['total']['sections_final'] }} of {{ $r['total']['sections'] }} sections final (submitted or later){{ $r['total']['sections_draft'] ? ', '.$r['total']['sections_draft'].' counted from drafts' : '' }}.
      @if (! $r['complete'])Not counted: {{ collect($r['coverage'])->where('counted', false)->map(fn ($c) => 'G'.$c['level'].' '.$c['section'])->implode(', ') }}.@endif</div>
  @endif

  @php($sg = $r['signatories'])
  <table class="sig">
    <tr>
      <td><div class="siglbl">Prepared by:</div>
        @if (! empty($sg['prepared'][0]))<br><br><div class="signame">{{ $sg['prepared'][0]['name'] }}</div><div class="sigrole">{{ $sg['prepared'][0]['title'] }}</div>@endif</td>
      <td><div class="siglbl">&nbsp;</div>
        @if (! empty($sg['prepared'][1]))<br><br><div class="signame">{{ $sg['prepared'][1]['name'] }}</div><div class="sigrole">{{ $sg['prepared'][1]['title'] }}</div>@endif</td>
    </tr>
    <tr>
      <td><div class="siglbl">Verified and checked by:</div>
        @if (! empty($sg['verified'][0]))<br><br><div class="signame">{{ $sg['verified'][0]['name'] }}</div><div class="sigrole">{{ $sg['verified'][0]['title'] }}</div>@endif</td>
      <td><div class="siglbl">Noted by:</div>
        @if (! empty($sg['noted'][0]))<br><br><div class="signame">{{ $sg['noted'][0]['name'] }}</div><div class="sigrole">{{ $sg['noted'][0]['title'] }}</div>@endif</td>
    </tr>
  </table>
</div>
</body>
</html>
