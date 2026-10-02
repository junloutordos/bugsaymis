# SCM Documents Module — Design Spec

Date: 2026-10-02 · Branch: `devoct2026` · Status: design approved in chat, spec pending review

## 1. Purpose
Generate, review, freeze and print the quarterly **Scholarship Committee Meeting (SCM)** documents for every section (Grade 7–12) of PSHS-CRC from data already in BugSayMis, plus adviser-authored narratives and character ratings. Output: per-document PDF, combined packet PDF, and Excel export mirroring the existing workbook layout.

Source templates (reference only, `~/Downloads/SCM Documents/`): five workbooks, 19 sheets each (G7–8, G9, G10, G11 Q4, G12 Q4).

## 2. Documents produced (per section, per quarter)
| Key | Template sheet | Kind |
|---|---|---|
| `class_profile` | ClassPro | computed |
| `attendance_graph` | AtGraph | computed (monthly counts + Chart.js chart) |
| `attendance_infraction` | AtInfra | computed + reasons histogram (from admission slips / remarks) |
| `attendance_summary` | SAPRep | computed (daily T/CC/A codes per month, perfect-attendance counter, M/F split) |
| `unexcused_summary` | SoUACT | computed (per student, per month, total, standing remark) |
| `grading_sheet` | SoG | computed (subjects per grade level, SMCT avg, GWA, TRUNC) |
| `directors_list` | DL | computed |
| `low_grade_summary` | SoLG | computed |
| `low_grade_report` | LGReports | computed header + grade breakdown; narrative authored (one per student/subject) |
| `smct_gwa_summary` | SoS(SMCT & GWA) | computed list + authored problem/actions |
| `anecdotal_report` | AnecRep | computed list + authored narrative/status |
| `academic_behavior_summary` | SoS(Academic&Behavior) | computed from Discipline cases (nature, frequency, action, status) |
| `character_rating` | Concha | authored (7 traits × indicators, E/VG/NI) + computed E/VG/NI/MODE |
| (inputs) | TRANSMU | grade↔percent table: reuse existing `StanineLookup` / grade tables; no new table |

## 3. Computation rules (verified from template formulas)
- Grade scale: 1.0 best. SMCT average = `TRUNC(Σ(grade×weight)/Σweight, 3)` over the grade level's SMCT subject group. GWA = `TRUNC(Σ(grade×weight)/Σweight, 3)` over all subjects; displayed `TRUNC(GWA, 2)`. Weights are units.
- Director's List: `trunc(GWA, 2)` ≤ 1.50 AND unexcused points ≤ 7, listed alphabetically per sex (verified against the Grade 11 workbook: GWAs 1.45 … 1.50 are listed, 1.52 is not). "Meeting the Standard" is GWA ≤ 2.25 with ≤ 7 unexcused points; "lower than standard" (GWA or SMCT) is > 2.25. Split by `students.schocat` (City / Regional Scholar) and `students.dormer` (Extern / Intern).
- Low grade: any subject grade numerically ≥ threshold (default 2.75; the template says "2.75 or below" meaning performance, on a scale where 1.0 is best). Direction is configurable and confirmed in §11.
- Standing: VLOOKUP on total unexcused (absences + cutting + tardies weighting per template, tardy = 0.2, cutting/absence = 1.0 as in SoUACT): 0–7 Good Standing, 8–12 Probationary, 13+ Termination (admin-editable).
- Perfect attendance = no deduction in any month of the quarter.
- Attendance codes: T/ET/UT, CC/ECC/UCC, A/EA/UA, Inc U from `homeroom_attendance_records` (`status`, `excused_status`, `incomplete_uniform`); excused cutting class additionally from `ClinicExcusedCutClassService`.
- All formulas live in `ScmComputeService` as pure functions, unit-tested against fixtures taken from the G7 and G11 workbooks.

## 4. Data model (additive migrations only, nullable/new tables)
- `scm_packets`: `id`, `section_id`, `school_year_id`, `quarter`, `status` (draft|submitted|checked|locked), `snapshot` (longText JSON, set on submit), `submitted_by/at`, `checked_by/at`, `locked_by/at`, unique(section_id, school_year_id, quarter).
- `scm_subject_groups`: `id`, `school_year_id`, `level_id`, `strand` nullable, `kind` (smct|gwa), `label`. `scm_subject_group_items`: `group_id`, `subject_code`/`label`, `weight`, `sort`. Effective per school year; copy-forward action.
- `scm_standing_rules`: `school_year_id` (null = global), `key`, `value` (`directors_list_gwa` 1.50, `standard_gwa` 2.25, `max_unexcused` 7, `low_grade_threshold` 2.75, `probation_at` 8, `termination_at` 13). Tardy/cutting/absence weights come from the existing homeroom `AttendanceSetting`.
- `scm_character_ratings`: `packet_id`, `student_id`, `trait` (A–G), `indicator` (1–7), `rating` (E|VG|NI); computed counts/MODE derived, not stored.
- `scm_narratives`: `packet_id`, `student_id`, `subject_code` nullable, `kind` (low_grade|anecdotal|smct_gwa), `fields` JSON (observable_signs, reasons, actions_student/teacher/adviser/life_coach/dorm_manager, problem, narrative, status).
- `scm_signatories`: `role_key`, `user_id` nullable, `display_name`, `title`, `sort`, effective-dated. Names snapshotted into `scm_packets.snapshot` on lock. Adviser resolved from section homeroom adviser.
- FK to legacy INT student ids: no DB constraint (matches repo convention).

