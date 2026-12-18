# IPCR V2 Student-Evaluation Q Propagation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A teacher's finalized CID-17 student evaluation fills the Quality (Q) rating of their IPCR V2 "…Tool by Students" Core row, shown only from Targets Approved onward and frozen once the IPCR is Rated.

**Architecture:** One service (`IpcrV2StudentEvalService`) resolves the value (frozen column first, else live from finalized `teacher_eval_results`), an in-memory overlay sets `quality_rating` on matching items wherever a record is shown/printed, and `IpcrV2WorkflowService::transition()` freezes on Rated and clears on return to Targets Approved. One additive nullable column.

**Tech Stack:** Laravel 12, PHPUnit, Vue 3 (`IpcrV2CoreItemsTable.vue`), mPDF blade `resources/views/ipcr-v2/pdf.blade.php`.

**Spec:** `docs/superpowers/specs/2026-12-18-ipcr-student-teacher-evaluation-propagation-design.md`

## Global Constraints
- Migration is additive only (blue-green): `ipcr_v2_core_items.student_eval_q` nullable `decimal(3,2)`, `->after('quality_rating')`, with `down()`.
- Match the row by `success_indicator` ending `Tool by Students` (case-insensitive, trailing whitespace ignored). Never by label. "by Supervisor" and instructional-materials rows are never touched.
- Visible only when status is NOT one of `New Target`, `For Review`, `Returned for Revision`.
- Use the CID period status `finalized` only (not per-teacher release).
- Read results only from `teacher_eval_results`; never read `teacher_eval_responses` (anonymity).
- Run phpunit one file at a time (shared test DB). Stage files by path; no `git add .`.

## Review Focus
- Teacher with no finalized result / empty Q: cell shows "—", row average not computed from a null.
- Late evaluation re-finalizes the period after IPCR is Rated: frozen value unchanged.
- IPCR returned from Rated to Targets Approved: frozen value cleared, reads live again.
- Teacher with several grade-level results for one subject: respondent-weighted mean, one number.
- Score scale other than 1–5 in the evaluation form: value is converted to the IPCR 1–5 scale (verify in Task 1).

---

### Task 1: Migration, model field, resolver service
**Files:**
- Create: `database/migrations/2026_12_18_120000_add_student_eval_q_to_ipcr_v2_core_items.php`
- Create: `app/Services/IPCRV2/IpcrV2StudentEvalService.php`
- Modify: `app/Models/IPCRV2/IpcrV2CoreItem.php` (add `student_eval_q` to `$fillable`, cast `'student_eval_q' => 'decimal:2'`)
- Test: `tests/Feature/IPCRV2/IpcrV2StudentEvalServiceTest.php`

**Interfaces:**
- Produces: `IpcrV2StudentEvalService::isStudentEvalRow(IpcrV2CoreItem $item): bool`; `::isVisibleStatus(string $status): bool`; `::resolve(IpcrV2CoreItem $item): ?float` (frozen `student_eval_q` if set and status visible, else live; null when hidden/absent); `::liveValue(IpcrV2CoreItem $item): ?float`.

- [ ] **Step 1: Read `Item`/`Form` models and `StudentEvaluationService` to find the maximum score of an evaluation item; record it as the const `SCALE_MAX` used to convert to 1–5 (`value * 5 / SCALE_MAX`; no conversion when it is 5).**
- [ ] **Step 2: Write failing tests** in `IpcrV2StudentEvalServiceTest`: `test_matches_only_by_students_indicator`, `test_hidden_before_targets_approved` (New Target, For Review, Returned for Revision → null), `test_live_value_from_finalized_period_only` (open/closed period → null; finalized → value), `test_respondent_weighted_across_grade_levels` (two `Result` rows, gwa 4.0 ×10 and 3.0 ×30 → 3.25), `test_frozen_value_wins_over_live`, `test_missing_result_returns_null`. Build fixtures with factories/`create()` for `User`, `IPCRRatingPeriod`, `IpcrV2Record`, `IpcrV2CoreItem` (with `employee_function_id` → `EmployeeFunction` whose `load_assignment_id` → `LoadAssignment` with `subject_id`, `academic_term_id`), `Period`, `Result`.
- [ ] **Step 3: Run `php artisan test tests/Feature/IPCRV2/IpcrV2StudentEvalServiceTest.php`; expected FAIL (class missing).**
- [ ] **Step 4: Write the migration and model changes.**
- [ ] **Step 5: Implement the service.** `liveValue`: record user → `$item->employeeFunction->loadAssignment` (subject_id, academic_term_id) → `Period::where('academic_term_id', …)->where('status','finalized')` → `Result::where(period_id, teacher_id = record user, subject_id)` → `ResultService::rollup($results)['overall']` → scale → `round(…, 2)`.
- [ ] **Step 6: Run the test file; expected PASS.**
- [ ] **Step 7: Commit** — `git add database/migrations/2026_12_18_120000_add_student_eval_q_to_ipcr_v2_core_items.php app/Services/IPCRV2/IpcrV2StudentEvalService.php app/Models/IPCRV2/IpcrV2CoreItem.php tests/Feature/IPCRV2/IpcrV2StudentEvalServiceTest.php`

