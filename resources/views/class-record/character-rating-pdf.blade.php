<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  body { font-family: sans-serif; font-size: 8.5pt; color: #0f172a; }
  .page-body { padding: 0 12mm; }
  h1 { font-size: 13pt; text-align: center; margin: 2mm 0 0; letter-spacing: .5pt; }
  .sub { text-align: center; font-size: 9pt; color: #334155; margin: 0 0 3mm; }
  table.meta { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
  table.meta td { padding: 0.6mm 0; font-size: 8.5pt; }
  table.grid { width: 100%; border-collapse: collapse; }
  table.grid th { background: #e2e8f0; border: 0.2mm solid #64748b; padding: 1mm; font-size: 8pt; }
  table.grid td { border: 0.2mm solid #94a3b8; padding: 0.35mm 1.2mm; font-size: 8pt; }
  td.c { text-align: center; width: 9mm; }
  td.ni { background: #fee2e2; font-weight: bold; }
  .legend { margin-top: 3mm; font-size: 7.5pt; color: #334155; }
  .legend td { vertical-align: top; padding: 0.3mm 2mm 0.3mm 0; }
  .draft { color: #b45309; font-weight: bold; text-align: center; margin: 1mm 0; font-size: 9pt; }
  .sigline { border-top: 0.3mm solid #0f172a; text-align: center; padding-top: 0.6mm; }
  .signame { font-weight: bold; font-size: 9pt; }
  .sigrole { font-size: 7.5pt; color: #475569; }
</style>
</head>
<body>
<div class="page-body">
  <h1>CHARACTER RATING</h1>
  <p class="sub">{{ $qLabel }} Quarter &middot; School Year {{ $schoolYear }}</p>

  <table class="meta">
    <tr><td width="50%"><b>Subject:</b> {{ $record->subject_name }}</td><td><b>Section:</b> {{ $record->year_level_section }}</td></tr>
    <tr><td><b>Subject Teacher:</b> {{ $teacherName }}</td><td><b>Students:</b> {{ count($rows) }}</td></tr>
  </table>

  @unless ($signed)
    <p class="draft">DRAFT &mdash; this sheet has not been signed yet</p>
  @endunless

  <table class="grid">
    <thead>
      <tr>
        <th width="8mm">No.</th>
        <th style="text-align:left;">Student</th>
        @foreach ($traits as $t)<th width="9mm">{{ $t['code'] }}</th>@endforeach
      </tr>
    </thead>
    <tbody>
      @forelse ($rows as $row)
        <tr>
          <td class="c">{{ $row['no'] }}</td>
          <td>{{ $row['name'] }}</td>
          @foreach ($row['traits'] as $v)
            <td class="c {{ $v === 'NI' ? 'ni' : '' }}">{{ $v ?? '' }}</td>
          @endforeach
        </tr>
      @empty
        <tr><td colspan="{{ 2 + count($traits) }}" style="text-align:center; color:#64748b;">No students on this class record quarter.</td></tr>
      @endforelse
    </tbody>
  </table>

  <table class="legend" style="width:100%;">
    <tr><td colspan="2"><b>Rating scale:</b> E &mdash; Excellent &nbsp;&middot;&nbsp; VG &mdash; Very Good &nbsp;&middot;&nbsp; NI &mdash; Needs Improvement</td></tr>
    <tr>
      <td width="50%"><b>Traits:</b><br>@foreach (array_slice($traits, 0, 4) as $t){{ $t['code'] }} &mdash; {{ $t['name'] }}<br>@endforeach</td>
      <td width="50%"><br>@foreach (array_slice($traits, 4) as $t){{ $t['code'] }} &mdash; {{ $t['name'] }}<br>@endforeach</td>
    </tr>
  </table>

  <table style="width:100%; margin-top:3mm; page-break-inside:avoid;">
    <tr>
      <td width="55%" style="vertical-align:bottom;">
        <div style="font-size:8pt; margin-bottom:1mm;">Rated by:</div>
        <div style="height:12mm;">
          @if ($signed && $signed['image'])
            @include('partials.signature.signed-image', ['image' => $signed['image'], 'signedAt' => $signed['signed_at'], 'signed' => true, 'imgHeight' => '10mm', 'imgWidth' => '28mm', 'boxHeight' => '12mm'])
          @else
            &nbsp;
          @endif
        </div>
        <div class="sigline" style="width:62mm;">
          <div class="signame">{{ $signed['name'] ?? $teacherName }}</div>
          <div class="sigrole">Subject Teacher</div>
        </div>
      </td>
      <td width="45%" style="text-align:right; vertical-align:bottom;">
        @if ($signed)
          <img src="data:image/svg+xml;base64,{{ $signed['qr'] }}" style="width:22mm; height:22mm;">
          <div style="font-size:6.5pt; color:#64748b;">Scan to verify this signature</div>
        @endif
      </td>
    </tr>
  </table>
</div>
</body>
</html>
