<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    body { font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #0f172a; }

    .header { text-align: center; margin-bottom: 2mm; }
    .header .system { font-size: 11pt; font-weight: bold; text-transform: uppercase; }
    .header .campus { font-size: 9pt; }
    .title { text-align: center; font-size: 12pt; font-weight: bold; text-transform: uppercase; margin: 2mm 0 3mm; }

    .to-line { margin-bottom: 2mm; }
    .admit-line { margin-bottom: 3mm; }
    .admit-line .sub { font-size: 7pt; color: #64748b; }

    table.split { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
    table.split td { vertical-align: top; padding: 0 2mm; }
    table.split .divider { border-left: 1px solid #cbd5e1; }

    .box-label { font-weight: bold; font-size: 8pt; text-transform: uppercase; margin-bottom: 1mm; }
    .offense-row { margin: 0.5mm 0; }
    .check { display: inline-block; width: 3mm; }
    .checked { font-weight: bold; }

    .registrar-box { border: 1px solid #0f172a; padding: 2mm; }
    .excused-row span { margin-right: 4mm; }
    .stamp { font-weight: bold; text-transform: uppercase; }
    .excused { color: #15803d; }
    .unexcused { color: #b91c1c; }

    .field-line { margin: 2mm 0; }
    .field-label { font-weight: bold; }

    .sig { margin-top: 4mm; font-size: 8pt; }
    .sig-line { border-top: 1px solid #0f172a; width: 60mm; margin-top: 6mm; padding-top: 1mm; }
    .sig-name { font-weight: bold; margin-top: 6mm; }

    .footer-note { margin-top: 4mm; font-size: 7pt; color: #334155; }
    .footer-code { margin-top: 1mm; font-size: 7pt; font-weight: bold; }
  </style>
</head>
<body>
  <div class="header">
    <div class="system">Philippine Science High School System</div>
    <div class="campus">Campus: Caraga Region Campus</div>
  </div>
  <div class="title">Class Admission Slip</div>

  <div class="to-line">To all teachers concerned:</div>
  <div class="admit-line">
    Please admit <strong>{{ $slip->student->lastname }}, {{ $slip->student->firstname }} {{ $slip->student->middlename }}</strong>
    — Year &amp; Section: <strong>Grade {{ $slip->section->levelid }} - {{ $slip->section->sectionname }}</strong>
    <div class="sub">Last Name, Given Name M.I.</div>
  </div>

  <table class="split">
    <tr>
      <td style="width: 55%">
        <div class="box-label">Offense</div>
        <div class="offense-row"><span class="check">{{ $slip->infraction_type === 'absence' ? '☒' : '☐' }}</span> Absent @if($slip->infraction_type === 'absence' && $slip->offense_count) — <strong>{{ $slip->offense_count }} {{ $slip->offense_unit_label }}</strong> @endif</div>
        <div class="offense-row"><span class="check">{{ $slip->infraction_type === 'tardy' ? '☒' : '☐' }}</span> Tardy @if($slip->infraction_type === 'tardy' && $slip->offense_count) — <strong>{{ $slip->offense_count }} {{ $slip->offense_unit_label }}</strong> @endif</div>
        <div class="offense-row"><span class="check">{{ in_array($slip->infraction_type, ['cut_class', 'cutting_suspected', 'cutting']) ? '☒' : '☐' }}</span> Cutting @if(in_array($slip->infraction_type, ['cut_class', 'cutting_suspected', 'cutting']) && $slip->offense_count) — <strong>{{ $slip->offense_count }} {{ $slip->offense_unit_label }}</strong> @endif</div>

        <div class="box-label" style="margin-top: 3mm">Subject/s</div>
        @forelse ($subjects as $subject)
          <div class="offense-row">{{ $subject['subject_name'] }}</div>
        @empty
          <div class="offense-row">—</div>
        @endforelse
      </td>
      <td class="divider" style="width: 45%">
        <div class="registrar-box">
          <div class="box-label">For Registrar's Use Only</div>
          <div class="excused-row">
            <span><span class="check">{{ $slip->excused_status === 'excused' ? '☒' : '☐' }}</span> Excused</span>
            <span><span class="check">{{ $slip->excused_status === 'unexcused' ? '☒' : '☐' }}</span> Unexcused</span>
          </div>
          <div class="stamp {{ $slip->excused_status }}">{{ strtoupper($slip->excused_status) }}</div>
          <div style="margin-top: 3mm">Date issued: <strong>{{ $slip->issued_at->format('F j, Y') }}</strong></div>
          <div>Time issued: <strong>{{ $slip->issued_at->format('g:i A') }}</strong></div>
        </div>
      </td>
    </tr>
  </table>

  <div class="field-line"><span class="field-label">Inclusive Date/s:</span>
    @if ($slip->inclusive_start_date && $slip->inclusive_end_date && $slip->inclusive_start_date->ne($slip->inclusive_end_date))
      {{ $slip->inclusive_start_date->format('M j, Y') }} – {{ $slip->inclusive_end_date->format('M j, Y') }}
    @else
      {{ ($slip->inclusive_start_date ?? $slip->infraction_date)->format('M j, Y') }}
    @endif
  </div>

  <div class="field-line">
    <span class="field-label">Attachments:</span>
    <span class="check">{{ $slip->attachment_type === 'medical_certificate' ? '☒' : '☐' }}</span> Medical Certificate
    &nbsp;&nbsp;
    <span class="check">{{ $slip->attachment_type === 'parent_letter' ? '☒' : '☐' }}</span> Letter from parent/guardian
  </div>
  <div class="field-line"><span class="field-label">Reason:</span> {{ $slip->reason ?: '—' }}</div>

  <div class="sig">
    <div class="box-label">Certified by</div>
    <table class="split"><tr>
      <td style="width:50%">
        <div class="sig-line">&nbsp;</div>
        Health Services Unit
      </td>
      <td style="width:50%">
        <div class="sig-line">&nbsp;</div>
        Guidance Unit
      </td>
    </tr></table>
  </div>

  <div class="sig">
    <div class="box-label">Noted by</div>
    <div class="sig-name">{{ $adviserName ?? '&nbsp;' }}</div>
    <div class="sig-line">&nbsp;</div>
    Homeroom Adviser

    @foreach ($subjects as $subject)
      @if ($subject['teacher_name'])
        <div class="sig-name" style="margin-top: 4mm">{{ $subject['teacher_name'] }}</div>
        <div class="sig-line">&nbsp;</div>
        Subject Teacher — {{ $subject['subject_name'] }}
      @endif
    @endforeach
  </div>

  <div class="sig">
    <div class="sig-name">{{ $registrarName ?? '&nbsp;' }}</div>
    <div class="sig-line">&nbsp;</div>
    School Registrar
  </div>

  <div class="footer-note">Note: This admission slip is valid only if signed by the registrar. The student must see to it that all concerned PSHS employees sign on this slip.</div>
  <div class="footer-code">PSHS-00-F-REG-22-Ver02-Rev0-12/05/20</div>
</body>
</html>
