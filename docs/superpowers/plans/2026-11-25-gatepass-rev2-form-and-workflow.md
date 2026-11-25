# Gate Pass: Rev2 Form (PDF) + QMS 4.10 Workflow Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Print Gate Passes as a PDF on the controlled form that was in force on the pass date (Rev1 up to 2026-10-25, Rev2 from 2026-10-26), and change the approval workflow to QMS 4.10 (Unit Head recommends → Division Chief approves; Campus Director only for a Division Chief's own request; HR checks and files).

**Architecture:** A `GatePassForm` registry picks the form revision from `gatepass_date`. One mPDF render path with two Blade templates. The workflow reuses the existing statuses and adds only a Unit Head stage in front: `Unit Head Pending` → `Pending` (awaiting Division Chief) → `Approved` (final). The existing `Division Approved` → `OCD Approved` path stays, now used only for requests by Division Chiefs/OCD staff and for in-flight legacy rows. Final statuses `Approved` and `OCD Approved` are already accepted by DTR sync, HR dashboard and Dyna, so those need no change.

**Tech Stack:** Laravel 12, PHP 8.4, mPDF 8 (`sys_get_temp_dir()` tempDir), Inertia + Vue 3, PHPUnit.

**Spec:** the design approved in conversation 2026-11-25, summarised under "Approved design" below.

## Approved design (spec)
- Form: source of truth `~/Downloads/Gate Pass/PSHS-00-F-HRU-16 Rev2 Assignment Slip_Employee Gate Pass.pdf`, procedure screenshots QMS 4.10 in the same folder.
- Rule: gate pass dated `<= 2026-10-25` prints Rev1 (footer `PSHS-00-F-HRU-16-Ver02-Rev1-10/18/20`); `>= 2026-10-26` or empty/unparseable date prints Rev2 (footer `PSHS-00-F-HRU-16-Ver02-Rev2-10/25/26`).
- Print becomes a PDF: ONE A4 page, upper half the Gate Pass slip, lower half the Certificate of Appearance (as the old print). Print button becomes "PDF".
- Rev2 slip blocks: Requested by (Employee), Recommending Approval (Unit Head), Approved (Division Chief / CD / ED, whoever signed). CAMPUS line blank as on the form. Typos corrected ("Official Business", "transacted"). Control No. and QR kept small in the footer for traceability.
- Workflow: Unit Head recommends if the employee has one; no Unit Head, or requester is the Unit Head → Division Chief approves (final). Requester is a Division Chief or in the OCD division → Campus Director approves (final). Campus Director no longer approves ordinary staff. Applies from deployment; rows already `Division Approved` finish via the OCD route.
- Phase 3: HR "Check & file" records actual time out/in (existing columns), who checked and when. No Guard screen.
- Cancellation flow unchanged.

## Amendment (user, 2026-11-25 14:28)
The date cutover is replaced: **Rev2 applies to every gate pass filed after this release is deployed; every pass filed before it keeps Rev1.** Implemented as a `gatepass.form_rev` stamp (migration `2026_11_25_100050` backfills existing rows to `rev1`; `store()` stamps `rev2`; an unstamped row reads as Rev1). `GatePassForm::forRevision(?string)` replaces `forDate`. Anything above that mentions the 2026-10-26 date or `forDate` is superseded.

## Global Constraints
- Controlled-document footer strings exactly as above. Cutover date `2026-10-26` lives in one constant.
- PDFs: mPDF only, `tempDir = sys_get_temp_dir()`; no flexbox, no JS, no CSS zoom (mPDF ignores them); images as data URIs.
- Migrations additive and nullable only (blue-green); each has `down()`; `->after()` used.
- No `FormData`/multipart; no `disk('public')`; routes by name; no TypeScript.
- Never `git add -A`; stage by path. Work on branch `devoct2026`. Do not push or deploy.
- Tests: quiet phpunit recipe (private scratch DB), one phpunit run at a time (memory: test_run_recipe, phpunit_one_at_a_time).
- Philippine locale for dates.

## Review Focus
- Pass with empty/garbage `gatepass_date` → Rev2, never a 500.
- Pass dated exactly 2026-10-25 → Rev1; 2026-10-26 → Rev2.
- Legacy `Office Time` type still ticks "Official Time" box on both forms.
- Requester is their own Unit Head, or Unit Head is inactive → skips to Division Chief.
- Unit Head cannot approve their own pass (NoSelfApproval); wrong user gets 403.
- Wrong signing PIN does not change status (check PIN before status, as OCD in-app does).
- A row already `Division Approved` (legacy) still completes through the OCD route and prints.
- Very long purpose/destination still fits one A4 page (OnePageFitter).