### Task 2: Freeze on Rated, clear on return
**Files:**
- Modify: `app/Services/IPCRV2/IpcrV2WorkflowService.php` (inside `transition()`'s DB transaction, after the status update)
- Test: `tests/Feature/IPCRV2/IpcrV2StudentEvalFreezeTest.php`

**Interfaces:**
- Consumes: `IpcrV2StudentEvalService::resolve/isStudentEvalRow`.
- Produces: `IpcrV2StudentEvalService::freeze(IpcrV2Record $record): void` (writes `student_eval_q` for each matching item using the live value) and `::clear(IpcrV2Record $record): void` (sets null).

- [ ] **Step 1: Write failing tests:** `test_freezes_on_rated`, `test_refinalize_after_rated_does_not_change_value` (change the `Result` gwa after freezing; resolve unchanged), `test_clears_when_returned_to_targets_approved`, `test_no_freeze_for_supervisor_row`.
- [ ] **Step 2: Run the file; expected FAIL.**
- [ ] **Step 3: Implement `freeze`/`clear` in the service and call them from `transition()`: `freeze` when `$to === STATUS_RATED`, `clear` when `$to === STATUS_TARGETS_APPROVED`.**
- [ ] **Step 4: Run the file and `IpcrV2WorkflowServiceTest` (existing workflow tests); expected PASS.**
- [ ] **Step 5: Commit** the three paths.

### Task 3: Show the value everywhere and lock the cell
**Files:**
- Modify: service (add `overlay(IpcrV2Record $record): IpcrV2Record` — sets `quality_rating` in memory via `setAttribute` on matching `coreItems`, and `row_average` = mean of resolved Q, E, T when all three present; never saves)
- Modify: every read site of `coreItems` for display — start from `grep -rn "coreItems" app resources/views` (Employee/DivisionChief/HR/Admin `show()`, `IpcrV2PdfService`, `IpcrV2SummaryService`) and call `overlay()` after loading
- Modify: `app/Http/Controllers/IPCRV2/DivisionChiefIpcrV2Controller.php` `rateCoreItem()` tagged branch: for a student-eval row drop `quality_rating` from validation, abort 422 "The student evaluation result is not available yet." when `resolve()` is null, and compute `row_average` from the resolved Q
- Modify: `resources/js/Components/IPCRV2/IpcrV2CoreItemsTable.vue` (hide the DC Q input for rows flagged `student_eval_row: true`; show the value read-only)
- Test: `tests/Feature/IPCRV2/IpcrV2StudentEvalDisplayTest.php`

- [ ] **Step 1: Write failing tests:** `test_show_page_has_q_at_targets_approved_and_none_at_new_target` (Inertia props), `test_pdf_uses_overlaid_q`, `test_dc_rating_ignores_posted_quality_for_student_eval_row`, `test_dc_rating_422_when_no_result`.
- [ ] **Step 2: Run the file; expected FAIL.**
- [ ] **Step 3: Implement overlay, wire it into each read site, add `student_eval_row` to the item props, update the DC controller branch and the Vue cell.**
- [ ] **Step 4: Run the new file plus `EmployeeIpcrV2ControllerTest`, `DivisionChiefIpcrV2ControllerTest`, `IpcrV2PdfTest` one at a time; expected PASS.**
- [ ] **Step 5: Build the frontend (`docker compose exec php … npm run build` per project recipe) and check the Show page at 390px width.**
- [ ] **Step 6: Commit** by path.

### Task 4: Final verification
- [ ] **Step 1: Run all `tests/Feature/IPCRV2/*` files one at a time; expected all PASS.**
- [ ] **Step 2: Write `docs` nothing further; report results. Do not push or deploy.**

---
Self-review: spec goals map to Tasks 1 (match + scale + term), 2 (freeze/clear), 3 (visibility everywhere + lock). The design said period matching by rating period; the plan uses the row's own load-assignment term, which is the same term the row was generated for (builder-made call, flagged here).
