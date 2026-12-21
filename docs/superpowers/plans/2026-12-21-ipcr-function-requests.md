# IPCR Function Requests Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An employee can request, from their IPCR page, to add or remove a Core/Support function; the rater (or a head in scope) approves or declines in the Approvals inbox, and approval applies the change exactly as the Employee Functions page would.

**Architecture:** One new table and model (`employee_function_requests`). The add/remove logic is extracted from `EmployeeFunctionController` into one shared service so the controller and the request flow cannot drift. A request service owns the rules (who, when, duplicates) and the decision; thin controllers expose it to the employee IPCR page and to the existing Approvals inbox as a new item type.

**Tech Stack:** Laravel 12 / PHP 8.3 container, Vue 3 `<script setup>` (plain JS), Inertia 2, Tailwind (`indigo-*` is already the Atlas blue), PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-21-ipcr-function-requests-design.md`

## Global Constraints

- No commits, no merge, no push, no deploy during execution. The owner asks for those separately; stage nothing. (Standing rule: commit only when asked.)
- JSON/Inertia posts only; never `multipart/form-data` (Cloudflare WAF).
- Migration is additive (new table) with a `down()`; blue-green safe. Name: `2026_12_21_150000_create_employee_function_requests_table.php`.
- Requests are filed and decided only while the IPCR is in `New Target`, `For Review` or `Returned for Revision` (and `isMutable()`).
- Employees can never decide their own request; locked rows (source `load_assignment` with a `sync_source_key`) get no removal request.
- Rows with accomplishment data stay on the IPCR after a removal (existing `EmployeeFunction` deleted-event rule; do not weaken it).
- Colours: existing `indigo-*` only (Atlas blue); status as text plus icon, not colour alone. Philippine locale dates (`en-PH`). Verify new UI at 390px and desktop.
- Test recipe (one phpunit at a time): `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true MAIL_MAILER=array QUEUE_CONNECTION=sync DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit <file>" 2>&1 | grep -v -E 'OpenTelemetry|^#[0-9]|^/var/www/html/bugsaymis/vendor'`. JS: `node --test tests/js/<file>`.

## Review Focus

1. A request filed (or decided) after the IPCR left the editable statuses → refused with a plain message; nothing changes. Pinned in Task 3.
2. Two pending adds for the same function name (any case or spacing) or a name the employee already has → refused. Pinned in Task 3.
3. Approving after the function was removed elsewhere, or a chosen plan was deleted → refused cleanly, request stays pending, no half-applied change. Pinned in Task 3.
4. A rater approving a request that is also their own (self) → refused; a second approver acting after the first → "already decided". Pinned in Tasks 3 and 5.
5. Removal of a function whose IPCR row already holds accomplishments → request approves, the row stays, and both cards say so. Pinned in Tasks 3 and 6.
6. Weight preview on a pool with fixed weights or no rows must not error. Pinned in Task 2.

---

### Task 1: Table, model and the editable-status helper

**Files:**
- Create: `database/migrations/2026_12_21_150000_create_employee_function_requests_table.php`
- Create: `app/Models/EmployeeFunctionRequest.php`
- Modify: `app/Models/IPCRV2/IpcrV2Record.php` (add `targetsEditable()` beside `isMutable()`, line ~98)
- Test: `tests/Feature/IPCRV2/EmployeeFunctionRequestModelTest.php`

**Interfaces:**
- Produces: `EmployeeFunctionRequest` with constants `ACTION_ADD='add'`, `ACTION_REMOVE='remove'`, `STATUS_PENDING='pending'`, `STATUS_APPROVED='approved'`, `STATUS_DECLINED='declined'`, `STATUS_CANCELLED='cancelled'`; fillable per the spec's columns; casts `work_distribution_plan_ids` and `approved_plan_ids` to `array`, `decided_at` to `datetime`; relations `employee()`, `ipcr()`, `employeeFunction()`, `decider()`; `isPending(): bool`; scope `scopePending($q)`. `IpcrV2Record::targetsEditable(): bool` is true only when `isMutable()` and status is in `['New Target','For Review','Returned for Revision']`.

