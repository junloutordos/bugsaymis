# Fewer False Suspected Cuts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stop activity days from producing suspected cuts, let subject teachers see and resolve homeroom/subject conflicts, and let SCM staff clear redundant attendance overrides.

**Architecture:** One new table (`attendance_cut_exemptions`) with a single query-scope helper used by both places that infer suspected cuts (SCM source and the Registrar slip list). A read-only `homeroom_conflict` flag is added to the class-record attendance payload and rendered as a badge. Redundant-override cleanup is frontend-only on top of the existing save endpoint.

**Tech Stack:** Laravel 12 / PHP 8.4, Vue 3 `<script setup>` + Inertia 2 + Tailwind 3, PHPUnit against the scratch DB `bugsaymis_test`.

**Spec:** `docs/superpowers/specs/2026-10-22-suspected-cut-false-positives-design.md`

## Global Constraints

- Run tests only via: `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true php artisan test <path>"` (uses `bugsaymis_test`, never the dev `bugsaymis` DB).
- Migrations are additive only (blue-green). One new table, nothing dropped or altered.
- Real `cut_class` rows (teacher-marked) are never affected by an exemption; only the suspected branch is.
- Unconfirmed suspected cuts keep counting as unexcused in SCM when no exemption applies (owner decision 2026-10-22).
- Plain JS Vue, Tailwind conventions from CLAUDE.md, no `FormData`. Heroicons from `@heroicons/vue/24/outline`.
- Stage files by name; never `git add -A`. Do not push, merge or deploy. Do not enter the prod exemption dates (owner does that).
- Commit trailer on every commit: `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01VfRund41EGZt9RzMSozudU`.

## Review Focus

- Exemption scoped to grade 8 must not suppress a suspected cut in a grade 7 section (test in Task 2).
- An exemption must not hide a `cut_class` row on the same date (test in Task 2).
- A campus-wide and a grade exemption on the same date together must not change results or error (test in Task 2).
- The badge must not appear when there is no homeroom record that day, or when homeroom is absent (test in Task 4).
- The "remove redundant overrides" control must not appear when the panel is read-only or no override is redundant (verified in Task 5 by dev check).

---

### Task 1: Redundant-override cleanup in Attendance counts grid (spec Part 3)

**Files:**
- Modify: `resources/js/Pages/SCM/components/AdjustmentsPanel.vue`

**Interfaces:**
- Consumes: existing `props.panel.overrides` (`"sid|YYYY-MM|CAT" => {value, reason}`), `system(sid, month, cat)`, `overridden(sid, month, cat)`, `send('put', 'scm.packets.adjustments.attendance', props.packetId, { reason, changes })`, `props.editable`.
- Produces: `redundant` computed (list of `{student_id, month, category}`), `removeRedundant()`.

- [ ] **Step 1: Add `redundant` computed** returning every override whose `value` equals `system(...)` for its student, month and category. Iterate `props.panel.overrides` keys (`sid|month|cat`).
- [ ] **Step 2: Add `removeRedundant()`** that posts `changes` of `{student_id, month, category, value: null}` for each redundant entry, through the existing `send(...)`; no reason required (all values null).
- [ ] **Step 3: In the attendance tab**, above the grid and only when `editable && redundant.length`, show "N override(s) now match the system value." with a ghost button "Remove N redundant overrides" calling `removeRedundant`. Mark those cells with a dashed slate border and tooltip suffix " · matches system, can be removed" (extend `cellTitle`/`cellClass`).
- [ ] **Step 4: Verify** compile with `npx vite build --outDir /private/tmp/claude-501/err0170/vite-out --emptyOutDir`; expect `✓ built`. In dev with a stub, confirm the button is absent when `editable` is false.
- [ ] **Step 5: Commit** `git add resources/js/Pages/SCM/components/AdjustmentsPanel.vue` — message `feat(scm): flag and remove redundant attendance overrides`.

---

### Task 2: Exemption table and suspected-cut suppression (spec Part 1, core)

