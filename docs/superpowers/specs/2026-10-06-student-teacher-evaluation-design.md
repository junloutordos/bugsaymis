# Student Evaluation of Teaching Performance — Design

Date: 2026-10-06 · Status: awaiting spec review · Form: PSHS-00-F-CID-17 Ver02 Rev1 · Filing code: R-13-CID-206

## Goal
Replace the Google Forms + Excel process with an in-app module. Students evaluate each of their subject teachers once per evaluation period (once per semester, or twice a year, as the CID schedules), supervised in the computer laboratory, through `/student-portal`. The CID opens and closes the period and monitors completion. After the period closes the system consolidates the results into the three CID reports, the CID reviews and releases them, and each teacher receives their copy in-app and by email. The module then carries the follow-up in the CID process flow (post-evaluation conference, improvement plan, monitoring, filing with a copy to HRMU).

## Decisions confirmed by the user (2026-10-06)
1. AUHs can see their own unit's results (after release).
2. Supervision is procedural: the CID's open/close plus a proctor in the lab. No proctor sessions, access codes or IP gating.
3. Process-flow Steps 4–6 are in scope.
4. Start fresh: no import of SY 2025-2026 results.

## Assumptions (not yet confirmed)
- **Anonymity:** teachers, AUHs and the CID never see which student gave which rating or comment. The CID sees only who has/hasn't finished.
- **Small-class safeguard:** when a teacher-subject has fewer than 5 respondents, comments are visible to the CID only (not teachers/AUH). Threshold is a config value.
- **Comments are moderated** (CID can hide) before release; AI-written remarks are drafts the CID must edit/approve.
- **Overall mean across subjects is respondent-weighted.** The Ganzon sample (4.77 and 4.87 → 4.80) is not the plain average (4.82), so it is inferred to be weighted; verify against real counts during planning.
- **Official section names come from the form** (CID-17), not the consolidated sheet's abbreviated column headers.
- Release is per teacher-subject result and can be done in bulk.

## Scoring (verified against the Ganzon STEM Research 1 sample)
- 21 items, 6 sections, scale 5–1 (Outstanding … Poor).
- Section weights 3/3/5/4/4/2 = item counts, so GWA = mean of all items = Σ(section mean × weight) / 21. Check: (4.74·3 + 4.77·3 + 4.77·5 + 4.77·4 + 4.77·4 + 4.80·2) / 21 = 4.77 ✓.
- Aggregation unit: **teacher × subject × grade level**, pooled across sections, with a per-section breakdown retained.
- Display rounding: 2 decimals; compute on unrounded values.

## Architecture
Standalone module, additive tables only (blue-green safe). Controllers thin; logic in `app/Services/TeacherEvaluation/`.

### Data model (all new)
| Table | Purpose |
|---|---|
| `teacher_eval_forms` | `code`, `version`, `revision_date`, `status` (draft/published), `locked_at` |
| `teacher_eval_sections` | `form_id`, `number`, `title`, `weight`, `sort_order` |
| `teacher_eval_items` | `section_id`, `number`, `text`, `sort_order` |
| `teacher_eval_periods` | `school_year_id`, `academic_term_id`, `name`, `form_id`, planned `opens_on`/`closes_on` (informational), `status` (draft/open/closed/finalized), `opened_at/by`, `closed_at/by` |
| `teacher_eval_tasks` | One row per student × (teacher, subject, section): `period_id`, `student_id`, `load_assignment_id`, snapshot `teacher_id/subject_id/section_id/grade_level`, `status` (pending/in_progress/submitted/excused), `draft` (json, nulled on submit), `submitted_on` (date only), `excuse_reason`. Unique `(period_id, student_id, load_assignment_id)` |
| `teacher_eval_responses` | **No student column.** `period_id`, snapshot teacher/subject/section/grade, `strengths`, `suggestions`, `comments_hidden` flags + moderator |
| `teacher_eval_response_items` | `response_id`, `item_id`, `score` (1–5) |
| `teacher_eval_results` | Computed per teacher × subject × grade for a period: `respondent_count`, `enrolled_count`, `section_scores` (json), `item_scores` (json), `gwa`, `remarks_positive`, `remarks_suggestions` (AI draft → CID-edited), `remarks_status`, `released_at/by`, `release_version` |
| `teacher_eval_conferences` | Step 4: `result/teacher + period`, `scheduled_at`, `held_at`, `conducted_by`, `auh_id`, `notes`, `teacher_acknowledged_at` |
| `teacher_eval_improvement_plans` | Step 5: `teacher_id`, `period_id`, `status` (draft/agreed/in_progress/completed), `agreed_at`, `auh_id` |
| `teacher_eval_plan_actions` | `plan_id`, `focus_area` (section), `action`, `timeline`, `due_date`, `status`, `completed_at`, `evidence_note` |
| `teacher_eval_filings` | Step 6: `period_id`, `file_code` (R-13-CID-206), `filed_at`, `filed_by`, `hrmu_copy_sent_at`, `packet_s3_key` |