- [ ] **Step 1: Write the failing test** — `test_targets_editable_only_in_the_three_editable_statuses` (loop all 11 statuses; expect true for exactly those three) and `test_request_casts_and_relations` (create with plan ids `[1,2]`; assert array cast, `isPending()` true, `employee->id`, `scopePending` finds it).
- [ ] **Step 2: Run it.** Expected: FAIL (class/method missing).
- [ ] **Step 3: Write the migration** with the spec's columns: FKs `user_id` cascade, `ipcr_v2_id` and `employee_function_id` nullOnDelete, `decided_by` nullOnDelete; indexes `(user_id, status)` and `(status)`; `down()` drops the table. Add the model and the helper (the helper reuses `isMutable()`).
- [ ] **Step 4: Run migrate in dev** per CLAUDE.md, then the test. Expected: PASS.

### Task 2: Shared add/remove service and weight preview

**Files:**
- Create: `app/Services/EmployeeFunctionMutator.php`
- Modify: `app/Http/Controllers/EmployeeFunctionController.php` (`store` ~149-182 and `destroy` ~307-343 delegate to the service; `previewWeights` ~239-297 delegates its row maths to `FunctionWeightBalancer::preview`)
- Modify: `app/Services/FunctionWeightBalancer.php` (add `preview`)
- Test: `tests/Feature/EmployeeFunctionMutatorTest.php`; the existing `EmployeeFunction*` controller tests must stay green.

**Interfaces:**
- Produces:
  - `EmployeeFunctionMutator::create(User $employee, int $actorId, array $attrs, array $planIds): EmployeeFunction`. `$attrs` carries `function_type`, `label`, `output_outcome`, `weight_percent`, `weight_mode`. It runs the existing transaction: create with `source_type` `wdp` when plans were given else `manual`, `created_by` = actor, sync plans, `FunctionWeightBalancer::rebalance`.
  - `EmployeeFunctionMutator::delete(EmployeeFunction $function): void`, which contains the dismissal-row logic currently in `destroy` (load-assignment key and `catalog_id`) then `->delete()`.
  - `FunctionWeightBalancer::preview(int $userId, string $type, ?int $removeId, ?string $newLabel): array` returning `['rows' => [['id','label','before','after','is_target']], 'total' => float]`, where a new row uses id `-1` and weight mode `auto`, and a removed row is omitted from `after`. It must not error when the pool is empty or all rows are `locked`.

- [ ] **Step 1: Write failing tests** — `test_create_syncs_plans_and_rebalances`, `test_delete_records_dismissal_for_synced_and_catalog_rows`, `test_preview_add_shows_new_row_and_shrinks_others`, `test_preview_remove_redistributes`, `test_preview_handles_empty_and_locked_pools` (Review Focus 6).
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** the service by moving the existing code, not rewriting it; make `store`/`destroy` call it; make `previewWeights` call `preview` for its target-row case only if that keeps its JSON identical (otherwise leave `previewWeights` alone and only add `preview`).
- [ ] **Step 4: Run the new test file, then the existing employee-function controller tests** (`rg -l EmployeeFunctionController tests`). Expected: all PASS, none edited.

### Task 3: Request service (rules and decisions)

**Files:**
- Create: `app/Services/EmployeeFunctionRequestService.php`
- Test: `tests/Feature/IPCRV2/EmployeeFunctionRequestServiceTest.php`

