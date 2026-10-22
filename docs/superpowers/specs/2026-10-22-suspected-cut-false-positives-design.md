# Fewer false "suspected cuts" in SCM attendance

Date: 2026-10-22. Origin: ERR-2026-0170 (SCM packet 4, section del Mundo) and the prod diagnostics run that day.

## Why

A "suspected cut" is a class-record row where the subject teacher marked the student **absent** and not excused, while the homeroom record for the same date says **present or tardy**. It counts as an unexcused cutting class (UCC) in every SCM document (`ScmAttendanceSource::cuttingRows`) and is offered to the Registrar as `cutting_suspected` (`AdmissionSlipService`).

Prod, current school year: 372 suspected cuts against 111 real `cut_class` rows. SCM staff zeroed 218 UCC cells by hand; 151 of those touched only suspected cuts. Findings on the 372:

- 367 were marked by hand by a teacher, 5 were auto-synced. This is not a sync bug.
- Four dates hold 46% of them (Aug 18: 77, Sep 15: 41, Sep 10: 28, Aug 25: 26). Probably activity days.
- Six teachers hold 45%.
- For 337 (91%), the homeroom record was created after the subject row. Subject attendance was often taken before homeroom was recorded.

Clinic-slip automation was assessed and dropped: it could cover about 8% of unresolved cuts and the existing teacher flow has been used 0 times.

## Goals

1. Stop activity days from producing suspected cuts.
2. Make the subject teacher resolve a homeroom/subject conflict at the source, so it becomes a recorded fact.
3. Make redundant SCM overrides visible and removable.

## Non-goals / anti-goals

- No change to how a real `cut_class` row (explicitly marked by a teacher) is counted.
- No change to whether an unconfirmed suspected cut counts as unexcused in SCM. That stays as it is today (owner's decision, 2026-10-22).
- No clinic-slip automation. No notifications. No change to the subject row's own Absent count in the class record.
- Anti-goal: silently hiding real cuts. An exemption must be explicit, dated, attributed and reversible.

## Part 1: activity-day exemption

New table `attendance_cut_exemptions`: `date`, `grade_level` (nullable, null = campus-wide), `reason` (string), `created_by`, timestamps; index on `(date, grade_level)`. Additive, so safe for blue-green. It is separate from `school_calendar_events` on purpose: that table closes the whole day (no homeroom, no classes), while an activity day still has homeroom attendance.

Behaviour: on an exempt date (campus-wide, or matching the student's grade level), the **suspected** branch is skipped. Applied in two places that must agree: `ScmAttendanceSource::cuttingRows` (which also feeds `unexcusedDates`) and the suspected query in `AdmissionSlipService`. Asserted `cut_class` rows are unaffected. A frozen packet keeps its snapshot; draft packets pick it up live.

Management: a small list/add/remove page, same permission and roles as the school calendar. Each entry needs a reason. Seeding Aug 18, Sep 15, Sep 10 and Aug 25 is a data step the owner does after confirming what those days were and which grades they covered.

## Part 2: teacher conflict badge in the class-record attendance grid

In `ClassRecordAttendanceController` (the records payload) add the homeroom status for each student and date. In `AttendanceGrid.vue`, show a badge on a cell when: subject status is `absent`, excused status is `n_a`, homeroom status is `present` or `tardy`, and the date is not exempt. Tooltip: "Homeroom says present. Was this a cut, a tardy, or a mistake?" The teacher resolves it with the existing cell editing (Cut Class, Tardy or Present). Once changed, the badge goes away. The clinic and slip excuse flows then apply to the explicit `cut_class` row as today. Read-only: nothing is written by the badge. Past school years and locked quarters stay read-only as they are now.

## Part 3: redundant-override hint in the Attendance counts grid

An override whose value now equals the system value is redundant (31 of 218 zeroed UCC overrides match nothing now). In `AdjustmentsPanel.vue`, mark such cells and add a "Remove N redundant overrides" button that sends the existing save with `value: null`. Frontend only; reuses the endpoint and its reason handling.

## Constraints

- Plain JS Vue, Inertia, Tailwind per project conventions. No FormData uploads involved.
- Migration is a single new table; follows the project's additive-only blue-green rule. Tests run against the scratch DB, never the dev `bugsaymis` database.
- No deploy, push or prod data change without the owner saying so.

## Left to the builder

Table and route names, exact permission string (reuse the school calendar's), and badge styling (status colour, consistent with the grid).

## Calls I made (to check)

- A separate exemption table, not a new `event_type` on the school calendar, because the calendar's helpers treat any event as a closed day.
- The badge does not offer an "absent, left after homeroom" choice: by the current rules that is a cut and can be excused through the clinic or slip flows.
- Part 3 is included because it is small and uses code already shipped today.