**Files:**
- Create: `database/migrations/2026_10_22_150000_create_attendance_cut_exemptions_table.php`
- Create: `app/Models/HomeroomAttendance/AttendanceCutExemption.php`
- Modify: `app/Services/SCM/ScmAttendanceSource.php` (suspected branch in `cuttingRows`)
- Modify: `app/Services/HomeroomAttendance/AdmissionSlipService.php` (`pendingSuspectedCuttingInstances`, ~line 148)
- Test: `tests/Feature/SCM/ScmAttendanceSourceTest.php`, `tests/Feature/HomeroomAttendance/PendingForStudentTest.php`

**Interfaces:**
- Produces: table `attendance_cut_exemptions(id, date, grade_level tinyint nullable, reason string, created_by FK users, timestamps; index (date, grade_level))`.
- Produces: `AttendanceCutExemption::excludeFrom(\Illuminate\Database\Query\Builder $q): \Illuminate\Database\Query\Builder` — adds a `whereNotExists` on `attendance_cut_exemptions e` joined to `sections s` where `e.date = cad.date AND s.id = cr.section_id AND (e.grade_level IS NULL OR e.grade_level = s.levelid)`. The query must already alias `class_record_attendance_dates` as `cad` and `class_records` as `cr`.
- Produces: `AttendanceCutExemption::forDate(string $date, int $gradeLevel): bool` for single-cell checks (used by Task 4).
- Model: `$fillable = ['date','grade_level','reason','created_by']`, `date` cast to `date:Y-m-d`.

- [ ] **Step 1: Write failing tests** in `ScmAttendanceSourceTest`:
  - `test_exemption_suppresses_a_suspected_cut_on_that_date`: suspected cut on 2026-08-05 (as in the existing cutting test), campus-wide exemption for 2026-08-05 → `forQuarter()[$sid]['2026-08']['UCC'] ?? 0` is `0`.
  - `test_grade_exemption_only_applies_to_its_grade`: section is grade 7; exemption `grade_level = 8` on the date → UCC still `1`; exemption `grade_level = 7` → `0`.
  - `test_exemption_never_hides_an_asserted_cut_class`: `cut_class`/`n_a` row on an exempt date still gives UCC `1`.
  - `test_campus_and_grade_exemptions_on_the_same_date_do_not_duplicate_or_error`: both present → UCC `0`, no exception, `unexcusedDates(...)` has no UCC key for that month.
- [ ] **Step 2: Write failing test** in `PendingForStudentTest` (or the closest existing file covering `cutting_suspected`): a suspected cut on an exempt date is absent from the pending list; the same row on a non-exempt date is present.
- [ ] **Step 3: Run** the new tests; expect FAIL (table/class missing).
- [ ] **Step 4: Create migration and model** as specified in Interfaces; `down()` drops the table.
- [ ] **Step 5: Apply `excludeFrom`** to the `$suspected` query in `ScmAttendanceSource::cuttingRows` and to the query in `pendingSuspectedCuttingInstances`. Do not touch the asserted `cut_class` queries.
- [ ] **Step 6: Run** `tests/Feature/SCM/ScmAttendanceSourceTest.php tests/Feature/HomeroomAttendance`; expect PASS (existing tests unchanged).
- [ ] **Step 7: Commit** the migration, model, both services and both tests by name — `feat(attendance): activity-day exemptions suppress suspected cuts`.

---

### Task 3: Manage exemptions on the academic calendar page (spec Part 1, UI)

**Files:**
- Create: `app/Http/Controllers/AttendanceCutExemptionController.php`
- Modify: `routes/cid.php` (inside the existing `permission:academic-calendar.manage` group, prefix `academic-calendar`)
- Modify: `app/Http/Controllers/SchoolCalendarController.php` (`index` passes `exemptions`)
- Modify: `resources/js/Pages/SchoolCalendar/Index.vue`
- Test: `tests/Feature/AttendanceCutExemptionTest.php`