---

## File Structure
- Create `app/Support/GatePassForm.php` — form revision registry.
- Create `app/Services/HR/GatePassUnitHeadResolver.php` — who is this employee's Unit Head.
- Create `resources/views/hr/gatepass_pdf_rev1.blade.php`, `resources/views/hr/gatepass_pdf_rev2.blade.php` — mPDF-safe templates.
- Create `app/Services/HR/GatePassPdfService.php` — builds data + renders PDF bytes.
- Create `database/migrations/2026_11_25_100000_add_unit_head_stage_to_gatepass_table.php`, `2026_11_25_100100_add_hr_check_to_gatepass_table.php`.
- Modify `app/Models/GatePass.php`, `app/Http/Controllers/HumanResource/GatePassController.php`, `routes/web.php`, `app/Services/HR/GatePassPresenter.php`, `app/Services/ApprovalInboxService.php`, `app/Http/Controllers/ApprovalInboxController.php`, `resources/js/Pages/HumanResource/GatePass/Index.vue`, `resources/js/Components/GatePass/GatePassDetails.vue`, mail views/classes that name approvers.
- Tests: `tests/Unit/GatePassFormTest.php`, `tests/Feature/GatePass/GatePassPdfTest.php`, `GatePassWorkflowTest.php`, `GatePassHrCheckTest.php`.

---

## PHASE 1 — Form + PDF

### Task 1: GatePassForm registry
**Files:** Create `app/Support/GatePassForm.php`; Test `tests/Unit/GatePassFormTest.php`
**Interfaces:** Produces `GatePassForm::forDate(?string $gatepassDate): array{rev:string,footer:string,view:string}`; const `REV2_EFFECTIVE = '2026-10-26'`.
- [ ] **Step 1: Failing tests** `test_2026_10_25_is_rev1`, `test_2026_10_26_is_rev2`, `test_empty_and_garbage_dates_are_rev2` asserting `forDate(...)['rev']` and the two exact footer strings; `view` is `hr.gatepass_pdf_rev1` / `hr.gatepass_pdf_rev2`.
- [ ] **Step 2:** Run `phpunit tests/Unit/GatePassFormTest.php` → FAIL (class missing).
- [ ] **Step 3:** Implement with `Carbon::parse` guarded by try/catch.
- [ ] **Step 4:** Run → PASS. **Step 5:** Commit `feat(gatepass): form revision registry`.

### Task 2: PDF service, templates, route, button
**Files:** Create `GatePassPdfService.php`, the two Blade templates; Modify controller (`printView` → `pdf`), `routes/web.php`, `Index.vue` (~line 688 `window.open(.../print)`); Test `GatePassPdfTest.php`
**Interfaces:** Consumes Task 1. Produces `GatePassPdfService::render(int $gatePassId): string` (PDF bytes) and route `gatepass.pdf` (`GET /hr/gatepass/{id}/pdf`, same auth as old `gatepass.print`); `gatepass.print` redirects to `gatepass.pdf`.
- [ ] **Step 1: Failing tests** (feature): `test_pdf_endpoint_returns_pdf_inline` (status 200, `Content-Type: application/pdf`, body starts `%PDF`); `test_old_print_route_redirects_to_pdf`; `test_rev1_vs_rev2_footer_in_pdf_text` (service data array contains the correct footer for dates 2026-10-25/2026-10-26 — assert on the view data/rendered HTML via `GatePassPdfService::viewData($id)`, not on PDF text); `test_legacy_office_time_type_ticks_official_time`; `test_long_purpose_stays_one_page` (2,000-char purpose; assert mPDF page count 1).
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Port data loading from `printView` (requester, chief, director, `loadSigsForPrint`, QR) into `GatePassPdfService::viewData`. Render with mPDF through `App\Support\OnePageFitter::render` (pattern: see `DtrRecordController`/`SalnPdfController`; A4 portrait, 8mm margins, `tempDir => sys_get_temp_dir()`).
- [ ] **Step 4:** `gatepass_pdf_rev1.blade.php` = current `print_gatepass` slip + certificate reworked to tables/divs (no flex/JS), ticks via `in_array(type, ['Official Time','Office Time'])`; footer from registry. `gatepass_pdf_rev2.blade.php` = Rev2 slip in upper half (header, DATE, NAME, POSITION, TIME OUT/IN, DESTINATION, PURPOSE, three checkboxes, Requested by Employee [submission sig if present], Recommending Approval Unit Head [`uh_approval`], Approved Division Chief/CD/ED [`ocd_approval` else `dc_approval`], footer line with form code, control no., QR) and Certificate of Appearance in lower half ("PSHS – ____", OR note, Rev2 footer).
- [ ] **Step 5:** Controller `pdf()` returns `response($bytes, 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="Gate-Pass-{controlno}.pdf"'])`; `printView` becomes `redirect()->route('gatepass.pdf', $id)`. Keep the old method name only if routes reference it.
- [ ] **Step 6:** `Index.vue`: open `route('gatepass.pdf', r.id)`; label "PDF". Search other callers (`GatePassDetails.vue`, Approvals Inbox) for `/print`.
- [ ] **Step 7:** Run tests → PASS. Render both revisions to PNG (`pdftoppm`) and compare with the Rev1 print and the QMS PDF; check against `Gate-Pass-2026-05-0624.pdf` for Rev1 parity.
- [ ] **Step 8:** Commit `feat(gatepass): PDF print on controlled form Rev1/Rev2`.