**Interfaces:**
- Consumes: Task 1 model and `targetsEditable()`; Task 2 `EmployeeFunctionMutator` and `FunctionWeightBalancer::preview`; `IpcrV2WorkflowService::canManage($user, $ipcr)` (rater or OCD); `EmployeeFunctionAccess::canManage($actor, $employee)`; `IpcrV2GenerationService::syncNewFunctions(IpcrV2Record): int`.
- Produces (all failures throw `ValidationException::withMessages(['request' => '<plain sentence>'])`; permission failures `abort(403, ...)`):
  - `fileAdd(User $employee, IpcrV2Record $ipcr, string $type, string $label, ?string $outcome, array $planIds, string $reason): EmployeeFunctionRequest`
  - `fileRemove(User $employee, IpcrV2Record $ipcr, EmployeeFunction $function, string $reason): EmployeeFunctionRequest`
  - `withdraw(User $employee, EmployeeFunctionRequest $r): void`
  - `approve(User $actor, EmployeeFunctionRequest $r, ?array $planIds = null): void` (a non-null `$planIds` replaces the employee's choice and is stored in `approved_plan_ids`)
  - `decline(User $actor, EmployeeFunctionRequest $r, string $note): void`
  - `canDecide(User $actor, EmployeeFunctionRequest $r): bool`
  - `approverFor(User $employee): ?User` (rater, else the OCD user)
  - `lockReason(EmployeeFunction $f): ?string` (`'From your committee assignment'` for keys starting `committee_assignment:`, `'From your teaching load'` for other synced rows, else null)
  - `preview(EmployeeFunctionRequest $r): array` (the `FunctionWeightBalancer::preview` result plus `keeps_accomplishments: bool` for removals)

- [ ] **Step 1: Write failing tests**, each asserting the status, DB rows and message:
  - `test_employee_files_add_with_plans_and_reason`; `test_filing_requires_reason_and_at_least_one_plan_for_add`
  - `test_filing_refused_outside_editable_statuses` (Review Focus 1; every non-editable status)
  - `test_duplicate_pending_add_refused_ignoring_case_and_spacing`; `test_add_refused_when_employee_already_has_that_function` (Review Focus 2)
  - `test_remove_refused_for_locked_synced_row`; `test_second_pending_remove_for_same_function_refused`
  - `test_approve_add_creates_function_syncs_ipcr_row_and_rebalances`; `test_approve_with_changed_plans_stores_approved_plan_ids`
  - `test_approve_remove_deletes_function_and_prunes_empty_row`; `test_approve_remove_keeps_row_with_accomplishments` (Review Focus 5)
  - `test_approve_refused_when_ipcr_no_longer_editable_and_request_stays_pending`; `test_approve_refused_when_function_already_gone`; `test_approve_refused_when_plan_deleted` (Review Focus 3, 1)
  - `test_decline_requires_note`; `test_double_decision_refused`; `test_employee_cannot_decide_own_request` (Review Focus 4)
  - `test_rater_ocd_and_in_scope_head_can_decide_but_other_users_cannot`; `test_approver_falls_back_to_ocd_without_a_rater`; `test_withdraw_only_by_owner_while_pending`
- [ ] **Step 2: Run them.** Expected: FAIL (service missing).
- [ ] **Step 3: Implement** with each decision inside one transaction that re-reads the request `lockForUpdate()` and re-checks status, editability and target existence before changing anything. Approve-add uses `EmployeeFunctionMutator::create` with weight mode `auto`, then `syncNewFunctions`; approve-remove uses `delete`. Set `decided_by`, `decided_at`, `decision_note`.
- [ ] **Step 4: Run the file.** Expected: all PASS.

### Task 4: Notices, email and audit trail

**Files:**
- Create: `app/Mail/EmployeeFunctionRequestMail.php`, `resources/views/emails/ipcr-v2/function_request.blade.php`
- Modify: `app/Services/EmployeeFunctionRequestService.php` (call notices and audit from `fileAdd`, `fileRemove`, `approve`, `decline`); `app/Services/AuditLogPresenter.php` (`PHRASES`, ~line 35)
- Test: `tests/Feature/IPCRV2/EmployeeFunctionRequestNoticeTest.php`

**Interfaces:**
- Consumes: `NotificationService::notifyUser(User $user, string $requestType, string $referenceNo, string $newStatus, string $url, ?string $remarks = null, ?string $category = null): void`; `AuditLogger::log(array $data)`; the `IpcrV2StatusMail` pattern.
- Produces: `EmployeeFunctionRequestMail(EmployeeFunctionRequest $request, User $recipient, string $headline)` rendering the neutral wording in the view. Audit actions `ipcr.function_request.filed|approved|declined|cancelled`, each with a `PHRASES` entry (e.g. `'Asked to add a function to an IPCR'`).

- [ ] **Step 1: Write failing tests** — `test_approver_is_notified_in_app_and_by_queued_mail_when_filed`, `test_employee_is_notified_when_decided_with_the_decline_note`, `test_each_action_writes_a_readable_audit_row` (assert `AuditLogPresenter` returns the new phrase, not a humanised key), `test_no_error_when_approver_missing_or_mail_fails` (a missing approver skips the notice; filing still succeeds).
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The in-app `url` points to the employee's IPCR page for the employee and to `route('approvals.inbox')` for approvers. Mail is queued like `IpcrV2StatusMail`.
- [ ] **Step 4: Run the file plus `EmployeeFunctionRequestServiceTest`.** Expected: PASS.

### Task 5: HTTP layer — employee routes, page props, Approvals inbox type

**Files:**
- Create: `app/Http/Controllers/IPCRV2/EmployeeFunctionRequestController.php`
- Modify: `routes/ipcr-v2.php` (new routes in the `ipcr.v2.create` group beside `employee-ipcr-v2.generate-targets`); `app/Http/Controllers/IPCRV2/EmployeeIpcrV2Controller.php` (`show`, ~line 66, add props); `app/Http/Controllers/ApprovalInboxController.php`; `app/Services/ApprovalInboxService.php`
- Test: `tests/Feature/IPCRV2/EmployeeFunctionRequestHttpTest.php`

**Interfaces:**
- Produces routes (names in parentheses): `GET /employee-ipcr-v2/{id}/function-request-plans?q=` (`employee-ipcr-v2.function-request-plans`, JSON, up to 20 plans from `WorkDistributionPlan::forFiscalYear` using the fiscal-year scope `EmployeeFunctionController::index` uses at lines ~55-70, each `{id, success_indicator, rated_by}`); `POST /employee-ipcr-v2/{id}/function-requests` (`employee-ipcr-v2.function-requests.store`, body `action, function_type, label, output_outcome, work_distribution_plan_ids, employee_function_id, reason`); `POST /employee-ipcr-v2/function-requests/{request}/withdraw` (`employee-ipcr-v2.function-requests.withdraw`).
- Produces `show` props: `functionRequests` (this employee's requests for the record, newest first, each with `id, action, label, function_type, status, reason, decision_note, decided_by_name, decided_at, created_at, plans: [{id, success_indicator}]`) and `functionRequestMeta` (`canRequest: bool` = owner and `targetsEditable()`; `approverName: ?string`; `lockedFunctions: {employee_function_id: reason}`; `functionIds: {item_id: employee_function_id}` is not needed because items already carry `employee_function_id`).
- Produces Approvals inbox type `employee_function_requests`: add to `VALID_TYPES`; `resolveRecord` (find or 404); `authoriseApprove` allowed only when `EmployeeFunctionRequestService::canDecide`; `openStatuses` `['pending']`; `delegateApprove` → `approve($user, $record, $request->input('plan_ids'))` with `back()->with('success', ...)`; `delegateDecline` → `decline($user, $record, $request->input('reason'))`. `ApprovalInboxService` adds a tab "Function Requests" built from pending requests filtered by `canDecide`, items shaped like `normaliseAssessmentDeletionRequest` (details rows, `reference_no`, `requester_name`, `sections` for Function, Success indicator(s), Reason, **Weight effect**), plus an `extra` key `{plans: [{id, success_indicator}], preview: <preview()>}` the inbox UI uses in Task 7.

- [ ] **Step 1: Write failing tests** — `test_owner_files_add_via_http_and_sees_it_in_show_props`; `test_non_owner_and_non_editable_ipcr_get_refused`; `test_withdraw_route`; `test_plans_search_returns_matching_plans_only_for_owner`; `test_rater_sees_request_in_inbox_tab_and_other_users_do_not`; `test_inbox_approve_applies_change_and_decline_needs_reason`; `test_inbox_approve_by_the_employee_is_403`; `test_second_approval_is_409_already_acted_upon` (Review Focus 4).
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Controllers stay thin; they call the service and return `back()->with('success', ...)`. Reuse the inbox's existing 409 `checkPending` path.
- [ ] **Step 4: Run the file, then `tests/Feature/Approvals` and `ApprovalInboxPrintTest`.** Expected: PASS; no existing inbox test edited.

### Task 6: Employee UI — request panel, form, row buttons, guide

**Files:**
- Create: `resources/js/Components/IPCRV2/IpcrV2FunctionRequestPanel.vue`, `resources/js/Components/IPCRV2/IpcrV2FunctionRequestForm.vue`, `resources/js/Utils/ipcrFunctionRequests.js`
- Modify: `resources/js/Pages/IPCRV2/EmployeeIpcrV2Show.vue` (props `functionRequests`, `functionRequestMeta`; mount the panel above the Core table, ~line 119); `IpcrV2CoreItemsTable.vue` and `IpcrV2SupportItemsTable.vue` (a "Request removal" or lock label on each function group's first row, using `groupConsecutiveByFunction`; new props `requestMeta`, emit `request-removal`)
- Test: `tests/js/ipcrFunctionRequests.test.mjs`, `tests/js/ipcrJourneyBar.compile.test.mjs` (add a compile case for the new components and the page)

**Interfaces:**
- Produces `ipcrFunctionRequests.js`: `statusView(status): {label, tone, icon}` (labels `Waiting`, `Approved`, `Declined`, `Withdrawn`), `trackerSteps(request): [{key,label,state}]` with `Sent → Rater reviews → Added to IPCR` (declined shows the second step as stopped; approved all done), `guideSteps(): string[]`, `removalNote(request): string|null` (the "rows with accomplishments stay" line).
- Produces the panel: header "Your function requests" with a waiting-count pill, a "Request a function" button (hidden unless `functionRequestMeta.canRequest`; otherwise the line "Ask your rater to return the IPCR to request changes."), request list with tracker, decline reason and a Withdraw button for pending items, an empty state, and a collapsible "How function requests work" guide. The form (modal, `AppModal`) has Type chips, Function name, a searchable plan picker (debounced GET to the plans route, success indicator shown, chips for chosen plans), reason textarea, the "What happens next" note naming `approverName`, and Send/Cancel; it posts JSON with `useSubmit`.

- [ ] **Step 1: Write failing JS tests** — `statusView` maps the four statuses; `trackerSteps` for pending/approved/declined; `guideSteps` non-empty and mentions "rater"; `removalNote` appears only for removal requests; compile cases assert the page imports the panel and both tables reference `request-removal`.
- [ ] **Step 2: Run `node --test tests/js/ipcrFunctionRequests.test.mjs tests/js/ipcrJourneyBar.compile.test.mjs`.** Expected: FAIL.
- [ ] **Step 3: Implement** components in the journey bar's visual language (white cards, `indigo-*` accents, `AppButton`, no gradients or glass); the form is full-width on phones. Row buttons are small text buttons, not new columns, so the tables keep their width.
- [ ] **Step 4: Run the JS tests, then `node --test tests/js/*.test.mjs`.** Expected: only the pre-existing `themePalette.test.mjs` "light values equal the original hex" fails.

### Task 7: Approver UI — decision card in the Approvals inbox

**Files:**
- Modify: `resources/js/Pages/Approvals/Inbox.vue` (render type `employee_function_requests` through the generic card; for this type add a "Change plan" action)
- Create: `resources/js/Components/IPCRV2/FunctionRequestWeightEffect.vue`, `resources/js/Components/IPCRV2/FunctionRequestChangePlanModal.vue`
- Test: add compile cases in `tests/js/ipcrJourneyBar.compile.test.mjs` for the three files

**Interfaces:**
- Consumes the item's `extra.preview` (`rows[{label,before,after,is_target}]`, `total`) and `extra.plans`. The weight-effect component shows each row's before → after with the new or removed row highlighted and a thin total bar. The change-plan modal lets the approver pick other plans (the same searchable picker, reusing the plans route for `ipcr_v2_id` of the item) and posts `approvals.approve` with `plan_ids`.

- [ ] **Step 1: Write failing compile tests** for the three files. Run. Expected: FAIL.
- [ ] **Step 2: Read `Inbox.vue`'s per-type handling** (it already has special panels such as `WatInboxPanel.vue`), reuse its approve and decline wiring, and add only the type-specific pieces. Record in the ledger if the inbox has no per-type extension point and what small hook you added.
- [ ] **Step 3: Run `node --test tests/js/*.test.mjs`.** Expected: only the pre-existing `themePalette` failure.

### Task 8: Verify end to end

**Files:** none (verification); throwaway `_preview/` harness deleted afterwards.

- [ ] **Step 1: Run `vite build`** to a scratch `outDir` (as in the journey-bar run). Expected: builds without errors.
- [ ] **Step 2: Run the whole `tests/Feature/IPCRV2` folder and `tests/Feature/Approvals`** in the background to a log. Expected: all PASS.
- [ ] **Step 3: Render the employee panel, the form, and the inbox card** (waiting, approved, declined, remove-with-accomplishments) with a throwaway Vite harness at desktop and 390px; read the screenshots for overflow, clipped modals and colour-only status. Delete the harness.
- [ ] **Step 4: Report** the Review Focus results, the open items from the spec (approver reach for other raters, who holds `ipcr.v2.create`), and the click-tests owed after deploy. No commit.
