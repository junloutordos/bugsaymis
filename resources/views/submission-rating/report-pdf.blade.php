<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #000; }
    .page-body { padding: 0 14mm; }
    h1 { font-size: 12pt; text-align: center; margin: 4mm 0 3mm; letter-spacing: 0.3px; }
    .meta { font-size: 9.5pt; margin-bottom: 1mm; }
    .meta b { display: inline-block; width: 32mm; }
    table.grid { width: 100%; border-collapse: collapse; margin-top: 3mm; }
    table.grid th, table.grid td { border: 1px solid #000; padding: 1.4mm 1.6mm; font-size: 8.5pt; vertical-align: middle; }
    table.grid th { text-align: center; background: #f1f5f9; }
    .c { text-align: center; }
    .note { font-size: 8pt; margin-top: 2mm; color: #334155; }
    .draft { text-align: center; color: #b45309; font-size: 9pt; margin-top: 2mm; }
    .sig { width: 33%; vertical-align: top; padding-right: 6mm; }
    .sig .cap { font-size: 9pt; margin-bottom: 1mm; }
    .sig .img { height: 11mm; }
    .sig .name { font-weight: bold; font-size: 9.5pt; }
    .sig .pos { font-size: 9pt; }
  </style>
</head>
<body>
@foreach($sheets as $i => $sheet)
  @php($data = $sheet['data'])
  @if($i > 0)<pagebreak />@endif
  <div class="page-body">
    <h1>SUBMISSION RATING REPORT</h1>
    <div class="meta"><b>DOCUMENT:</b> {{ $data['document_type'] }}@if($data['quarter']) (Q{{ $data['quarter'] }})@endif</div>
    <div class="meta"><b>DATE:</b> {{ $sheet['date'] }}</div>
    <div class="meta"><b>Academic Unit:</b> {{ $data['unit_name'] }}</div>
    <div class="meta"><b>School Year:</b> {{ $data['school_year'] }}</div>

    <table class="grid">
      <tr>
        <th rowspan="2">Name of Personnel</th>
        <th rowspan="2" width="10%">Position</th>
        @if($data['requires_subject'])<th rowspan="2" width="9%">Subject</th>@endif
        <th rowspan="2" width="9%">Date Submitted</th>
        <th rowspan="2" width="9%">Time Submitted</th>
        <th colspan="3">RATING</th>
        <th rowspan="2" width="20%">Remarks</th>
      </tr>
      <tr>
        <th width="5%">Q</th><th width="5%">E</th><th width="5%">T</th>
      </tr>
      @forelse($data['rows'] as $row)
        <tr>
          <td>{{ $row['name'] }}</td>
          <td class="c">{{ $row['position'] }}</td>
          @if($data['requires_subject'])<td class="c">{{ $row['subject'] }}</td>@endif
          <td class="c">{{ $row['date'] }}</td>
          <td class="c">{{ $row['time'] }}</td>
          <td class="c">{{ $row['quality'] ?? '—' }}</td>
          <td class="c">{{ $row['efficiency'] ?? '—' }}</td>
          <td class="c">{{ $row['timeliness'] ?? '—' }}</td>
          <td>{{ $row['remarks'] }}</td>
        </tr>
      @empty
        <tr><td colspan="{{ $data['requires_subject'] ? 9 : 8 }}" class="c">No submissions recorded.</td></tr>
      @endforelse
    </table>

    @if(! empty($data['missing']))
      <div class="note">No submission as of this report: {{ implode('; ', $data['missing']) }}.</div>
    @endif
    @if($sheet['status'] === 'draft')
      <div class="draft">Draft: not yet signed. Figures may still change.</div>
    @endif

    <table style="width:100%; margin-top:8mm;">
      <tr>
        <td class="sig"><div class="cap">Prepared by:</div>
          <div class="img">@if($sheet['prepared']['uri'])<img src="{{ $sheet['prepared']['uri'] }}" style="height:11mm;">@endif</div>
          <div class="name">{{ $sheet['prepared']['name'] }}</div><div class="pos">Academic Unit Head</div></td>
        <td class="sig"><div class="cap">Reviewed by:</div>
          <div class="img">@if($sheet['acidaa']['uri'])<img src="{{ $sheet['acidaa']['uri'] }}" style="height:11mm;">@endif</div>
          <div class="name">{{ $sheet['acidaa']['name'] }}</div><div class="pos">ACIDAA</div></td>
        <td class="sig"><div class="cap">Noted by:</div>
          <div class="img">@if($sheet['cid']['uri'])<img src="{{ $sheet['cid']['uri'] }}" style="height:11mm;">@endif</div>
          <div class="name">{{ $sheet['cid']['name'] }}</div><div class="pos">CID Chief</div></td>
      </tr>
    </table>
  </div>
@endforeach
</body>
</html>
