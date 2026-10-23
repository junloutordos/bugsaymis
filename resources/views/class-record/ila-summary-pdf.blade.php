<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #000; }
    .page-body { padding: 0 14mm; }
    h1 { font-size: 11pt; text-align: center; margin: 4mm 0 0; }
    .sub { text-align: center; font-size: 10pt; margin: 1mm 0 4mm; }
    .meta { font-size: 9.5pt; margin-bottom: 1.5mm; }
    table.grid { width: 100%; border-collapse: collapse; }
    table.grid th, table.grid td { border: 1px solid #000; padding: 1.4mm 1.6mm; font-size: 8.5pt; vertical-align: middle; }
    table.grid th { text-align: left; }
    .c { text-align: center; }
    .sig { width: 33%; vertical-align: top; padding-right: 6mm; }
    .sig .cap { font-size: 9pt; margin-bottom: 1mm; }
    .sig .img { height: 11mm; }
    /* Names arrive uppercased by PersonNameFormatter; no CSS uppercase so nominal titles keep the user's case. */
    .sig .name { font-weight: bold; font-size: 9.5pt; }
    .sig .pos { font-size: 9pt; }
  </style>
</head>
<body>
<div class="page-body">
  <h1>SUMMARY OF INDEPENDENT LEARNING ACTIVITY COMPLIANCE</h1>
  <div class="sub">{{ $data['quarter_label'] }} Quarter, SY {{ $schoolYear }}</div>
  <div class="meta">Grade Level &amp; Section: {{ $data['section_label'] }}</div>

  <table class="grid">
    <tr>
      <th width="4%">No.</th>
      <th>Name of Student</th>
      @foreach($data['subjects'] as $subject)
        <th class="c">{{ $subject['name'] }}</th>
      @endforeach
      <th class="c" width="11%">Percentage of Compliance</th>
      <th class="c" width="11%">Remarks</th>
    </tr>
    @foreach($data['rows'] as $row)
      <tr>
        <td>{{ $row['no'] }}.</td>
        <td>{{ $row['name'] }}</td>
        @foreach($row['cells'] as $cell)
          <td class="c">{{ $cell ? $cell[0].'/'.$cell[1] : '—' }}</td>
        @endforeach
        <td class="c">{{ $row['percentage'] !== null ? rtrim(rtrim(number_format($row['percentage'], 1), '0'), '.').'%' : '—' }}</td>
        <td class="c">{{ $row['remark'] ?? '—' }}</td>
      </tr>
    @endforeach
  </table>

  <table style="width:100%; margin-top:8mm;">
    <tr>
      <td class="sig"><div class="cap">Prepared by:</div>
        <div class="img">@if($prepared['uri'])<img src="{{ $prepared['uri'] }}" style="height:11mm;">@endif</div>
        <div class="name">{{ $prepared['name'] }}</div><div class="pos">{{ $prepared['position'] }}</div></td>
      <td class="sig"><div class="cap">Noted by:</div>
        <div class="img">@if($cid['uri'])<img src="{{ $cid['uri'] }}" style="height:11mm;">@endif</div>
        <div class="name">{{ $cid['name'] }}</div><div class="pos">{{ $cid['position'] }}</div></td>
      <td class="sig"><div class="cap">&nbsp;</div>
        <div class="img">@if($director['uri'])<img src="{{ $director['uri'] }}" style="height:11mm;">@endif</div>
        <div class="name">{{ $director['name'] }}</div><div class="pos">{{ $director['position'] }}</div></td>
    </tr>
  </table>
</div>
</body>
</html>
