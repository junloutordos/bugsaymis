<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 7pt; color: #0f172a; }

    .header { text-align: center; margin-bottom: 2mm; }
    .header .system { font-size: 9pt; font-weight: bold; text-transform: uppercase; }
    .header .campus { font-size: 7.5pt; margin-top: 0.5mm; }
    .title { text-align: center; font-size: 10pt; font-weight: bold; text-transform: uppercase; margin: 2mm 0; letter-spacing: 0.4px; }

    .meta { width: 100%; font-size: 7.5pt; margin-bottom: 2mm; }
    .meta td { padding: 0.6mm 0; }
    .meta .label { font-weight: bold; }

    table.grid { width: 100%; border-collapse: collapse; }
    table.grid th, table.grid td { border: 0.4pt solid #64748b; padding: 0.7mm 0.4mm; text-align: center; font-size: 6.5pt; }
    table.grid th { background: #f1f5f9; font-weight: bold; }
    table.grid td.name { text-align: left; padding-left: 1.2mm; white-space: nowrap; }
    table.grid td.group { text-align: left; background: #f8fafc; font-weight: bold; font-size: 6.5pt; text-transform: uppercase; }
    table.grid th.sub { font-size: 5pt; font-weight: normal; }
    .exc { color: #b91c1c; font-weight: bold; }
    .note { margin-top: 2mm; font-size: 6.5pt; color: #475569; }

    .signatures { width: 100%; margin-top: 6mm; font-size: 7.5pt; }
    .signatures td { width: 50%; vertical-align: top; }
    .sig-line { border-top: 0.6pt solid #0f172a; width: 65mm; margin-top: 8mm; padding-top: 0.8mm; }
    .sig-role { font-size: 7pt; color: #475569; }
  </style>
</head>
<body>
  <div class="header">
    <div class="system">Philippine Science High School System</div>
    <div class="campus">Campus: CRC in Butuan City</div>
  </div>

  <div class="title">{{ $title }}</div>

  <table class="meta">
    <tr>
      <td class="label" width="16%">Grade and Section:</td>
      <td width="30%">Grade {{ $section->levelid }} - {{ $section->sectionname }}</td>
      <td class="label" width="14%">School Year:</td>
      <td width="14%">{{ $schoolYear->name }}</td>
      <td class="label" width="12%">Period:</td>
      <td width="14%">{{ $quarterLabel }}</td>
    </tr>
  </table>

  @php($colspan = 2 + count($columns) + count($totalHeaders))
  <table class="grid">
    <thead>
      <tr>
        <th width="3%">No.</th>
        <th style="text-align:left; padding-left:1.2mm;" width="20%">Name of Students</th>
        @foreach ($columns as $col)
          <th>{{ $col['label'] }}@if(!empty($col['sub']))<br><span style="font-size:5pt;font-weight:normal;">{{ $col['sub'] }}</span>@endif</th>
        @endforeach
        @foreach ($totalHeaders as $h)
          <th width="4.5%">{{ $h }}</th>
        @endforeach
      </tr>
    </thead>
    <tbody>
      @php($n = 0)
      @foreach ([['Boys', $boys], ['Girls', $girls]] as [$groupLabel, $group])
        @if (count($group))
          <tr><td class="group" colspan="{{ $colspan }}">{{ $groupLabel }}</td></tr>
          @foreach ($group as $row)
            @php($n++)
            <tr>
              <td>{{ $n }}</td>
              <td class="name">{{ $row['name'] }}</td>
              @foreach ($row['cells'] as $cell)
                <td @class(['exc' => $cell !== 'P' && $cell !== '' && $cell !== '–' && $cell !== 'P*'])>{{ $cell }}</td>
              @endforeach
              @foreach ($row['totals'] as $t)
                <td>{{ $t }}</td>
              @endforeach
            </tr>
          @endforeach
        @endif
      @endforeach
      @if (! count($boys) && ! count($girls))
        <tr><td colspan="{{ $colspan }}" style="padding:4mm;">No students on this roster.</td></tr>
      @endif
    </tbody>
  </table>

  @if ($note)
    <div class="note">{{ $note }}</div>
  @endif

  <table class="signatures">
    <tr>
      <td>
        <div class="sig-line">{{ $adviserName ?? '&nbsp;' }}</div>
        <div class="sig-role">Homeroom Adviser/Academic Adviser (Prepared by)</div>
      </td>
      <td>
        <div class="sig-line">&nbsp;</div>
        <div class="sig-role">Homeroom Unit Coordinator (Checked by)</div>
      </td>
    </tr>
  </table>
</body>
</html>
