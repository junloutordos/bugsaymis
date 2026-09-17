# Class Admission Slip — QMS Replica, Adviser/Teacher Notification, Premium UI

**Date:** 2026-09-17
**Status:** Approved (design phase) — pending implementation plan

## Problem

`PSHS-00-F-REG-22-Ver02-Rev0` (Class Admission Slip) is the official QMS
form a Registrar uses to admit a student back to class after an absence,
tardy, or cut class. The app already has a `class_admission_slips` module
under Homeroom Attendance (`homeroom-attendance.admission-slip.issue`,
Registrar role only), but it only captures a subset of the paper form and
has no way to inform the homeroom adviser or subject teacher(s) that a slip
exists for their student — they only find out on paper, whenever the
student physically brings it to them.

## Goal

1. Capture and print everything the QMS form captures (offense count,
   inclusive dates, subjects missed, attachment type, adviser/teacher
   "Noted by" lines) instead of today's condensed subset.
2. On issuing a slip, automatically notify the homeroom adviser and the
   subject teacher(s) whose class(es) were affected — reusing the existing
   in-app/push notification pipeline — and let that notification's link
   actually open the slip for them.
3. Rebuild the index page to the site's current "premium" table
   conventions (`AppTable`, `AppFilterBar`, `PaginationControl`, `AppBadge`,
   `AppIconButton`) instead of the bare table/text-links it has today.

## Non-goals

- No digital sign-off/acknowledgment capture for the homeroom adviser,
  subject teachers, Health Services Unit, or Guidance Unit — those remain
  physical ink signatures on the printed slip (the same as today for the
  Registrar's own line, which is pre-printed with the name but still
  physically signed). Only the *notification* is new; nothing digitally
  signs.
- No new permission tier — advisers/subject teachers are not given access
  to the Admission Slips index/issue flow. They only gain the ability to
  view the one slip they were named on (see "Scoped read access" below).
- No change to who may issue a slip (Registrar role, or
  Administrator/CID Chief via existing bypass/oversight permissions).

## Current architecture (unchanged parts)

- `AdmissionSlipService::pending()` derives unresolved infractions from
  three sources: whole-day `HomeroomAttendance\AttendanceRecord`
  (absence/tardy), teacher-asserted `cut_class` on
  `ClassRecordAttendanceRecord`, and system-detected
  `cutting_suspected` (subject Absent + homeroom Present/Tardy same day).
  This logic is untouched.
- `AdmissionSlipService::issue()` already writes the Excused/Unexcused
  determination back onto the originating attendance row(s) — this is the
  "wired to Homeroom Attendance" behavior the request referred to, and it
  already works. What's added is notification on top of it, not a new
  sync.
- `RosterService::currentSchoolYear()` / `currentAcademicTerm()` and
  `AdvisoryScheduleScopeService::adviserUserIdsBySection()` are the
  existing, already-used-elsewhere primitives for resolving a section's
  current homeroom adviser — reused here, not reinvented.

## Data model changes (additive only — blue-green safe)

New migration adding nullable columns to `class_admission_slips`:

| Column | Type | Notes |
|---|---|---|
| `offense_count` | `unsignedSmallInteger`, nullable | Meaning depends on `infraction_type`: days (absence), minutes (tardy), classes (cut_class/cutting_suspected) |
| `inclusive_start_date` | `date`, nullable | Defaults to `infraction_date` when not a range |
| `inclusive_end_date` | `date`, nullable | Defaults to `infraction_date` when not a range |
| `attachment_type` | `enum('medical_certificate','parent_letter')`, nullable | `null` = no attachment/type not specified |
| `subjects_snapshot` | `json`, nullable | `[{"subject_name": "...", "teacher_id": 123, "teacher_name": "..."}]` — captured at issue time, immutable even if the teacher is later reassigned |
| `notified_user_ids` | `json`, nullable | `[adviser_id, teacher_id, ...]` — everyone notified about this slip, used for scoped read access |

All nullable/additive; no destructive change, no expand/contract split
needed. `down()` drops the columns.

`AdmissionSlip` model: add the new columns to `$fillable`, cast
`subjects_snapshot`/`notified_user_ids` to `array`, add
`ATTACHMENT_TYPE_LABELS` map (mirroring the existing
`INFRACTION_TYPE_LABELS` pattern) and an `offenseUnitLabel()` helper
(`'day/s'` / `'min/s'` / `'class/es'` by `infraction_type`).

## Subject/teacher resolution (extends existing queries, doesn't replace them)

`AdmissionSlipService::pending()` already joins
`class_record_attendance_records` → `class_record_students` →
`class_record_quarters` → `class_records` for the cutting-detection
queries. That join already reaches `class_records.teacher_id` and
`subject_name` — the pending payload will now include a `subjects` array
per item (one entry for cut-class/cutting-suspected, since those are
single-record; the whole-day queries below produce potentially several).

For whole-day absence/tardy, `issue()` currently does a blind
`ClassRecordAttendanceRecord::whereHas(...)->update(...)` to mirror the
homeroom determination onto every matching subject record for that date.
This will be split into **select-then-update**: first fetch the matching
rows (joined through to `class_records.teacher_id`/`subject_name` the same
way the cutting queries already do), building the subjects snapshot and
teacher ID list, then update by the fetched IDs. Behavior of the update
itself does not change — only that we now know what it touched.