---

## PHASE 2 — QMS 4.10 workflow

### Task 3: Migration, model, Unit Head resolver
**Files:** Create migration `2026_11_25_100000_add_unit_head_stage_to_gatepass_table.php`, `GatePassUnitHeadResolver.php`; Modify `GatePass.php` `$fillable`, casts; Test `GatePassWorkflowTest.php`
**Interfaces:** Produces columns `unit_head_id` (unsignedBigInteger null, `->after('status')`), `unit_head_acted_at` (timestamp null); `GatePassUnitHeadResolver::for(User $employee): ?User`.
- [ ] **Step 1: Failing tests:** `test_resolver_prefers_hr_unit_head_then_office_then_academic`, `test_resolver_returns_null_when_none`, `test_resolver_ignores_inactive_unit_head`, `test_resolver_returns_null_when_employee_is_the_unit_head`.
- [ ] **Step 2:** Implement migration (+`down()`), run it in the dev container per CLAUDE.md. **Step 3:** Resolver order: HR `unit_heads` current row for `primaryUnit` → `offices.unit_head` via `users.office_id` → `IPCRWorkflowService::academicUnitHeadFor` → null; reject `status = 'inactive'`; null if the head is the employee.
- [ ] **Step 4:** Tests → PASS. **Step 5:** Commit.

### Task 4: Filing routing in `store()`
**Files:** Modify `GatePassController::store` (~lines 250–320); Test `GatePassWorkflowTest.php`
**Interfaces:** Consumes resolver. Status set: `Unit Head Pending` (new), `Pending`, `Division Approved` (bypass, unchanged), `Approved`, `OCD Approved`, `Unit Head Declined` (new), `Division Declined`, `OCD Declined`, `Cancelled`.
- [ ] **Step 1: Failing tests:** staff with Unit Head → status `Unit Head Pending`, `unit_head_id` set, Unit Head emailed (Mail::fake); staff without Unit Head → `Pending`, DC emailed; Division Chief requester → `Division Approved`, OCD emailed (unchanged); OCD-division staff → `Division Approved`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. Unit Head email reuses `GatePassCreatedMail` with the link pointing at the in-app approvals page (login + PIN), not a one-click link — my call. **Step 4:** PASS. **Step 5:** Commit.

### Task 5: Unit Head decision endpoint
**Files:** Modify controller (new `decideAsUnitHead`), `routes/web.php` (`POST /hr/gatepass/{id}/unit-head`, name `gatepass.unit-head.decide`, `auth`); Test `GatePassWorkflowTest.php`
**Interfaces:** Request `{action: approve|reject, reason?: string, pin?}`; approve → status `Pending`, signature stage `uh_approval`, `unit_head_acted_at`, DC notified; reject → `Unit Head Declined`, `remarks`, `date_time_declined`, requester notified.
- [ ] **Step 1: Failing tests:** only the assigned Unit Head (or Administrator) may act (403 otherwise); cannot act on own pass; only while status is `Unit Head Pending`; reject requires reason; wrong PIN leaves status unchanged; approve records an `uh_approval` signature and moves to `Pending`.
- [ ] **Step 2–4:** Implement mirroring `approveByOCDInApp` (PIN checked before status change, `performSign(..., 'uh_approval', ...)`). Decline mail via `GatePassStatusMail`. PASS.
- [ ] **Step 5:** Commit.