## 5. Services (`app/Services/SCM/`)
- `ScmDataCollector` — read-only gather: roster (`section_students` is the only source for section reads), grades (ClassRecord), attendance (Homeroom), discipline, guidance/clinic counts, admission-slip reasons.
- `ScmComputeService` — pure computation, no DB.
- `ScmPacketService` — generate, refresh (draft only), submit (snapshot), check, lock, unlock (Administrator, audit-logged).
- `ScmPdfService` — mPDF, `sys_get_temp_dir()` tempDir; one HTML builder per document, following the structure of existing PDF services (no Blade page views for UI), combined-packet mode with letterhead and signature blocks. No purple/indigo in PDFs.
- `ScmExcelService` — PhpSpreadsheet workbook, one sheet per document, mirroring template layout.
- Locked/submitted packets render from `snapshot` only; drafts render live with a "source data changed since refresh" indicator.

## 6. Permissions & workflow
Permissions (`scm.*`, seeded by `SCMPermissionSeeder`): `scm.packet.view`, `scm.packet.edit`, `scm.packet.submit`, `scm.packet.check`, `scm.packet.lock`, `scm.character.edit`, `scm.config.manage`.
- Adviser: edit/submit own section only (section ownership enforced server-side, not just in UI).
- Homeroom Coordinator: view all, check.
- Registrar, ACIDs, CID Chief, Campus Director: view all.
- SSD Chief / Administrator: lock. Unlock = Administrator only.
Controllers thin, return `Inertia::render`, authorize via middleware/`$this->authorize`.

## 7. UI/UX (Vue 3 `<script setup>`, Inertia, Tailwind, Heroicons; plain JS)
- `/scm` **Command Center**: school-year/quarter picker; section × document completion matrix with status chips; counts of students still needing narratives; quick actions.
- `/scm/packets/{packet}` **Workspace**: tab per document; live computed tables with source chips; inline narrative editors and character-rating grid with "needs narrative" flags; PDF/Excel/combined buttons; status stepper and actions per role.
- `/scm/settings`: SMCT/GWA subject groups, standing rules, signatories (permission `scm.config.manage`).
- Print preview matches PDF. Indigo-dominant minimal palette; no gradient-accent text/glassmorphism. Philippine locale for dates; JSON (not multipart) for any upload.
- Sidebar entry auto-sorts per existing convention.

## 8. Error handling & edge cases
- Section with no class record for a quarter: document shows "No data" with source link, packet cannot be submitted until acknowledged.
- Student withdrawn mid-quarter: included per roster-as-of rules in `section_students`/`StudentSectionResolver`; flagged on the sheet.
- Grade-level/strand with no subject group configured: generation blocked with a pointer to Settings.
- Refresh after submit is rejected (422), like `MonthlyReportService`.

## 9. Testing
- Unit: `ScmComputeService` against G7 (Opal) and G11 (Mercury) workbook fixtures (SMCT, GWA, standing, perfect attendance, Director's List).
- Feature: permissions & section ownership, status transitions, snapshot immutability, PDF and Excel generation smoke tests, settings CRUD.
- Dev DB `bugsaymis_test` is shared: poll `SHOW PROCESSLIST` and retry; never drop it.

## 10. Phasing (each shippable)
1. Foundation: migrations, config (subject groups/rules/signatories), collector, compute, packet service, Command Center + workspace shell; Class Profile, Attendance Graph/Infraction/Summary, Unexcused Summary.
2. Academic: Grading Sheet, Director's List, Low Grade Summary, SMCT & GWA Summary, narrative editors, Low Grade Report.
3. Behavior: Anecdotal Report, Academic & Behavior Summary, Character Rating, combined packet PDF, Excel export.
4. Review workflow polish: Coordinator matrix, check/lock/unlock, audit log.

## 10a. Guidance data (added after review)
`guidance_consultations.requestor_id` holds `students.id` when `consultation_type` is `student` or `referred`; session reports link via `consultation_id`. Only metadata (date, type, referral category, status, session-report-exists) is read, shown as workspace context behind `scm.guidance.context`, and never printed or exported. `concern`, `description`, `intervention`, `counselor_notes` and `difficulties_presented` are never read. Advisers may cite a referral in their own narrative via an "Insert" helper.

## 10b. Implementation notes that supersede earlier wording
Roster = `student_enrollments` via the homeroom `RosterService` (not `section_students`); adviser scope = `AdvisoryScheduleScopeService` (a grade-wide coordinator can view but not edit); one generic table spec (`ScmDocumentTables`) feeds the screen, PDF and Excel. See the implementation plan's "Deviations" list.

## 11. Open items to confirm during implementation
- Low grade is taken as numeric grade ≥ 2.75 (template: "2.75 or below" on a scale where 1.0 is best) — confirm with the Registrar. Confirm the 7-unexcused cap also applies to the Director's List (the workbook states it only for "Meeting the Standard").
- Whether `students.schocat` codes map cleanly to City/Regional for all rows (derive via `shortScholarCode`).
- Source of "underlying reasons" for tardies/absences beyond admission-slip `reason` / record `remarks`.