## Notification flow

At the end of `AdmissionSlipService::issue()`, after the DB transaction
commits:

1. Resolve the adviser: `AdvisoryScheduleScopeService::adviserUserIdsBySection($academicTermId, [$sectionId])`.
2. Union the adviser ID with the subject-teacher IDs gathered above,
   dropping nulls/duplicates → `notified_user_ids`, saved on the slip.
3. For each ID in `notified_user_ids`, call the existing
   `NotificationService::notifyUser()`:
   - `requestType`: `'Class Admission Slip'`
   - `referenceNo`: `'Slip #' . $slip->id`
   - `newStatus`: `ucfirst($slip->excused_status)` (`'Excused'`/`'Unexcused'`)
   - `url`: `route('homeroom-attendance.admission-slips.print', $slip)`
   - `remarks`: `"{$studentName} — {$infractionLabel} ({$formattedDate})"`

This reuses `RequestStatusNotification` and the existing bell/push
delivery — no new notification class, no new broadcast channel.

## Scoped read access (so the notification link actually works)

Today, `print` and `document` are gated at the **route** level by
`permission:homeroom-attendance.admission-slip.issue|homeroom-attendance.admin`.
Route middleware can't express "OR you're named on this specific record,"
so the check moves into the controller:

```php
private function assertCanView(AdmissionSlip $slip): void
{
    $user = Auth::user();
    abort_unless(
        $user->hasAnyPermission(['homeroom-attendance.admission-slip.issue', 'homeroom-attendance.admin'])
            || in_array($user->id, $slip->notified_user_ids ?? [], true),
        403
    );
}
```

Route middleware for `print`/`document` narrows to `auth` only; both
controller methods call `assertCanView()` first. This is strictly a
widening for two named individuals per slip, not a general relaxation —
an unrelated Faculty member still gets a 403.

## PDF rebuild (A6 → A5, full QMS replica)

`AdmissionSlipPdfService` changes `format` from `[148, 105]`/landscape to
A5 portrait to fit the added content. `admission-slip-pdf.blade.php` is
rebuilt to mirror the QMS form's layout and field set:

- Header (PSHS system + campus), title, "Please admit ... Year & Section"
- OFFENSE block: checked box + count next to the matching type
  (`✓ Absent — 2 day/s`, etc.), SUBJECT/S list from `subjects_snapshot`
- FOR REGISTRAR'S USE ONLY block: Excused/Unexcused checkboxes (existing
  stamp becomes a checkbox-style render instead), Registrar name above
  sig-line (unchanged from today), Date/Time issued
- Inclusive Date/s line (start–end, or single date if equal)
- Attachments: Medical Certificate / Letter from parent-guardian
  checkboxes per `attachment_type`, Reason text
- Certified by: Health Services Unit / Guidance Unit — blank sign-lines,
  no pre-printed name (no digital capture, per Non-goals)
- Noted by: Homeroom Adviser — pre-printed resolved name above a
  sig-line; Subject Teachers — one pre-printed name + sig-line per entry
  in `subjects_snapshot` (dynamic count, not the paper form's fixed 9
  boxes)
- Footer note text + form code, as today

## Frontend rebuild (`HomeroomAttendance/AdmissionSlips/Index.vue`)

Replace the current bare-table page with the site's standard "premium"
kit, matching the pattern already used in `Guidance/SessionReports/Index.vue`:

- Stat tiles: pending count, issued count (current section)
- `AppFilterBar` search box (client-side, over student name/infraction)
  above both tables
- Pending table gains a **Subjects** column (from the new `subjects`
  data) so the Registrar sees what the paper form would show before
  issuing
- Issue modal gains: offense count input (label switches by
  `infraction_type` — "Number of day/s" / "min/s" / "class/es"),
  inclusive date range (two date inputs, defaulted to the infraction
  date), attachment type select (None / Medical Certificate / Letter from
  parent-guardian) — file upload stays optional and independent of type
- Issued table: `AppBadge` for Excused/Unexcused instead of raw colored
  text, `AppIconButton` (matching `Guidance/SessionReports` — `label` +
  heroicon slot) replacing today's text "Print"/"Document" links, and the
  pending table's "Issue Slip" button becomes an icon button too
  (`ClipboardDocumentCheckIcon`)
- `PaginationControl` (`PER_PAGE = 15`) on the issued list, replacing
  today's server-side `limit(20)` — the controller returns the full
  section's issued slips, pagination happens client-side per the site's
  documented convention

## Testing

- Feature test: issuing a whole-day absence slip resolves and notifies
  the adviser and every subject teacher whose record was affected that
  date; `notified_user_ids` and `subjects_snapshot` persist correctly.
- Feature test: issuing a `cut_class` slip notifies exactly the one
  asserting subject teacher + the adviser.
- Feature test: a notified subject teacher can `GET` the print route for
  their slip; an unrelated Faculty user gets 403 on the same route.
- Existing attendance-record-sync behavior (already covered by the
  `issue()` transaction) is not expected to change — no new test needed
  there beyond confirming the new fields don't break it.
