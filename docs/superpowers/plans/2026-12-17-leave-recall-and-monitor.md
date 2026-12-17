# Leave Recall + Leave Monitor Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a Division Chief recommend, and the Campus Director approve, a recall of an employee from approved leave for exigency of service, with a printable memorandum and a Leave Monitor dashboard.

**Architecture:** A new `leave_recalls` record and `LeaveRecallService` drive the workflow. On approval the service delegates the dates/credits/DTR/substitution work to the existing `LeavePartialCancellationService` / `LeaveCancellationService`. A `LeaveMonitorService` builds role-scoped dashboard data for one Inertia page. A per-type `recallable` switch lives on the Filing Rules page.

**Tech Stack:** Laravel 12, PHP 8.4, Inertia 2 + Vue 3 (`<script setup>`, plain JS), Tailwind 3, mPDF 8 (tempDir `sys_get_temp_dir()`), S3 (`Storage::disk('s3')`), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-17-leave-recall-and-monitor-design.md`

## Global Constraints

- Additive migrations only (blue/green); write `down()`; `->after()` on added columns.
- HR cannot recommend a recall. Only exigency of service; exigency text min 20 chars.
- Campus Director = role `OCD` (`OcdCancellationScope::isOcd`). Head of Agency's own leave: no recall path.
- Credits for recalled days are always restored (including FL). CSC wording on the memo/UI must be verified against the official MC 41 s.1998 text before it ships; until verified, use neutral wording ("exigency of the service") with no section citation.
- Inertia pages only (no Blade pages; the PDF template is a blade view like `hr.document-requests.pdf`). No FormData uploads. `Storage::disk('s3')` only. mPDF tempDir = `sys_get_temp_dir()`.
- UI: indigo-minimal, no gradient text/glass badges/blobs; verify at 390px. Memo PDF: no purple/indigo.
- Stage files by path (never `git add -A`/`.`). Deploy only when told; no version bump.
- Tests: one phpunit at a time, private scratch DB, `php -d memory_limit=1G`; `Queue::fake()` where mail/notifications queue.

## Review Focus

- Recall overlapping dates of another open recall → rejected with validation error (test in Task 2).
- Recall of dates already in the past, or of a leave whose remaining dates are all past → rejected (Task 2).
- Recalling every remaining date cancels the whole leave and restores all credits; a subset leaves the rest in force (Task 2).
- Employee's own leave / the Director's own leave / Head of Agency leave never recallable by that person (Task 2).
- Chief of another division, HR, and a plain employee get 403 on recommend and on monitor data they don't own (Tasks 3, 5).
- Leave edited or cancelled by the employee between recommendation and decision: approve fails cleanly with "dates no longer on leave" (Task 2).

---

## File Structure

- Create `database/migrations/2026_12_17_100000_add_leave_recall.php` — `leave_types.recallable`, `leave_recalls` table, 3 permissions + grants.
- Create `app/Models/HR/LeaveRecall.php` — model, relations, status constants.
- Modify `app/Models/HR/LeaveType.php` — `recallable` fillable + boolean cast.
- Modify `app/Models/HR/LeaveApplication.php` — `recalls(): HasMany`.
- Create `app/Services/HR/LeaveRecallService.php` — workflow.
- Create `app/Http/Controllers/HR/LeaveRecallController.php` — endpoints.
- Create `app/Services/HR/LeaveRecallMemoService.php` + `resources/views/hr/leave-recall/memo.blade.php` — PDF.
- Create `app/Services/HR/LeaveMonitorService.php`, `app/Http/Controllers/HR/LeaveMonitorController.php` — dashboard data.
- Modify `app/Http/Controllers/HR/LeaveFilingRulesController.php`, `resources/js/Pages/HR/Leave/FilingRules.vue` — recallable toggle.
- Modify `app/Services/ApprovalInboxService.php` — "Leave Recalls" tab.
- Modify `routes/web.php` (HR leave group near line 2739).
- Create `resources/js/Pages/HR/Leave/Monitor.vue`, `resources/js/Components/Leave/{LeaveTimeline,RecallModal,RecallBanner}.vue`, `resources/js/Composables/leaveTimeline.js`.
- Modify `resources/js/Pages/HR/Leave/Show.vue` — recall banner + acknowledge; nav entry (locate where `hr.leave.index` is registered in the sidebar config).
- Tests under `tests/Feature/HR/` (`LeaveRecallTest.php`, `LeaveRecallHttpTest.php`, `LeaveMonitorTest.php`, `LeaveRecallMemoTest.php`) and `tests/js/leaveTimeline.test.mjs`.

---

### Task 1: Schema, model, permissions, recallable switch

**Files:** Create migration, `LeaveRecall.php`; Modify `LeaveType.php`, `LeaveApplication.php`, `LeaveFilingRulesController.php`, `FilingRules.vue`; Test `tests/Feature/HR/LeaveRecallSchemaTest.php`.

**Interfaces:**
- Produces: `LeaveRecall` with constants `STATUS_RECOMMENDED='recommended'`, `STATUS_APPROVED='approved'`, `STATUS_REJECTED='rejected'`, `STATUS_WITHDRAWN='withdrawn'`; relations `leaveApplication()`, `recommendedBy()`, `decidedBy()`; `LeaveApplication::recalls()`; `LeaveType::$recallable` (bool). Permissions `hr.leave.recall.recommend`, `hr.leave.recall.decide`, `hr.leave.monitor.view`.
- `leave_recalls` columns: id, recall_no (unique string), leave_application_id (FK), dates json, days decimal(5,2), exigency text, status string(20) default 'recommended', recommended_by, recommended_at, decided_by null, decided_at null, decision_remarks null, credits_restored decimal(8,3) default 0, acknowledged_at null, memo_path null, timestamps; indexes on status and leave_application_id.

- [ ] **Step 1: Failing tests** — `test_vl_and_fl_are_recallable_by_default_after_migration`, `test_other_types_are_not_recallable`, `test_leave_recall_belongs_to_application`, `test_filing_rules_update_toggles_recallable` (PUT `hr.leave.rules.update` with `recallable=true` as a user with `hr.leave.rules.manage` persists and writes an audit log like the existing fields).
- [ ] **Step 2: Run, expect FAIL** (`php -d memory_limit=1G vendor/bin/phpunit tests/Feature/HR/LeaveRecallSchemaTest.php`).
- [ ] **Step 3: Write migration** (up/down). Permission grants: `recommend` → role(s) used for Division Chiefs (find via the existing `hr.leave.approve` grant pattern for chiefs; if chiefs are determined by `divisions.division_chief_id` rather than a role, gate in code by chief-ness and grant the permission to no role — see Task 3 note); `decide` → role `OCD`; `monitor.view` → `OCD`, HR role(s). Set `recallable=true` for codes `VL`,`FL`.
- [ ] **Step 4: Model + relations + `recallable` in `$fillable`/casts; add `recallable` to `FIELDS` and validation (`required|boolean`) in `LeaveFilingRulesController`, expose in `index` payload; add a labelled toggle "Can be recalled for exigency of service" to the FilingRules row UI.**
- [ ] **Step 5: Run tests, expect PASS; run `LeaveEntitlementFilingTest` to confirm Filing Rules still passes.**
- [ ] **Step 6: Commit** — `git add database/migrations/2026_12_17_100000_add_leave_recall.php app/Models/HR/LeaveRecall.php app/Models/HR/LeaveType.php app/Models/HR/LeaveApplication.php app/Http/Controllers/HR/LeaveFilingRulesController.php resources/js/Pages/HR/Leave/FilingRules.vue tests/Feature/HR/LeaveRecallSchemaTest.php`

### Task 2: LeaveRecallService (workflow core)

**Files:** Create `app/Services/HR/LeaveRecallService.php`; Test `tests/Feature/HR/LeaveRecallTest.php`.

**Interfaces:**
- Consumes: Task 1 models; `LeavePartialCancellationService::apply(LeaveApplication, array $dates, User $actor, ?string $reason, ?string $remarks): array` (`restored`, `locked_dtr`); `LeaveCancellationService::cancelWhole(...)`; `LeavePartialCancellationService::daysFor(array)`.
- Produces:
  - `canRecommend(User $chief, LeaveApplication $leave): bool` — true when leave type `recallable`, status `approved`, leave user ≠ chief, chief is `division_chief_id` of the user's division (callers pass the delegator via `ActingFor::approver`), user is not Head of Agency (`ApprovalService::isHeadOfAgency`), and at least one remaining leave date ≥ today.
  - `recommend(LeaveApplication $leave, User $chief, array $dates, string $exigency): LeaveRecall` — validates (`ValidationException`): dates non-empty ⊂ remaining dates, all ≥ today, exigency ≥ 20 chars, no open recall (`recommended`) overlapping any date; creates row with `recall_no` `RC-{year}-{4-digit seq}` generated under lock.
  - `withdraw(LeaveRecall $r, User $chief): void` — only recommender, only `recommended`.
  - `reject(LeaveRecall $r, User $ocd, string $remarks): void` — remarks ≥ 10 chars.
  - `approve(LeaveRecall $r, User $ocd, ?string $remarks): LeaveRecall` — inside a transaction with `lockForUpdate`: recheck dates still on leave (else `ValidationException` "dates no longer on leave"); all remaining dates → `cancelWhole`, else `apply`; store `credits_restored`; set status/decider; clear any pending employee cancellation on that leave first. After commit: memo generation (Task 4) and notifications (Task 3) are triggered by the controller, not the service.
  - `acknowledge(LeaveRecall $r, User $employee): void` — only the leave owner, only `approved`.

- [ ] **Step 1: Failing tests** in `LeaveRecallTest.php`: `test_chief_can_recommend_for_own_division_recallable_leave`; `test_hr_and_other_division_chief_cannot_recommend`; `test_non_recallable_type_rejected`; `test_past_dates_rejected`; `test_overlapping_open_recall_rejected`; `test_short_exigency_rejected`; `test_head_of_agency_leave_not_recallable`; `test_approve_subset_restores_credits_and_keeps_rest`; `test_approve_all_dates_cancels_whole_leave_and_restores_all_credits`; `test_approve_releases_dtr_and_revokes_substitution` (assert via the same fixtures `LeaveCancellationTest` uses); `test_approve_fails_when_employee_already_cancelled_dates`; `test_reject_and_withdraw_leave_leave_untouched`; `test_force_leave_credits_restored`; `test_acknowledge_only_by_owner`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement the service per the signatures above**; reuse fixtures/helpers from `tests/Feature/HR/LeaveCancellationTest.php`.
- [ ] **Step 4: Run, expect PASS; also run `LeaveCancellationTest` and `LeaveApprovalWorkflowTest` (unchanged behavior).**
- [ ] **Step 5: Commit** — `git add app/Services/HR/LeaveRecallService.php tests/Feature/HR/LeaveRecallTest.php`

### Task 3: Controller, routes, notifications, Approvals Inbox tab

**Files:** Create `LeaveRecallController.php`; Modify `routes/web.php`, `ApprovalInboxService.php`; Test `tests/Feature/HR/LeaveRecallHttpTest.php`.

**Interfaces:**
- Consumes: Task 2 service; `ActingFor::approver(Request): User`; `NotificationService::notifyUser($user, 'Leave Recall', $recall->recall_no, $label, $url)` (same shape as the cancellation notices).
- Produces routes (names): `hr.leave.recalls.store` POST `/hr/leave/{leaveApplication}/recalls`; `hr.leave.recalls.withdraw` POST `/hr/leave/recalls/{recall}/withdraw`; `…decide` POST `/hr/leave/recalls/{recall}/decide` (`action` approve|reject, `remarks`); `…acknowledge` POST `/hr/leave/recalls/{recall}/acknowledge`; `…memo` GET `/hr/leave/recalls/{recall}/memo`. All JSON-or-redirect like `decideCancellation` (`back()->with('success', …)`).
- Authorization: store/withdraw → chief identity via `ActingFor::approver` + `canRecommend`; decide → `OcdCancellationScope::isOcd` or super admin, never own leave; acknowledge → owner; memo → owner, recommender, OCD, HR with `hr.leave.monitor.view`.
- Notifications: recommend → OCD users; decide → employee + recommender (+ HR info on approve). Wrap in try/catch + `logger()->error` like existing code.
- Inbox: new tab key `leave_recalls`, label "Leave Recalls", visible to OCD (all `recommended`), items normalised like `normaliseLeaveCancellation` with approve/decline actions pointing to the decide route.

- [ ] **Step 1: Failing tests:** `test_hr_gets_403_on_store`; `test_other_division_chief_403`; `test_chief_store_creates_recall_and_notifies_ocd`; `test_delegate_can_store_for_chief` (delegation fixtures as in existing delegation tests); `test_only_ocd_can_decide`; `test_approve_notifies_employee_and_generates_memo` (memo faked); `test_employee_acknowledges`; `test_inbox_shows_leave_recalls_tab_for_ocd_only`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement controller, routes (inside the existing `/hr` leave group, `auth` middleware, route-level `permission:` only where a role grant exists; otherwise controller checks), inbox tab.**
- [ ] **Step 4: Run, expect PASS; run `ApprovalInbox` tests (`php -d memory_limit=1G vendor/bin/phpunit --filter ApprovalInbox`).**
- [ ] **Step 5: Commit** — `git add app/Http/Controllers/HR/LeaveRecallController.php routes/web.php app/Services/ApprovalInboxService.php tests/Feature/HR/LeaveRecallHttpTest.php`

### Task 4: Recall memorandum PDF

**Files:** Create `LeaveRecallMemoService.php`, `resources/views/hr/leave-recall/memo.blade.php`; Test `LeaveRecallMemoTest.php`.

**Interfaces:**
- Produces: `LeaveRecallMemoService::generate(LeaveRecall $recall): string` — builds the PDF (mPDF, `tempDir = sys_get_temp_dir()`), stores to S3 at `leave-recalls/{recall_no}.pdf`, sets `memo_path`, returns the key; `stream(LeaveRecall): string` returns PDF bytes for the memo route. Pattern after `HrDocumentPdfService` (signature image + QR via `DigitalSignatureService`, names via `PersonNameFormatter`).
- Content: header "MEMORANDUM", To (employee) / From (Campus Director) / Date, Subject "Recall from Leave", exact recalled dates (en-PH long format), exigency text, credit statement ("The recalled day(s) will be restored to your leave credits."), neutral CSC wording per Global Constraints, Director signature block, employee acknowledgement line. Colors: black/grey only.

- [ ] **Step 1: Failing tests** (`Storage::fake('s3')`): `test_generate_stores_pdf_and_sets_memo_path`; `test_memo_html_contains_dates_exigency_and_recall_no` (render the blade with `view()->render()` and assert strings, as `IpcrV2PdfTest` does); `test_memo_has_no_indigo_color_values`.
- [ ] **Step 2: Run, expect FAIL. Step 3: Implement. Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `git add app/Services/HR/LeaveRecallMemoService.php resources/views/hr/leave-recall/memo.blade.php tests/Feature/HR/LeaveRecallMemoTest.php`

### Task 5: LeaveMonitorService + controller (data and scoping)

**Files:** Create `LeaveMonitorService.php`, `LeaveMonitorController.php`; Modify `routes/web.php`; Test `LeaveMonitorTest.php`.

**Interfaces:**
- Produces: `LeaveMonitorService::forUser(User $viewer, array $filters): array` returning `scope` (`campus`|`division`, label), `kpis` {on_leave_today, starting_7_days, recalls_pending, recalled_this_month}, `rows` (leave rows: id, employee name, division, type code/name, dates, status, `recallable`, `can_recall` bool, open_recall summary), `days` (30 ISO dates from `from`), `recalls` {pending[], history[]}, `divisions` (campus scope only: per-division counts). Filters: `division_id`, `leave_type_id`, `q`, `from` (default today). Scope: OCD / `hr.leave.monitor.view` holders → campus; chief → only their divisions; others → 403. Only `approved` leave (plus `pending/forwarded` shown as "awaiting" is out of scope). Eager load `user.division`, `leaveType`, `recalls`; no N+1.
- Route `hr.leave.monitor` GET `/hr/leave/monitor` → `Inertia::render('HR/Leave/Monitor', …)`.

- [ ] **Step 1: Failing tests:** `test_chief_sees_only_own_division`; `test_ocd_sees_campus_and_division_breakdown`; `test_hr_with_view_permission_sees_campus_but_can_recall_false`; `test_plain_employee_403`; `test_kpis_count_today_next7_pending_and_recalled_this_month`; `test_can_recall_true_only_for_chief_on_recallable_future_leave`; `test_no_n_plus_one` (assert query count under a fixed ceiling with 30 leaves).
- [ ] **Step 2: Run, expect FAIL. Step 3: Implement. Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `git add app/Services/HR/LeaveMonitorService.php app/Http/Controllers/HR/LeaveMonitorController.php routes/web.php tests/Feature/HR/LeaveMonitorTest.php`

### Task 6: Monitor UI, recall modal, employee banner

**Files:** Create `Monitor.vue`, `LeaveTimeline.vue`, `RecallModal.vue`, `RecallBanner.vue`, `leaveTimeline.js`; Modify `Show.vue`, nav config; Test `tests/js/leaveTimeline.test.mjs`.

**Interfaces:**
- Consumes: Task 5 payload shape; Task 3 routes via `route()`.
- Produces: `leaveTimeline.js` exports `buildBars(row, days): Array<{start:number, span:number, recalled:boolean}>` (column index/span within the 30-day window, clipped to window, recalled dates flagged) and `typeFamily(code): 'vacation'|'sick'|'other'`. `RecallModal` props `{ leave, open }`, emits `close`; fields: date checkboxes (future dates only), exigency textarea with live min-20 counter, submit via Inertia `useForm`. `RecallBanner` prop `{ recall }` with Acknowledge + Download memo.
- UI spec: header with scope chip and range control; 4 KPI cards; timeline (sticky name column, today line, recalled days hatched, type families in 3 muted tones, status colors only for real status); tabs On leave / Upcoming / Recalls / By division (campus only); filters; row "Recall" button when `can_recall`; phone ≤ 640px: KPI 2×2, timeline replaced by per-person list with date chips; empty states; AppSelect emits strings (cast).

- [ ] **Step 1: Failing JS tests:** `buildBars` clips to window, flags recalled, merges consecutive dates, handles leave fully outside window (returns `[]`); `typeFamily` maps VL/FL→vacation, SL*→sick.
- [ ] **Step 2: Run `node --test tests/js/leaveTimeline.test.mjs`, expect FAIL. Step 3: Implement composable + components + page + nav entry "Leave Monitor". Step 4: JS tests PASS; `npm run build` clean.**
- [ ] **Step 5: Visual check:** preview per `reference_ui_preview_without_login` (stub layout) at 1280px and 390px; fix overflow/clipping.
- [ ] **Step 6: Commit** — stage the listed files by path.

### Task 7: Verification and handoff

- [ ] Run in batches: `tests/Feature/HR` (Leave*), `ApprovalInbox*`, `IPCR`-unrelated untouched; JS `node --test tests/js/*.test.mjs`; `npm run build`.
- [ ] Merge flow per `local_merge_recipe` (temp worktrees main + devoct2026); **do not push `main` until the user says deploy**.
- [ ] Update memory (`project_leave_recall_*.md` + MEMORY.md line) with status and owed click-tests: chief recommends on a real VL, Director approves from inbox, memo prints, monitor at 390px, Filing Rules toggle, CSC wording verification.

---

## Self-Review

- Spec coverage: data/switch (T1), workflow + credits/DTR/substitution (T2), permissions, delegation, notifications, inbox (T3), memo (T4), monitor scoping/KPIs (T5), premium UI + mobile + acknowledgement (T6), Head-of-Agency exclusion (T2), no version bump/deploy gate (T7).
- Open verification items carried as tasks: confirm FL leaves reach `approved` (T2 fixtures use an FL case); chief role/permission mapping (T1 step 3); official CSC text before citing (Global Constraints).