**Anonymity mechanism.** `tasks` records *that* a student finished; `responses` records *what was said*; nothing links them. Answers are held in `tasks.draft` until submit, then written to `responses` and the draft is nulled in one transaction. `submitted_on` is date-only so ordering/timestamps cannot be used to correlate a task to a response. The schema is asserted in a test (no student/user FK on response tables).

### Task generation
- On **Open**, the system generates tasks from the period's term teaching assignments (`load_assignments.assignment_type = 'teaching'`, `academic_term_id`), expanded to students.
- Rosters come from `student_enrollments` (status enrolled, scoped by school year + section) — **not** the `section_students` mirror — and reuse `ClassRecordRosterService` so electives and science-core subjects only reach students who actually take them.
- **Sync** (button, idempotent): adds tasks for new assignments/transfers, removes *pending* tasks that no longer apply (teacher changed, student withdrawn), never touches submitted tasks.
- Task rows snapshot teacher/subject/section, so later load changes don't rewrite history.

### Period lifecycle
`draft → open → closed → finalized`
- Open: generate tasks; students can submit. Dates are shown to students as the scheduled window; state changes are manual.
- Close: gate listing incomplete students; CID may close anyway (remaining tasks stay `pending` = missed). CID may **excuse** a task (absent/withdrawn/exempt) with a reason; excused tasks count as done. A closed period can be reopened until finalized (e.g. make-up sessions).
- Finalize: freezes responses, computes `teacher_eval_results`. Moderation and remarks editing continue until release; scores are frozen.

### Student experience (`/student-portal`)
- Dashboard card appears only while a period is open and tasks are pending.
- `StudentPortal/TeacherEvaluation/Index.vue`: one card per teacher-subject with status and a "3 of 8 teachers" progress.
- `StudentPortal/TeacherEvaluation/Form.vue`: wizard — instructions + anonymity notice → six section steps (large 1–5 targets with adjectival labels; keyboard 1–5 and arrow navigation for lab speed) → strengths/suggestions (optional) → review → submit. Autosave per answer (axios JSON PUT; no multipart). All 21 items required; submit locks the task.
- Route group inside the existing `student.portal` middleware; every task lookup is scoped to the session student (no IDOR). Student identity from `session('student_pisaysystemID')` as in `PraiseSurveyController`.
- Web only (AtlasGo out of scope: evaluation is supervised in the lab).

### CID workspace (AdminLayout)
- **Periods**: list + create/edit; period page with tabs:
  - *Overview* — completion KPIs, by grade level, by day.
  - *Monitoring* — section × teacher completion matrix; pending-student list with filters; excuse/unexcuse; Sync; export completion report.
  - *Results* — per teacher-subject GWA, respondent counts, section means, below-threshold flags.
  - *Comments* — moderation queue (hide/unhide, flag).
  - *Remarks* — AI draft per result, editable, approve.
  - *Release* — per-result or bulk release, re-release (versioned), status per teacher.
  - *Follow-up* — conferences, plans, filing (Phase B).
- **Forms**: view published form, clone to draft, edit items; a form used by any period is locked.

