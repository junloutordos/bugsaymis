<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #1e293b; }
  .page-body { padding: 2mm 12mm 0; }
  h1 { font-size: 15pt; font-weight: bold; color: #0A2A5E; margin-bottom: 1.5mm; }
  .who { font-size: 9.5pt; color: #0A2A5E; font-weight: bold; }
  .meta { font-size: 7.5pt; color: #64748b; margin-top: 1mm; }
  .scope { font-size: 7.5pt; color: #334155; margin-top: 2.5mm; }
  .scope b { color: #0A2A5E; }
  table.summary { width: 100%; border-collapse: collapse; margin: 4mm 0 4mm; border-top: 0.6pt solid #0A2A5E; border-bottom: 0.3pt solid #cbd5e1; }
  table.summary td { width: 25%; padding: 2.2mm 3mm 2.2mm 0; vertical-align: top; }
  table.summary td + td { border-left: 0.3pt solid #cbd5e1; padding-left: 4mm; }
  .k { font-size: 7pt; color: #64748b; }
  .v { font-size: 12pt; font-weight: bold; color: #0A2A5E; margin-top: 0.8mm; }
  .v.small { font-size: 9pt; padding-top: 1.2mm; }
  .v.locked { color: #b91c1c; }
  table.log { width: 100%; border-collapse: collapse; }
  table.log thead { display: table-header-group; }
  table.log th { text-align: left; font-size: 7pt; font-weight: bold; color: #0A2A5E; padding: 1.6mm 2mm; border-bottom: 0.8pt solid #0A2A5E; }
  table.log td { padding: 1.7mm 2mm; border-bottom: 0.3pt solid #e2e8f0; vertical-align: top; }
  table.log tr { page-break-inside: avoid; }
  .doc { color: #0f172a; }
  .dim { color: #64748b; font-size: 7pt; }
  .amber { color: #92610A; font-weight: bold; }
  .nowrap { white-space: nowrap; }
  .note { margin-top: 5mm; padding-top: 2.5mm; border-top: 0.3pt solid #cbd5e1; font-size: 7.3pt; color: #475569; line-height: 1.5; }
  .note b { color: #0A2A5E; }
  .empty { margin: 10mm 0; text-align: center; color: #64748b; font-size: 9pt; }
</style>
</head>
<body>
<div class="page-body">
  <h1>Signature activity report</h1>
  <div class="who">{{ $subject->name }}</div>
  <div class="meta">Prepared by {{ $generatedBy }} (Manila time)</div>
  <div class="scope"><b>Covers:</b> {{ $filters ? implode(' · ', $filters) : 'All activity, newest first' }}</div>

  <table class="summary">
    <tr>
      <td><div class="k">Uses in this report</div><div class="v">{{ number_format($summary['Uses in this report']) }}</div></td>
      <td><div class="k">Documents signed, all time</div><div class="v">{{ number_format($summary['Documents signed (all time)']) }}</div></td>
      <td><div class="k">Last used</div><div class="v small">{{ $summary['Last used'] }}</div></td>
      <td><div class="k">Signing status</div><div class="v small {{ $summary['Signing status'] === 'Locked' ? 'locked' : '' }}">{{ $summary['Signing status'] }}</div></td>
    </tr>
  </table>

  @if(count($rows))
    <table class="log">
      <thead>
        <tr><th style="width:15%">Date and time</th><th style="width:30%">Document</th><th style="width:14%">Module</th><th style="width:10%">Method</th><th style="width:16%">Device</th><th style="width:15%">Verification</th></tr>
      </thead>
      <tbody>
      @foreach($rows as $r)
        <tr>
          <td class="nowrap">{{ $r['when'] }}</td>
          <td class="doc">{{ $r['document_title'] ?: 'Authorised an action' }}</td>
          <td>{{ $r['module'] }}</td>
          <td class="{{ $r['method'] === 'none' ? 'amber' : '' }}">{{ $methods[$r['method']] ?? $r['method'] }}</td>
          <td>{{ $r['method'] === 'not_recorded' ? 'Not recorded' : $r['device'] }}@if($r['ip_address'])<div class="dim">{{ $r['ip_address'] }}</div>@endif</td>
          <td>@if($r['verify_url'])<a href="{{ $r['verify_url'] }}" style="color:#0867DB; text-decoration:none;">{{ strtoupper(substr(basename($r['verify_url']), 0, 8)) }}</a>@else<span class="dim">No document</span>@endif</td>
        </tr>
      @endforeach
      </tbody>
    </table>
    @if($total > $cap)
      <div class="note"><b>This report shows the {{ number_format($cap) }} most recent of {{ number_format($total) }} uses.</b> Narrow the dates or module, or export to Excel to get every row.</div>
    @endif
  @else
    <div class="empty">No signature activity matches these filters.</div>
  @endif

  <div class="note">
    <b>Checking a signature.</b> Each signed document carries a QR code and a verification code. Scan the code, or open the link in the Verification column on screen,
    to confirm online that the document is genuine and unchanged since it was signed. Uses marked <b>No PIN check</b> were approved without a PIN or passkey entry.
  </div>
</div>
</body>
</html>