**Interfaces:**
- Consumes: `AttendanceCutExemption` from Task 2.
- Produces: routes `academic-calendar.exemptions.store` (POST `/academic-calendar/exemptions`) and `academic-calendar.exemptions.destroy` (DELETE `/academic-calendar/exemptions/{exemption}`); Inertia prop `exemptions: [{id, date, grade_level, reason}]` for the selected year, ordered by date.
- `store` validation: `date` required date, `grade_level` nullable integer 7–12, `reason` required string max 255; sets `created_by` to the auth user; `back()->with('success', ...)`.

- [ ] **Step 1: Write failing tests**: a user with `academic-calendar.manage` can store and destroy; a user without it gets 403 on both; `store` without `reason` returns a validation error; `index` includes `exemptions` for the year.
- [ ] **Step 2: Run** the new test file; expect FAIL.
- [ ] **Step 3: Add controller, routes (place the two exemption routes before `/{event}`), and the `exemptions` prop** in `SchoolCalendarController::index`.
- [ ] **Step 4: Add a second panel to `SchoolCalendar/Index.vue`**, titled "Activity days (no suspected cuts)", with a one-line explanation, a list (date en-PH long format, grade or "All grades", reason, remove button) and an add form (date, grade select with "All grades", reason). Use `useForm` and the CLAUDE.md input and button classes.
- [ ] **Step 5: Run** the tests; expect PASS. Run the Vite compile check as in Task 1.
- [ ] **Step 6: Commit** by name — `feat(attendance): manage activity-day exemptions on the academic calendar`.

---

### Task 4: Teacher conflict badge in the class-record attendance grid (spec Part 2)

**Files:**
- Modify: `app/Http/Controllers/ClassRecord/ClassRecordAttendanceController.php` (the records payload, ~lines 108–140)
- Modify: `resources/js/Pages/ClassRecord/components/AttendanceGrid.vue`
- Test: `tests/Feature/ClassRecord/ClassRecordAttendanceControllerTest.php`

**Interfaces:**
- Consumes: `AttendanceCutExemption::forDate(string $date, int $gradeLevel): bool` from Task 2.
- Produces: each record in the payload gains `homeroom_conflict: bool`, true only when `status = 'absent'`, `excused_status = 'n_a'`, the student has a `homeroom_attendance_records` row for that date in the class record's section with status `present` or `tardy`, and the date is not exempt for the section's `levelid`.
- Produces: `hasHomeroomConflict(studentId, dateId): boolean` in `AttendanceGrid.vue`.

- [ ] **Step 1: Write failing tests** against the records endpoint: conflict true for absent/`n_a` with homeroom present; true with homeroom tardy; false with homeroom absent; false when no homeroom row exists that day; false when the date is exempt; false when the subject row is `cut_class` or already excused.
- [ ] **Step 2: Run** the new tests; expect FAIL.
- [ ] **Step 3: Compute the flag server-side** with one homeroom query for the section, the listed dates and the roster's student ids (no per-record query), plus one exemption lookup per date for the section's `levelid`.
- [ ] **Step 4: Render the badge** in the date cell of `AttendanceGrid.vue` when `hasHomeroomConflict`: small rose dot or "!" marker with title "Homeroom says present. Was this a cut, a tardy, or a mistake?". It must not change cell click behaviour; the teacher edits through the existing controls.
- [ ] **Step 5: Run** the controller tests and the Vite compile check; expect PASS and `✓ built`.
- [ ] **Step 6: Commit** by name — `feat(class-record): flag subject-absent vs homeroom-present conflicts for the teacher`.

---

## Final check (after Task 4)

- [ ] Run `tests/Feature/SCM tests/Unit/SCM tests/Feature/HomeroomAttendance tests/Feature/ClassRecord/ClassRecordAttendanceControllerTest.php`. The 3 known failures in `ScmClassRecordWiringTest` (`1.25` vs `1.57`) fail on the base commit too and are out of scope; any other failure is a regression.
