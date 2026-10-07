# SCM Manual Overrides — All Non-Grade Data (v2)

Date: 2026-10-07 · Status: v2 draft for review (supersedes the approved v1, which covered attendance counts and discipline cases only) · Module: SCM Documents (`app/Services/SCM`, `app/Http/Controllers/SCM`, `resources/js/Pages/SCM`)

## Problem

SCM packets are computed from live data. For Q1 of SY 2026-27 two upstream workflows were not operational:

- **Admission slips.** `excused_status` is only set by a slip, so every Q1 tardy, absence and cut counts as *unexcused*. That inflates `points = UT×0.2 + UCC×0.5 + UA×1.0`, which drives standing, the Director's List cap (≤7 pts) and every attendance document.
- **Discipline cases.** None were filed, so the Academic & Behavior Summary is empty or wrong.

Standing and the Director's List cap are school-year-to-date, so a Q1 error also poisons Q2–Q4. Beyond those two, the other tabs read other system data that can also be wrong or missing (scholar category from the student record, the "reasons" tables built from teacher remarks).

## Scope

**In scope: every non-grade input that feeds a tab.** Grades (and anything computed only from them) are **not** overridable: they come from the Class Record module and must be corrected there.

### Tab-by-tab analysis

| Tab / document | What it is built from | Override |
|---|---|---|
| **Overview** · Class Profile | scholar category, sex, attendance counts, standing, plus grade-derived rows (Director's List, standard, below, low grades) | Scholar category override (new) and attendance count overrides (flow through). Grade-derived rows follow the grades. |
| **Attendance** · Graph, Summary, Unexcused Summary | monthly ET/UT/ECC/UCC/EA/UA counts and points | Attendance count overrides (flow through, every doc updates). |
| **Attendance** · Infraction Report | counts, plus the "underlying reasons" tables from teacher remarks | Counts flow through; **manual reasons list** per kind (new). |
| **Academics** · Grading Sheet, Low Grade Summary, Low Grade Report, SMCT/GWA | class-record grades | **No override** (grades). Their narrative fields stay editable as today. |
| **Academics** · Director's List | GWA plus the attendance cap plus scholar label | GWA part follows grades; cap follows attendance overrides; scholar label follows the scholar override. No manual include/exclude. |
| **Conduct** · Academic & Behavior Summary | discipline cases | **Manual cases** (from v1). |
| **Conduct** · Anecdotal Report, Character Rating | grade-derived list plus narratives; adviser ratings | Already editable by the adviser; no override needed. |

Design rule: **override the inputs, never the printed outputs.** Overriding a printed cell would let the Class Profile, Attendance Summary and Unexcused Summary disagree with each other. Overriding inputs keeps every document consistent.

### Agreed with the owner (v1, unchanged)

- Override attendance monthly counts (ET, UT, ECC, UCC, EA, UA) per student per month; monthly-count entry, not per-incident.
- Manual discipline cases.
- Who may override: the section's adviser, Administrator and SSD Chief. A reason is mandatory.

### New in v2 (assumptions to confirm)

1. **Scholar category override** per student (City / Regional / None). Feeds the Class Profile city/regional rows and the Director's List scholar column. Keyed by school year and student, so it applies to every quarter. `dormer` is not shown in any document and is not included.
2. **Attendance reasons override** per kind (tardies, absences, cutting) per quarter. A manual list **replaces** the system list for that kind in that quarter; clearing it returns to the system list. Feeds the Attendance Infraction "underlying reasons" tables.
3. **Contextual entry points.** Each document tab that has something adjustable shows an "Adjust data for this document" shortcut that opens the right panel sub-tab. Grade documents show a note that grades come from the Class Record module.

Out of scope: any grade value or grade-derived result, manual include/exclude on the Director's List or low-grade lists, editing or hiding cases already in the Discipline module, overriding `inc_uniform`, the Homeroom Record on Attendance and Punctuality, backfilling admission slips, per-incident reclassification.

## Design

### Data (additive migrations only, blue-green safe)

- `scm_attendance_overrides` — section, school year, student, month `YYYY-MM`, category, value 0–31, reason, updated_by. Unique per cell. Keyed by section/year/month (not packet) so Q1 corrections carry into later YTD standing.
- `scm_manual_cases` — section, school year, student, incident date, offense, status, action taken, reason, created/updated_by. Date-keyed; lands in the quarter containing the date.
- `scm_student_overrides` (new) — school year, student, field (`scholar`), value (`City|Regional|None`), reason, updated_by. Unique per school year/student/field.
- `scm_reason_overrides` (new) — section, school year, quarter, kind (`tardies|absences|cutting`), reason text, count 1–999, justification, updated_by. A kind's rows form one manual list.

### Where overrides apply

All in `ScmDataCollector::collect`, right after the system sources and before totals, points, standing and documents:

- attendance overrides replace the monthly counts and points are recomputed from the `AttendanceSetting` weights;
- manual cases merge into each student's `cases` and the discipline context count;
- the scholar override replaces `scholar` on the student row;
- manual reasons replace the system reasons map for their kind.

A single `ScmOverrideService` owns reading, validating and writing all four. Each applied adjustment is recorded in `adjustments` (`attendance`, `cases`, `profile`, `reasons`) in the view model, with the system value alongside.

### Freeze and audit

- Submit snapshots the adjusted view model including `adjustments`. A submitted, checked or locked packet is immune to later edits. Return-to-draft and unlock rebuild from live data.
- Every write goes through `AuditLogger` with the reason.

### Authorization

`ScmAccess::canOverrideSection`: Administrator, any holder of `scm.packet.lock` (how the codebase identifies the SSD Chief), or the section's adviser. Edits only on draft packets. No new permission, so no post-deploy seeder step.

### UI (`Packet/Show.vue`)

- One collapsible **Adjustments** card with four sub-tabs: **Attendance counts**, **Attendance reasons**, **Student profile** (scholar), **Discipline cases**. It shows an amber "N adjusted" badge when anything is overridden.
- Contextual shortcuts on document tabs: Class Profile and Director's List → Student profile; Attendance Graph/Summary/Unexcused → Attendance counts; Infraction Report → Attendance reasons; Academic & Behavior → Discipline cases. Grade documents show "Grades come from the Class Record module and cannot be adjusted here."
- Non-editors and frozen packets see a read-only list of the adjustments.
- Printed packet: a final **Adjustments to System Data** page (full-packet PDF only) and an **Adjustments** Excel sheet, covering all four kinds with system value, adjusted value and reason.

### Validation and edge cases

- Student must be on the section's roster for that school year. Months run from the school-year start through the packet quarter's end. Counts 0–31; reasons-list counts 1–999; case dates inside the quarter.
- A reason (or justification) is mandatory whenever a value is set. Resetting a non-existing override is a silent no-op.
- Overrides on withdrawn students are ignored. Snapshots from before this feature have no `adjustments` key and still render.

### Testing

Per kind: override changes the derived numbers (points/standing, scholar split, reasons tables, behavior summary); carry-forward where keyed by year (counts, scholar) and quarter isolation where keyed by quarter (reasons, cases); snapshot frozen against later edits; authorization (adviser of another section 403, read-only roles 403, SSD Chief and Administrator allowed, frozen 422); validation failures 422; appendix partial, PDF and Excel contain the adjustments and treat user text as literal strings; legacy snapshots render.

## Risks

- Overrides are trusted input by design. Mitigations: mandatory reasons, audit log, adjusted badge, appendix page.
- SCM numbers can differ from the Homeroom monthly report for overridden months; the reason text and appendix explain this.
- Replacing (not merging) the reasons list means a partially filled manual list hides system reasons for that kind. The UI shows the system list beside the editable one to make this visible.
- The pre-existing deferred issue that checkers could create packets for any section is unchanged.
