---
name: class-record-module-notes
description: Gotchas and conventions for the Class Record module (class-records.*) — grade computation, school-year locking, CSV import. Use when working on class records, running grades, or grade PDFs.
---

- `GradeComputationService` — pure PHP, no DB calls; JS mirror in `resources/js/Utils/ClassRecord/gradeUtils.js`
- Running grade: Q2–Q4 uses `floor((current × 2/3) + (previous × 1/3))` — floor, not round
- School year lock: records from past `SchoolYear` are fully read-only; guard on all editing endpoints
- CSV import: parsed client-side via FileReader → JSON POST → `students/import` endpoint; avoids Cloudflare WAF
- `school_year_id` FK on `class_records` → `school_years.id`; backfilled by matching `school_years.name`
- At-risk row highlights (red/orange/amber) in `ScoreGrid.vue` based on running grade
- No Final Grades tab (removed Oct 2026): under V2 (SY 2026-27+) the Q4 running grade IS the annual grade. The registrar transcript (`StudentTranscriptService`) takes quarter grades from `ClassRecordQuarterGradesService::computeAll()` so it uses each quarter's own grading option; compliance subjects (VE) store only the SY remark with `final_ge` null (out of GWA/failed count). Legacy years still average the four running grades.
- Copy assessments from previous quarter: `ClassRecordAssessmentController` copy endpoint
- PDF export: `ClassRecordPdfService` — A3 landscape via mPDF, stanine legend footer

## Quarterly approval (replaces the record-level sign-off)
- Each quarter is approved on its own: teacher submits → AUH → ACIDAA (when assigned) → CID Chief, every stage PIN-signed. State machine: `QuarterApprovalService`; rows in `class_record_quarter_approvals` (one per submission/unlock cycle, `type` = submission|unlock). `class_records.status` is now only a derived summary.
- Submitting locks the quarter (`class_record_quarters.is_locked` is the single enforced flag — every write path checks it; the old manual Lock button is gone, `quarters.lock` returns 410). Only an approved unlock request, or an admin emergency unlock (reason required, logged), reopens it; unlocking Qn also reopens every later locked quarter and cancels any of them still in review. After an unlock the teacher resubmits as the next cycle through the full chain.
- Submit opens on the quarter's `end_date` in `school_year_quarters` (WAT quarter calendar); no end date = not gated.
- Approvers are snapshotted at submit (`auh_user_id`/`acidaa_user_id`), CID Chief is by role; an unassigned AUH stage is visible to Administrator/CID Chief, and an admin can reassign it.
- The record page reads the `panel` prop (`QuarterApprovalService::panel()`); the list reads `quarter_states` (`stateMap()`, no N+1). The Approval Inbox types are `class_record_quarters` and `class_record_unlock_requests`; approve/decline delegate to the same service.
- Exports print the quarter's own approval signatures only while it stands (in review, or approved and still locked); verify URL type `class-record-quarter`. Record-level footer logic remains for never-submitted and backfilled (`legacy_record_signoff`) quarters.
- `class-records:backfill-quarter-approvals --dry-run` carries old "submitted" records over as a Q1 submission at their current stage. `class-records:send-approval-reminders` runs daily 06:45 (teacher reminder every 3 days after quarter end, approver after 2 days, escalation to CID Chief + ACIDAA after 5; Monitor shows last run).
- The record-level endpoints (`class-records.submit`, `.check`, `.check-auh`, `.check-acidaa`) are retired shims: `submit` returns 410, the check endpoints act only when exactly one quarter approval is open. Remove them in a later release.
- Tests: `Tests\Feature\ClassRecord\QuarterApproval*Test`. A single phpunit run of the whole ClassRecord suite dies on `ini_set('memory_limit','256M')` in the ILA/WAT code — run it in batches (exclude WeeklyAssessmentTracker|ClassRecordIla|ClassRecordGradingV2|ClassRecordFooter, then those separately).

