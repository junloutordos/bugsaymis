{{--
  Signature block shared by the iHEAT PDFs. One table so it never splits across a page.
  @param string $heading  small caps title above the block
  @param array  $slots    each: name, position, role, caption, state (signed|pending|changed|unsigned), image, signed_at, token
  @param int    $cols     slots per row (4 for the individual form, 3 for the landscape roster)
--}}
@php
  $cols = $cols ?? 3;
  $rows = collect($slots)->chunk($cols);
  $width = floor(100 / $cols);
@endphp
<table style="width:100%;border-collapse:collapse;margin-top:10pt;page-break-inside:avoid;font-family:Arial,sans-serif;">
  <tr><td colspan="{{ $cols }}" style="font-size:7.5pt;font-weight:bold;letter-spacing:.6pt;text-transform:uppercase;color:#0f1f4b;border-bottom:1.2pt solid #0f1f4b;padding:0 0 2pt 0;">{{ $heading }}</td></tr>
  @if (empty($slots))
    <tr><td colspan="{{ $cols }}" style="font-size:8.5pt;color:#64748b;padding:8pt 0;">No committee members are linked yet.</td></tr>
  @endif
  @foreach ($rows as $row)
    <tr>
      @foreach ($row as $s)
        <td style="width:{{ $width }}%;padding:6pt {{ $loop->last ? 0 : 7 }}pt 0 {{ $loop->first ? 0 : 7 }}pt;vertical-align:bottom;text-align:center;height:38pt;">
          @if ($s['state'] === 'signed' && $s['image'])
            <img src="{{ $s['image'] }}" style="max-height:30pt;max-width:120pt;">
          @elseif ($s['state'] === 'signed')
            <span style="font-size:7pt;color:#64748b;font-style:italic;">Digitally signed</span>
          @endif
        </td>
      @endforeach
      @for ($i = $row->count(); $i < $cols; $i++)<td></td>@endfor
    </tr>
    <tr>
      @foreach ($row as $s)
        <td style="width:{{ $width }}%;padding:0 {{ $loop->last ? 0 : 7 }}pt 6pt {{ $loop->first ? 0 : 7 }}pt;vertical-align:top;text-align:center;">
          <table style="width:100%;border-collapse:collapse;"><tr><td style="border-top:{{ $s['state'] === 'pending' ? '.8pt dashed #94a3b8' : '.8pt solid #1e293b' }};padding:2pt 0 0 0;text-align:center;">
            <span style="font-size:8pt;font-weight:bold;color:#0f1f4b;text-transform:uppercase;">{{ $s['name'] }}</span><br>
            @if ($s['position'])<span style="font-size:7pt;color:#475569;">{{ $s['position'] }}</span><br>@endif
            <span style="font-size:6.5pt;color:#64748b;letter-spacing:.3pt;">{{ strtoupper($s['role']) }}</span><br>
            @if ($s['state'] === 'signed')
              <span style="font-size:6.8pt;color:#334155;">{{ $s['caption'] }} · {{ $s['signed_at'] }}</span><br><span style="font-size:5.8pt;color:#94a3b8;">{{ strtoupper(substr($s['token'], 0, 8)) }}</span>
            @elseif ($s['state'] === 'changed')
              <span style="font-size:6.8pt;color:#92400e;">Changed after signing. Sign again.</span>
            @elseif ($s['state'] === 'unsigned')
              <span style="font-size:6.8pt;color:#64748b;">Not e-signed</span>
            @else
              <span style="font-size:6.8pt;color:#94a3b8;font-style:italic;">Awaiting signature</span>
            @endif
          </td></tr></table>
        </td>
      @endforeach
      @for ($i = $row->count(); $i < $cols; $i++)<td></td>@endfor
    </tr>
  @endforeach
</table>