### Task 6: Division Chief approval becomes final
**Files:** Modify `GatePassController::update` (DC branch ~line 397–500), `approveByDivisionChief` (~608), `showDeclineForm`/`submitDecline` status guards; `ApprovalInboxController` (~1126–1137, 1324–1336: `expectedStatus`); Test `GatePassWorkflowTest.php`
**Interfaces:** DC approve (in-app or signed link) sets `Approved`, signs `dc_approval`, emails requester (`GatePassStatusMail` with status `Approved`), and no longer mails role_id=7. Client value `Division Approved` or `Approved` both accepted by `update()` for a DC approving a `Pending` pass (so the existing Vue/Inbox keep working) and stored as `Approved`.
- [ ] **Step 1: Failing tests:** DC approves `Pending` → `Approved` + `dc_approval` signature + requester mail + no OCD mail; DC cannot act on `Unit Head Pending`; legacy `Division Approved` row still approvable by OCD → `OCD Approved`; DTR sync accepts `Approved` (assert `DtrRecordController` query includes it — existing).
- [ ] **Step 2–4:** Implement; update the `already approved` guards in `approveByDivisionChief`/`submitDecline` to treat `Approved` as done. PASS.
- [ ] **Step 5:** Commit.

### Task 7: Presenter, inbox, UI wording
**Files:** Modify `GatePassPresenter::timeline` (steps: Filed → Unit Head [skipped when `unit_head_id` null] → Division Chief → Campus Director [only for bypass/legacy]), `ApprovalInboxService` (gate_passes tab: add rows `Unit Head Pending` where `unit_head_id = user`; tab status list ApprovalInboxController:1017 add `Unit Head Pending`; `approve`/`decline` dispatch at ~1126/1324 routes a `Unit Head Pending` row to `decideAsUnitHead`), `GatePassController::index` row scoping (Unit Head sees their `Unit Head Pending` rows; set `is_my_unit_head`), `Index.vue` + `GatePassDetails.vue` (status labels, Unit Head approve/decline buttons with PIN modal like the existing DC one, stepper), mail blades wording, OCD page copy "Division Chief request".
- [ ] **Step 1: Failing tests:** presenter timeline for each status (assert step keys/states); inbox returns `Unit Head Pending` pass only to its Unit Head and `Pending` only to the DC; `ocdQueueCount` unchanged semantics.
- [ ] **Step 2–4:** Implement; `npm run build` (container) must succeed. Verify Index at 390px width (screenshot via the preview recipe, memory: ui_preview_without_login). PASS.
- [ ] **Step 5:** Commit.

---

## PHASE 3 — HR check & file

### Task 8: HR "Check & file"
**Files:** Create migration `2026_11_25_100100_add_hr_check_to_gatepass_table.php` (`hr_checked_by` unsignedBigInteger null, `hr_checked_at` timestamp null, `->after('time_consumed')`); Modify controller (new `hrCheck`), route `POST /hr/gatepass/{id}/hr-check` (`gatepass.hr-check`, permission `hr.gatepass.approve|hr.gatepass.cancel.force`), `Index.vue`, presenter (`hr_checked_label`); Test `GatePassHrCheckTest.php`
**Interfaces:** Request `{actual_timeout, actual_timein}` (HH:MM); only on `Approved`/`OCD Approved`; stores actual times (existing columns), `hr_checked_by`, `hr_checked_at`, then `DTRService::applyGatepassToDate` as `update()` does today.
- [ ] **Step 1: Failing tests:** HR permission required (403 otherwise); pending/declined pass rejected (422); times saved, checker/time recorded; DTR deduction applied once both times present.
- [ ] **Step 2–4:** Implement (extract the DTR re-apply block of `update()` into a private method used by both). PASS.
- [ ] **Step 5:** Commit.

### Task 9: Whole-branch verification
- [ ] Run all gate-pass tests plus existing HR/DTR tests that touch `gatepass` (one phpunit at a time). Expected: green.
- [ ] `npm run build` in the container; screenshot Index (desktop + 390px) and both PDFs; fix any overflow.
- [ ] `git status`/`git diff --stat`; confirm only intended files staged by path.
- [ ] Report: what changed, migrations to run on deploy, what is NOT click-tested, and ask before merge/deploy.

## Self-review notes
- Spec coverage: form rule (T1), one-page PDF Rev1/Rev2 (T2), Unit Head stage (T3–5, 7), DC final / CD for DC requests (T4, 6), in-flight legacy (T6 test), HR check (T8), cancellation unchanged (not touched).
- Names consistent: statuses, `uh_approval`, `unit_head_id`, route names used identically across tasks.
- Open implementation detail left to the builder (my call): exact PDF cell sizes; Unit Head email links go to in-app page.
