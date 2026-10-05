<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #0f172a; }
  h1 { font-size: 14pt; margin: 0 0 2mm 0; color: #0f172a; }
  .meta { font-size: 8.5pt; color: #475569; margin-bottom: 1mm; }
  table.kpis { width: 100%; margin: 3mm 0 0 0; }
  table.kpis td { border: 0; border-left: 0.6mm solid #94a3b8; padding: 0 3mm; vertical-align: top; }
  table { width: 100%; border-collapse: collapse; margin-top: 3mm; }
  th { background: #f1f5f9; text-align: left; font-size: 8pt; text-transform: uppercase; padding: 2mm; border-bottom: 0.4mm solid #94a3b8; }
  td { padding: 1.6mm 2mm; border-bottom: 0.2mm solid #e2e8f0; vertical-align: top; }
  .r { text-align: right; }
  .sign { margin-top: 14mm; width: 100%; }
  .sign td { border: 0; width: 50%; padding-top: 10mm; }
  .line { border-top: 0.3mm solid #0f172a; width: 60mm; padding-top: 1mm; font-size: 8pt; }
</style>
</head>
<body>
<h1>{{ $definition->title() }}</h1>
@foreach ($filters as $f)
  <div class="meta"><strong>{{ $f['label'] }}:</strong> {{ $f['value'] }}</div>
@endforeach
<div class="meta">Generated {{ $generated }} by {{ $viewer->name }}</div>

@if (count($result->summary))
<table class="kpis">
  <tr>
    @foreach ($result->summary as $kpi)
      <td style="width: {{ floor(100 / count($result->summary)) }}%;">
        <div style="font-size: 13pt; font-weight: bold; color: #0f172a;">{{ \App\Services\Reports\ReportFormatter::format($kpi['value'], $kpi['format']) }}</div>
        <div style="font-size: 7.5pt; color: #64748b; text-transform: uppercase;">{{ $kpi['label'] }}</div>
      </td>
    @endforeach
  </tr>
</table>
@endif

<table>
  <thead>
    <tr>
      @foreach ($result->columns as $c)
        <th class="{{ in_array($c['format'], ['int','decimal','money','minutes']) ? 'r' : '' }}">{{ $c['label'] }}</th>
      @endforeach
    </tr>
  </thead>
  <tbody>
    @forelse ($result->rows as $row)
      <tr>
        @foreach ($result->columns as $c)
          <td class="{{ in_array($c['format'], ['int','decimal','money','minutes']) ? 'r' : '' }}">{{ \App\Services\Reports\ReportFormatter::format($row[$c['key']] ?? null, $c['format']) }}</td>
        @endforeach
      </tr>
    @empty
      <tr><td colspan="{{ count($result->columns) }}" style="text-align:center;color:#64748b;">No records for the selected filters.</td></tr>
    @endforelse
  </tbody>
</table>

<table class="sign">
  <tr>
    <td><div class="line">Prepared by</div></td>
    <td><div class="line">Noted by</div></td>
  </tr>
</table>
</body>
</html>