### Release
Release does, in one queued job per teacher: notify in-app, send email with the teacher's PDF packet, make results visible on the teacher's page. Nothing is visible to teachers/AUHs before release. Email uses the existing base layout and attaches the PDF (mirroring `CoaIssuedMail`); enqueue from a queued job, not synchronously.

### Teacher and AUH views
- **My Evaluations** (any Faculty with released results): per period, per subject — section means, GWA, moderated comments, remarks, PDF download; conference notes and improvement plan with acknowledge/comment.
- **Unit Results** (AUH): results of teachers in their unit, post-release, with unit average and improvement-plan authoring/progress (Step 5–6). Teacher→unit/AUH resolution reuses `IPCRWorkflowService::academicUnitHeadFor()` (the resolver used by IPCR/DTR/Leave), **not** `subjects.academic_unit_id`, which is not synced.

### Reports (mPDF, `sys_get_temp_dir()` tempDir; PSHS-CRC letterhead; no purple/indigo; plain print layout like the CID's own sheets)
1. **Result of Teaching Performance Evaluation by Students** — per teacher-subject-grade: 21 item means, section averages, GWA, strengths and suggestions (moderated).
2. **Summary Result of Teacher's Performance Rating Scale** — per teacher: subject means + overall mean + approved remarks.
3. **Consolidated Summary Report** — landscape, grouped by academic unit: section averages, GWA, positive remarks, suggestions; low ratings highlighted (threshold TBD in planning).
4. **Completion Report** — CID monitoring export.
Excel for reports 2–4. Every export/release/view writes an `AuditLog` entry.

### Remarks drafting
Bedrock (same client factory Dyna uses) drafts "positive remarks" and "suggestions" from moderated comments, handling English/Bisaya/mixed text. Output is stored as a draft; the CID edits and approves. On failure, the CID writes manually. Confirm Dyna's access gating doesn't apply to the client factory during planning.

### Permissions
Seeded via a seeder + one-line ECS command (prod never auto-seeds).
- `cid.teacher-eval.manage` — periods, forms, monitoring, moderation, remarks, release, filing. Administrator, CID Chief, CID Secretary (role to be confirmed/created).
- `cid.teacher-eval.view-unit` — AUH unit results and improvement plans.
- `cid.teacher-eval.view-own` — Faculty: own released results, plan acknowledgement.
Students use portal session scoping, not RBAC.

### Phase B detail (Steps 4–6)
- Step 4: CID Chief schedules/records the conference with the teacher and AUH; teacher acknowledges in-app.
- Step 5: AUH and teacher agree on targeted actions with timelines; plan statuses draft → agreed → in progress → completed; due-date reminders.
- Step 6: AUH/CID record progress; filing under R-13-CID-206 generates a filing packet (PDF to private S3, served via proxy) and sends the HRMU copy (in-app + email). Optional signed-scan attachment uses base64 JSON → S3 (never multipart).

## Delivery
One spec, **two implementation plans**: Plan A (forms, periods, student flow, monitoring, results, moderation, remarks, reports, release, teacher/AUH views) ships first; Plan B (Steps 4–6) follows. Migrations are additive (blue-green safe); the CID-17 form is seeded by an idempotent migration so it exists after deploy without a manual seed step. Version bump decided at release time (a bump re-emails all employees).

## Testing
- Scoring service reproduces the Ganzon fixture (item means → 4.74/4.77/4.77/4.77/4.77/4.80 → GWA 4.77).
- Anonymity schema test; double-submit, cross-student access, closed-period, and below-threshold-comments tests.
- Task generation incl. electives, transfers, withdrawals, Sync idempotency.
- Release job with `Mail::fake()`; **dev `.env` sends real mail** — tests and manual runs must use the log/array mailer.
- PDF/Excel smoke tests; permissions per role incl. AUH unit scoping.
- Student portal UI is Google-login-only in dev: browser verification is done with the owner logged in; no session forging.

## Open items to resolve in the plan (not blockers for this spec)
- Verify respondent-weighted overall mean against real response counts.
- Confirm a "CID Secretary" role exists; create if not.
- Identify the existing in-app notification mechanism and reuse it.
- Low-rating highlight threshold for the consolidated report.
- Sidebar placement (sidebar auto-sorts; follow existing CID group).
