@php
  $absentOn = in_array($slip->infraction_type, ['absence', 'subject_absence', 'flag_ceremony_absence', 'flag_retreat_absence']);
  $tardyOn = in_array($slip->infraction_type, ['tardy', 'subject_tardy', 'flag_ceremony_tardy', 'flag_retreat_tardy']);
  $cuttingOn = in_array($slip->infraction_type, ['cut_class', 'cutting_suspected', 'cutting']);
  $offenseCount = $slip->offense_count ? '<strong>'.$slip->offense_count.' '.$slip->offense_unit_label.'</strong>' : '';
@endphp
@php $cb = fn ($on) => '<span class="check">'.($on ? '&#9746;' : '&#9744;').'</span>&nbsp;'; @endphp
<div class="copy">
  <div class="header">
    <div class="system">Philippine Science High School System</div>
    <div class="campus">Campus: <strong>Caraga Region Campus</strong></div>
  </div>
  <div class="title">Class Admission Slip</div>

  <div class="to-line">To all teachers concerned:</div>

  {{-- Each name part and its caption ("Last Name," / "Given Name" / "M.I.")
       are their own table column so the caption sits directly under its
       value regardless of how long the name is — a fixed run of &nbsp;
       characters can only line up for one specific name length. No
       rowspan: mPDF's column-width sizing gets unreliable once a cell
       spans rows with differently-shaped sibling rows (see the Noted-by
       grid above), so Year & Section is simply repeated as a blank cell
       on the caption row instead. --}}
  <table class="admit-table">
    <tr>
      <td class="admit-prefix">Please admit</td>
      <td class="admit-part">{{ $slip->student->lastname }},</td>
      <td class="admit-part">{{ $slip->student->firstname }}</td>
      <td class="admit-part admit-mi">{{ $studentMiddleInitial }}</td>
      <td class="yearsec-label">Year &amp; Section:</td>
      <td class="yearsec-value">Grade {{ $slip->section->levelid }} - {{ $slip->section->sectionname }}</td>
    </tr>
    <tr>
      <td></td>
      <td class="sub">Last Name,</td>
      <td class="sub">Given Name</td>
      <td class="sub">M.I.</td>
      <td></td>
      <td></td>
    </tr>
  </table>

  <table class="grid">
    <tr>
      <td class="col-offense">
        <div class="box-label">Offense:</div>
        <div class="offense-row">{!! $cb($absentOn) !!} Absent — {!! $absentOn ? $offenseCount : '' !!}</div>
        <div class="offense-row">{!! $cb($tardyOn) !!} Tardy — {!! $tardyOn ? $offenseCount : '' !!}</div>
        <div class="offense-row">{!! $cb($cuttingOn) !!} Cutting — {!! $cuttingOn ? $offenseCount : '' !!}</div>

        <div class="field-line">Inclusive Date/s:
          @php
            $incStart = $slip->inclusive_start_date ?? $slip->infraction_date;
            $incEnd = $slip->inclusive_end_date ?? $incStart;
          @endphp
          @if ($incStart->ne($incEnd))
            <strong>
              @if ($incStart->year === $incEnd->year && $incStart->month === $incEnd->month)
                {{ $incStart->format('M j') }}–{{ $incEnd->format('j, Y') }}
              @elseif ($incStart->year === $incEnd->year)
                {{ $incStart->format('M j') }} – {{ $incEnd->format('M j, Y') }}
              @else
                {{ $incStart->format('M j, Y') }} – {{ $incEnd->format('M j, Y') }}
              @endif
            </strong>
          @else
            <strong>{{ $incStart->format('M j, Y') }}</strong>
          @endif
        </div>
      </td>
      <td class="col-subjects">
        <div class="box-label">Subject/s:</div>
        @if ($slip->flag_event_label)
          <div class="offense-row">{{ $slip->flag_event_label }}</div>
        @endif
        @forelse ($subjects->pluck('subject_name')->unique() as $name)
          <div class="offense-row">{{ $name }}</div>
        @empty
          @unless ($slip->flag_event_label)
            <div class="offense-row">—</div>
          @endunless
        @endforelse
      </td>
      <td class="col-registrar">
        <div class="box-label">For Registrar's Use Only:</div>
        <div class="excused-row">
          <span class="opt">{!! $cb($slip->excused_status === 'excused') !!} Excused</span>
          <span class="opt">{!! $cb($slip->excused_status === 'unexcused') !!} Unexcused</span>
        </div>
        @if ($slip->unexcused_reason_label)
          <div class="field-line">Reason: <strong>{{ $slip->unexcused_reason_label }}</strong></div>
        @endif
        <table class="sigline-row">
          <tr><td class="sigline-blank-center sig-cell">@include('homeroom-attendance.partials.admission-slip-sig', ['uid' => $registrarId]){{ $registrarName }}</td></tr>
        </table>
        <div class="sig-caption">Registrar</div>
        <div class="field-line">Date issued: <strong>{{ $slip->issued_at->format('F j, Y') }}</strong></div>
        <div class="field-line">Time issued: <strong>{{ $slip->issued_at->format('g:i A') }}</strong></div>
        @if ($slip->corrected_at)
          <div class="field-line">Corrected: <strong>{{ $slip->corrected_at->format('F j, Y') }}</strong></div>
        @else
          <div class="registrar-spacer">&nbsp;</div>
        @endif
      </td>
    </tr>
  </table>

  <div class="field-line">
    <span class="field-label">Attachments:</span>
    {!! $cb($slip->attachment_type === 'medical_certificate') !!} Medical Certificate
    &nbsp;&nbsp;&nbsp;
    {!! $cb($slip->attachment_type === 'parent_letter') !!} Letter from parent/guardian
  </div>
  <table class="reason-line"><tr>
    <td class="reason-label">Reason:</td>
    <td class="reason-value">{{ $slip->reason ?: '—' }}</td>
  </tr></table>

  {{-- "Certified by" and "Noted by" share the same leading label column
       width (.noted-label) so the two section labels line up on the page —
       a deliberate visual pairing, not a coincidence of reused CSS. --}}
  <table class="certified-grid">
    <tr>
      <td class="noted-label">Certified by:</td>
      <td class="sigline-label">Health Services Unit -</td>
      <td class="sigline-blank-center sig-cell">@include('homeroom-attendance.partials.admission-slip-sig', ['uid' => $healthId]){{ $healthName }}</td>
      <td class="sigline-label">Guidance Unit -</td>
      <td class="sigline-blank-center sig-cell">@include('homeroom-attendance.partials.admission-slip-sig', ['uid' => $guidanceId]){{ $guidanceName }}</td>
    </tr>
  </table>

  {{-- A single flat table, fixed columns repeated on every row — mPDF
       silently drops content when two sibling <table>s are nested inside
       the same <td>, and its auto column-width sizing badly misaligns
       colspan/rowspan cells, so the Homeroom Adviser line and the Subject
       Teachers grid are plain rows of one fixed-layout table instead. --}}
  <table class="noted-grid">
    <tr>
      <td class="noted-label">Noted by:</td>
      <td class="sigline-label">Homeroom Adviser -</td>
      <td class="sigline-blank-center sig-cell">@include('homeroom-attendance.partials.admission-slip-sig', ['uid' => $adviserId]){{ $adviserName }}</td>
      <td></td>
    </tr>
    @foreach ($teacherGrid as $index => $row)
      <tr>
        <td class="noted-label"></td>
        <td class="sigline-label">@if ($index === 0) Subject Teachers - @endif</td>
        @foreach ($row as $slot)
          @if ($slot)
            <td class="sigline-blank-center sig-cell {{ mb_strlen($slot['teacher_name']) > 26 ? 'long-name' : '' }}">@include('homeroom-attendance.partials.admission-slip-sig', ['uid' => $slot['teacher_id']]){{ $slot['teacher_name'] }}<div class="slot-subject">{{ $slot['subject_name'] }}</div></td>
          @else
            <td></td>
          @endif
        @endforeach
      </tr>
    @endforeach
  </table>

  @include('partials.signature.verify-footer', ['footer' => $sigFooter ?? null, 'reference' => 'Class Admission Slip #'.$slip->id])

  <div class="footer-note">Note: This admission slip is valid only if signed by the registrar. The student must see to it that all concerned PSHS employees sign on this slip.</div>
  <div class="footer-code">PSHS-00-F-REG-22-Ver02-Rev0-12/05/20</div>
</div>
