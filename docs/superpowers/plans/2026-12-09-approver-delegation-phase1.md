# Delegation of Approval Authority — Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Approvers (or their secretary/HR) file a Special Order backed delegation request; an Administrator approves it; the delegate acts under it with a full audit trail and ledger. Phase 1 builds the workflow, evidence, authority service, audit, notices, expiry and UI. Wiring individual approval modules is Phase 2/3 (separate plans, written after Task 1's audit matrix).

**Architecture:** New `delegation_requests` workflow tables feed the existing `access_delegations` engine (new `kind='approvals'` rows, module key `approvals`). A new `ApprovalAuthority` service answers "may this user act for that approver, under which delegation" and writes the ledger. SO evidence is an Issuance tag or a base64-uploaded scan on private S3 behind a proxy route. UI is Inertia/Vue in Atlas blue.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 (`<script setup>`, plain JS), Tailwind (`indigo` = Atlas blue), S3 (`Storage::disk('s3')`), mPDF + PhpSpreadsheet for exports, phpunit.

**Spec:** `docs/superpowers/specs/2026-12-09-approver-delegation-design.md`

## Global Constraints

- Work in worktree `.claude/worktrees/doa`, branch `feat/approver-delegation`; commit by path only; no push/merge/deploy until the owner says so.
- Migrations additive only (nullable columns / new tables); every migration has `down()`; format `YYYY_MM_DD_HHMMSS_description.php`; new columns use `->after()`.
- Files travel as base64 data URI in a JSON body (never multipart); store with `Storage::disk('s3')` only; serve via a permission-checked proxy route, never a direct S3 URL.
- Controllers return `Inertia::render` for pages (JSON only for axios endpoints), thin; logic in `app/Services/`; named routes via `route()`.
- Sensitive Administrator writes (approve, return, revoke) use the `mfa.fresh` middleware.
- No new Blade pages. Atlas brand blue = Tailwind `indigo-*`; no purple/violet, no gradient text/glass badges/blobs; Heroicons outline; en-PH dates; verify at 390px.
- Delegate always acts as themselves; delegation is never transitive; own authority wins; a delegate is never the approver of their own request.
- End date mandatory; SO upload PDF/JPG/PNG ≤ 10 MB; one in-force-or-scheduled approvals delegation per delegator; pause switch default off.
- Run phpunit one process at a time in the docker `php` container: `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis/.claude/worktrees/doa && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit <path> 2>&1 | grep -v -E 'OpenTelemetry|^#[0-9]|/vendor/' | tail -30"` (start only `mysql php`; worktree needs its own `vendor` via `cp -Rc` and a copied `.env`).

## Review Focus

- A request where delegator == delegate, or either person is inactive → rejected with a field error, nothing written (Task 3).
- End date before start date, start date in the past, or end date missing → validation error (Task 3).
- Uploaded "scan" that is not really a PDF/JPG/PNG (wrong mime, >10 MB, empty, bad base64) → rejected before touching S3 (Task 4).
- Approving the same request twice, or approving after the requester cancelled / after the end date passed → refused, no second delegation row (Task 5).
- A user who is not a party to the request (not delegator, delegate, filer, or Administrator) fetching the SO scan or request detail → 403 (Tasks 4, 7).

---

### Task 1: Approval-flow audit matrix (doc only)

**Files:**
- Create: `docs/superpowers/specs/2026-12-09-approval-flow-audit.md`

**Interfaces:**
- Produces: the confirmed non-delegable list and the eligible-role list used by Task 6 (`config/delegation.php`), and the per-flow hook list that Phase 2/3 plans consume.

- [ ] **Step 1:** For every `normalise*` type in `app/Services/ApprovalInboxService.php` (about 25) plus the module controllers that authorize the same stage, record one table row: flow, how the approver is resolved (column / role / permission / headship), file+line of the authorization check, delegable yes/no with reason, Phase (2 = leave, gate pass, DTR, IT/vehicle/facility/work/service requests; 3 = the rest).
- [ ] **Step 2:** Add two lists at the top: **Non-delegable approvals** (start from: delegate's own records, SALN, payroll PIN certifications, delegation approval itself; flag anything else found) and **Eligible approver roles** (names exactly as in the `roles` table, plus the structural sources `Division.division_chief_id`, `HR\UnitHead`, `AcademicUnit.head_user_id`).
- [ ] **Step 3:** Verify: every `'type' =>` value returned by the `normalise*` methods appears in the table (`grep -o "'type' => '[a-z_]*'" app/Services/ApprovalInboxService.php | sort -u | wc -l` equals the row count).
- [ ] **Step 4:** Stop and show the owner the two lists for confirmation before Task 6 hard-codes them. Commit: `git add docs/superpowers/specs/2026-12-09-approval-flow-audit.md && git commit -m "docs: approval flow audit matrix for delegation"`.

---

### Task 2: Schema and models

**Files:**
- Create: `database/migrations/2026_12_09_160000_create_delegation_requests_tables.php` (tables `delegation_requests`, `delegation_request_events`, `delegation_actions`)
- Create: `database/migrations/2026_12_09_160100_add_approvals_kind_to_access_delegations.php`
- Create: `app/Models/DelegationRequest.php`, `app/Models/DelegationRequestEvent.php`, `app/Models/DelegationAction.php`
- Modify: `app/Models/AccessDelegation.php` (add `MODULE_APPROVALS = 'approvals'`, fillable `kind, request_id, so_number, pause_delegator`, cast `pause_delegator` bool, `scopeApprovals()`, relation `request()`); do NOT add `approvals` to `MODULES` (keeps it out of the manual Administrator form).
- Test: `tests/Feature/Delegation/DelegationSchemaTest.php`

**Interfaces:**
- Produces: `DelegationRequest` with constants `STATUS_PENDING_ACCEPTANCE='pending_acceptance'`, `STATUS_PENDING_REVIEW='pending_review'`, `STATUS_APPROVED='approved'`, `STATUS_RETURNED='returned'`, `STATUS_REJECTED='rejected'`, `STATUS_CANCELLED='cancelled'`, `STATUS_REVOKED='revoked'`, `STATUS_EXPIRED='expired'`, `SO_ISSUANCE='issuance'`, `SO_UPLOAD='upload'`; relations `delegator()`, `delegate()`, `filer()`, `decider()`, `issuance()`, `events()`, `delegation()`; `static nextRequestNo(): string` returning `DOA-{YYYY}-{NNNN}`; `DelegationRequestEvent` (`request_id, actor_id, event, note, meta array, created_at`); `DelegationAction` (`delegation_id, delegate_id, delegator_id, action, subject_type, subject_id, subject_label, stage, occurred_at`).
- Column list exactly as in the spec "Data" section; `ends_on` NOT NULL on `delegation_requests`.

- [ ] **Step 1:** Write failing `DelegationSchemaTest`: `test_request_no_is_sequential_per_year` (two creates → `DOA-<year>-0001`, `-0002`), `test_access_delegation_has_approvals_kind_columns` (`Schema::hasColumns('access_delegations', ['kind','request_id','so_number','pause_delegator'])`), `test_approvals_module_is_not_in_manual_module_list` (`assertArrayNotHasKey('approvals', AccessDelegation::MODULES)`).
- [ ] **Step 2:** Run it; expect failures (tables/columns missing).
- [ ] **Step 3:** Write the two migrations and three models (fillable, casts, relations). `kind` is `string(20)` default `'module'`.
- [ ] **Step 4:** Run the test; expect PASS. Also run `tests/Feature/Rbac/DelegationServiceTest.php` once to confirm the existing delegation is untouched.
- [ ] **Step 5:** Commit the new files and `app/Models/AccessDelegation.php` by path.

---

### Task 3: Filing and eligibility

**Files:**
- Create: `config/delegation.php` (keys `approver_roles` array, `non_delegable` array, `max_scan_mb` = 10; values from Task 1)
- Create: `app/Services/Delegation/ApproverEligibility.php`
- Create: `app/Services/Delegation/DelegationRequestService.php` (this task: `file`)
- Test: `tests/Feature/Delegation/DelegationFilingTest.php`

**Interfaces:**
- Produces: `ApproverEligibility::isApprover(User $u): bool` (config roles OR division chief OR `HR\UnitHead` OR current-year `AcademicUnit` head).
- Produces: `DelegationRequestService::file(User $filer, User $delegator, User $delegate, string $startsOn, string $endsOn, ?string $reason, bool $pauseDelegator, array $so): DelegationRequest` where `$so` is `['source'=>'issuance','issuance_id'=>int]` or `['source'=>'upload','number'=>string,'date'=>string,'file'=>dataUri,'filename'=>string]` (evidence handled by Task 4's `SpecialOrderEvidence`). Throws `ValidationException`. Status after filing: `pending_acceptance`; writes event `filed`, audit `delegation.request_filed`.
- Filer rule: `$filer->is($delegator)` OR `$filer->hasPermission('delegation.request.file_for_others')`.
- Consumes: `SpecialOrderEvidence::attach(DelegationRequest $r, array $so): void` (Task 4; stub it with a bound fake in this task's tests).

- [ ] **Step 1:** Write failing tests: `test_approver_can_file_for_self`; `test_secretary_with_permission_can_file_for_approver`; `test_non_approver_cannot_be_a_delegator`; `test_delegator_cannot_equal_delegate`; `test_administrator_cannot_be_a_delegator`; `test_inactive_users_rejected`; `test_end_date_required_and_not_before_start`; `test_start_date_cannot_be_in_the_past`; `test_only_one_in_force_or_scheduled_delegation_per_delegator` (existing overlapping approvals delegation or open request → error on `delegate_id`); `test_filing_writes_event_and_audit_row`.
- [ ] **Step 2:** Run; expect FAIL (classes missing).
- [ ] **Step 3:** Implement `ApproverEligibility`, `config/delegation.php`, and `DelegationRequestService::file` (validate → transaction: create request with `DelegationRequest::nextRequestNo()`, call `SpecialOrderEvidence::attach`, add event, `AuditLogger::log`). Throw `ValidationException::withMessages` keyed by field.
- [ ] **Step 4:** Run the test file; expect PASS.
- [ ] **Step 5:** Commit by path.

---

### Task 4: Special Order evidence (tag + upload + proxy)

**Files:**
- Create: `app/Services/Delegation/SpecialOrderEvidence.php`
- Create: `app/Http/Controllers/Delegation/SpecialOrderFileController.php`
- Modify: `routes/web.php` (named routes `delegation.so.file` GET `/delegation/requests/{request}/so`, `delegation.so.issuances` GET `/delegation/so/issuances?q=`)
- Test: `tests/Feature/Delegation/SpecialOrderEvidenceTest.php`

**Interfaces:**
- Produces: `SpecialOrderEvidence::attach(DelegationRequest $r, array $so): void` — `issuance`: requires a **released** `Issuance` of the Special Order type (match type label/code case-insensitively "special order"; config key `delegation.so_issuance_type` default `'SO'`), copies `reference_number→so_number`, `title→so_title`, `released_at→so_date`, sets `so_issuance_id`; `upload`: decodes the data URI, enforces mime via `finfo` (pdf/jpeg/png) and size ≤ `config('delegation.max_scan_mb')`, requires `number` and `date`, writes `delegation-so/{year}/{request_no}-{sha1}.{ext}` with `Storage::disk('s3')->put`, sets `so_file_*`.
- Produces: `SpecialOrderEvidence::issuanceChoices(string $q): array` (id, number, title, date, max 15 rows).
- Produces: `SpecialOrderEvidence::canView(User $u, DelegationRequest $r): bool` (delegator, delegate, filer, Administrator, or `signatures.activity.view`-style audit viewer — use the existing audit-log view permission).

- [ ] **Step 1:** Write failing tests with `Storage::fake('s3')`: `test_upload_stores_private_file_and_records_metadata`; `test_rejects_wrong_mime`, `test_rejects_over_10mb`, `test_rejects_bad_base64_and_empty_file` (each asserts `Storage::disk('s3')->allFiles()` is empty); `test_issuance_tag_copies_number_title_date`; `test_unreleased_or_wrong_type_issuance_rejected`; `test_party_can_download_stranger_gets_403`; `test_administrator_can_download`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement the service and controller (`show` streams from S3 with `Content-Disposition: inline`; 404 when no file; 403 via `canView`).
- [ ] **Step 4:** Run; expect PASS.
- [ ] **Step 5:** Commit by path.

---

### Task 5: Acceptance, decision, revocation, expiry

**Files:**
- Modify: `app/Services/Delegation/DelegationRequestService.php`
- Create: `app/Console/Commands/DelegationExpire.php` (signature `delegation:expire`)
- Modify: `routes/console.php` (`Schedule::command('delegation:expire')->dailyAt('00:10')->withoutOverlapping();`)
- Test: `tests/Feature/Delegation/DelegationDecisionTest.php`

**Interfaces:**
- Produces on `DelegationRequestService`: `respond(User $delegate, DelegationRequest $r, bool $accept, ?string $note): DelegationRequest` (only the named delegate, only in `pending_acceptance`; accept → `pending_review`; decline → `rejected`), `cancel(User $actor, DelegationRequest $r): DelegationRequest` (filer/delegator, before approval), `approve(User $admin, DelegationRequest $r, ?string $note): AccessDelegation` (Administrator only; status `pending_review`; creates `AccessDelegation` with `kind='approvals'`, `modules=['approvals']`, `request_id`, `so_number`, `pause_delegator`, `created_by`; sets request `approved`, `delegation_id`, `decided_*`), `returnForRevision(User $admin, DelegationRequest $r, string $reason)`, `reject(User $admin, DelegationRequest $r, string $reason)`, `revoke(User $admin, DelegationRequest $r, string $reason): DelegationRequest` (ends the linked delegation via existing `DelegationService::end`, request `revoked`), `expireDue(): int` (requests `approved` whose `ends_on < today`: status `expired`, delegation ended by system, event + audit, returns count).
- Each method writes a `DelegationRequestEvent` and an `AuditLogger` row (`delegation.request_accepted|declined|cancelled|approved|returned|rejected|revoked|expired`).

- [ ] **Step 1:** Write failing tests: `test_only_named_delegate_can_respond`; `test_accept_moves_to_pending_review_decline_rejects`; `test_approve_creates_in_force_approvals_delegation_with_so_number`; `test_approve_requires_administrator`; `test_cannot_approve_twice_or_after_cancel` (second call throws, still exactly one `access_delegations` row); `test_cannot_approve_when_end_date_already_passed`; `test_return_and_reject_require_reason`; `test_revoke_ends_delegation_immediately`; `test_expire_command_marks_expired_and_is_idempotent`; `test_every_transition_writes_event_and_audit_row`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement; wrap each write in `DB::transaction`, re-read the row with `lockForUpdate()` before checking status (double-click safety); flush `DelegationService` cache after creating/ending.
- [ ] **Step 4:** Run; expect PASS. Run `php artisan delegation:expire` once in the container to confirm it exits 0.
- [ ] **Step 5:** Commit by path.

---

### Task 6: ApprovalAuthority and ledger

**Files:**
- Create: `app/Services/Delegation/ApprovalAuthority.php`
- Modify: `app/Services/Rbac/DelegationService.php` (`signatureMeta()` unchanged; add nothing that changes module delegations)
- Test: `tests/Feature/Delegation/ApprovalAuthorityTest.php`

**Interfaces:**
- Produces: `ApprovalAuthority::actingForIds(User $u): array` — delegator ids with an in-force `approvals` delegation to `$u` (via `DelegationService::coveredUserIds($u, 'approvals')`).
- Produces: `ApprovalAuthority::capacityFor(User $actor, int $approverId, ?int $requesterId = null): array` returning `['capacity'=>'own'|'delegated'|'none', 'delegation'=>?AccessDelegation]`: `own` when `$actor->id === $approverId`; `none` when `$actor->id === $requesterId`; `delegated` when `$approverId` is in `actingForIds`; `none` otherwise; and when the **delegator's** delegation has `pause_delegator` and `$actor->id === $approverId` → `none` (paused).
- Produces: `ApprovalAuthority::record(User $actor, AccessDelegation $d, string $action, Model $subject, string $subjectLabel, ?string $stage = null): DelegationAction` (ledger row).
- Produces: `ApprovalAuthority::signatureMeta(AccessDelegation $d): array` → `['on_behalf_of'=>id,'on_behalf_of_name'=>name,'delegation_id'=>id,'so_number'=>string]`.

- [ ] **Step 1:** Write failing tests: `test_delegate_gets_delegated_capacity_only_in_force` (scheduled and expired → none); `test_own_authority_wins`; `test_delegate_cannot_approve_own_request`; `test_not_transitive` (A→B, B→C: C has none for A); `test_pause_switch_suspends_delegators_own_capacity`; `test_record_writes_ledger_row`; `test_signature_meta_has_on_behalf_of_and_so_number`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement as a singleton-friendly service over `DelegationService`.
- [ ] **Step 4:** Run; expect PASS; re-run `tests/Feature/Rbac/DelegationServiceTest.php`.
- [ ] **Step 5:** Commit by path.

---

### Task 7: Controllers, routes, permissions

**Files:**
- Create: `app/Http/Controllers/Delegation/DelegationRequestController.php`
- Create: `database/migrations/2026_12_09_160200_seed_delegation_permissions.php` (idempotent insert of `delegation.request.file_for_others`; follow the pattern of the existing permission-seeding migration/seeder, e.g. `grep -rn "mfa.policy.manage" database`)
- Modify: `routes/web.php`
- Test: `tests/Feature/Delegation/DelegationRequestHttpTest.php`

**Interfaces:**
- Produces named routes (all `auth`, employees only): `delegation.index` GET `/delegation` (Inertia `Delegation/Index`: props `outgoing`, `incoming`, `eligibleDelegators`, `canFileForOthers`, `modulesHonoured`), `delegation.requests.store` POST (JSON), `delegation.requests.show` GET `/delegation/requests/{request}` (Inertia `Delegation/Show`), `delegation.requests.respond` POST, `delegation.requests.cancel` POST, `delegation.requests.approve|return|reject|revoke` POST with `middleware(['mfa.fresh'])` and Administrator check, `delegation.employees` GET (delegate picker search, active employees, max 15).
- Request validation on `store`: `delegator_id, delegate_id` exist; `starts_on` date; `ends_on` required date; `reason` ≤ 500; `pause_delegator` boolean; `so.source` in `issuance,upload`; the rest per Task 3. Payload size limit comfortably above 10 MB base64 — check `post_max_size`/nginx `client_max_body_size` and raise in `Dockerfile`/nginx conf if below 15 MB.
- Authorization: party-or-Administrator on `show`; Administrator-only on decide/revoke (403 otherwise).

- [ ] **Step 1:** Write failing tests: `test_index_lists_outgoing_and_incoming_for_the_viewer`; `test_store_returns_201_and_pending_acceptance`; `test_store_validation_errors_are_422_with_field_keys`; `test_stranger_cannot_view_request` (403); `test_non_admin_cannot_approve_or_revoke` (403); `test_approve_without_fresh_mfa_returns_428_for_an_enrolled_admin`; `test_delegate_picker_excludes_self_and_inactive`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement the controller (thin; presenters return the shapes the pages need: request, events timeline, SO summary + `so_file_url`, ledger rows), routes, permission migration; apply the body-size config.
- [ ] **Step 4:** Run; expect PASS. Run `RouteNamingTest` (all new routes named).
- [ ] **Step 5:** Commit by path.

---

### Task 8: Notices

**Files:**
- Create: `app/Services/Delegation/DelegationNotifier.php`
- Create: `app/Mail/Delegation/DelegationRequestMail.php` + `resources/views/emails/delegation/request.blade.php` (copy the layout of the most recent Atlas Blue email, e.g. the approval email blade; one template with a `$headline/$lines/$ctaUrl`)
- Modify: `app/Services/Delegation/DelegationRequestService.php` (call the notifier after each commit), `app/Console/Commands/DelegationExpire.php` (3-day warning)
- Test: `tests/Feature/Delegation/DelegationNotifierTest.php`

**Interfaces:**
- Produces: `DelegationNotifier::filed|accepted|declined|returned|approved|rejected|revoked|expired|expiringSoon(DelegationRequest $r)`; recipients per spec (delegate on filing; Administrators on `pending_review`; delegator + delegate on approved/revoked/expired; filer on returned/rejected). In-app via `NotificationService::notifyUser(User, string $type, string $title, string $subtitle, string $url, string $body)`; email via `Mail::to()->queue()`.
- Expiry warning: command sends once per request when `ends_on = today+3` (idempotent via an event `expiring_warned`).

- [ ] **Step 1:** Write failing tests with `Mail::fake()`: `test_delegate_is_notified_on_filing`; `test_administrators_notified_when_pending_review`; `test_approval_notifies_delegator_and_delegate`; `test_expiry_warning_sent_once_three_days_before`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement. Dev `.env` sends real mail: tests must fake mail and the queue; never run the command against real data in dev.
- [ ] **Step 4:** Run; expect PASS.
- [ ] **Step 5:** Commit by path.

---

### Task 9: Delegation page and request wizard (UI)

**Files:**
- Create: `resources/js/Pages/Delegation/Index.vue`, `resources/js/Components/Delegation/DelegationCard.vue`, `StatusStepper.vue`, `RequestWizard.vue`, `SoEvidencePicker.vue`, `DelegatePicker.vue`
- Modify: `resources/js/Layouts/navigation.js` (entry "Delegation of Authority" next to Approvals Inbox, route `delegation.index`)
- Test: build + manual check (below)

**Interfaces:**
- Consumes: Task 7 routes/props. Uses `AppModal`, `AppTabs`, `AppBadge`, `AppCard`, `AppButton`, `useStepUp` interceptor, `notifySuccess`/`errorMessage` helpers as in `WatchtowerMfaTab.vue`.
- Produces: wizard steps (1 who/when with optional pause switch, 2 Special Order with tabs "Tag from Issuances" / "Upload scan" and an inline preview, 3 review); file read via `FileReader.readAsDataURL`, sent as JSON; cards for Outgoing/Incoming with stepper (Filed → Accepted → Approved → In force → Ended); banner for incoming in-force delegations ("Acting for {name} until {date} · SO {no}"); an honest note listing which modules currently honour delegation (`modulesHonoured`, empty in Phase 1 → "Delegated approvals take effect module by module as they are enabled").

- [ ] **Step 1:** Build the components following the spec's UI section; AppModal stacking uses default z; phone layout: wizard as a bottom sheet (AppModal already does), cards single column.
- [ ] **Step 2:** `npx vite build` (symlink `node_modules` from the primary checkout, remove the symlink before staging) — expect success.
- [ ] **Step 3:** Verify with a stub-layout preview (see memory "ui_preview_without_login") at 1280px and 390px: wizard steps, validation messages, empty states, an incoming in-force banner. Dev login is Google-only: do not forge a session.
- [ ] **Step 4:** Commit by path.

---

### Task 10: Administrator review in the Approvals Inbox

**Files:**
- Modify: `app/Services/ApprovalInboxService.php` (new tab `delegation_requests`, label "Delegation requests", Administrator only, items = requests in `pending_review`; add `normaliseDelegationRequest(DelegationRequest $r): array` following `normaliseIlaMonitoringReport`, using `InboxDetails::rows`)
- Create: `resources/js/Components/Delegation/RequestReviewPanel.vue` (SO viewer beside the facts: PDF/image inline from `delegation.so.file`; Approve → `delegation.requests.approve`, Return/Reject with required reason)
- Modify: the Inbox page component that renders tab items to mount the panel for type `delegation_requests` (find where other types open details)
- Test: `tests/Feature/Delegation/DelegationInboxTest.php`

**Interfaces:**
- Consumes: Task 5 service routes. Produces item `type => 'delegation_requests'`.

- [ ] **Step 1:** Failing tests: `test_administrator_sees_pending_review_requests_in_inbox`; `test_non_administrator_never_sees_the_tab`; `test_item_details_contain_so_number_period_and_parties`; `test_requests_not_yet_accepted_are_not_listed`.
- [ ] **Step 2:** Run; expect FAIL. **Step 3:** Implement tab, normaliser and panel. **Step 4:** Run; expect PASS; run the existing `ApprovalInbox` tests once. **Step 5:** Commit by path.

---

### Task 11: Delegation detail, timeline, ledger, export

**Files:**
- Create: `resources/js/Pages/Delegation/Show.vue`, `resources/js/Components/Delegation/Timeline.vue`, `LedgerTable.vue`
- Create: `app/Services/Delegation/DelegationReportExporter.php` (`pdf(DelegationRequest): string` via mPDF with `sys_get_temp_dir()`, `xlsx(DelegationRequest): string` via PhpSpreadsheet), route `delegation.requests.export` GET `?format=pdf|xlsx`
- Test: `tests/Feature/Delegation/DelegationExportTest.php`

**Interfaces:**
- Consumes: `delegation_request_events` and `delegation_actions` (Task 2/6). Export contents: request facts, SO number/date/title, full timeline, ledger rows; plain document design (no purple/indigo, no template look) per the PDF rule.

- [ ] **Step 1:** Failing tests: `test_pdf_export_is_a_pdf_and_contains_so_number`; `test_xlsx_has_ledger_sheet_rows`; `test_export_forbidden_to_strangers`.
- [ ] **Step 2:** Run; expect FAIL. **Step 3:** Implement exporter, route, Show page. **Step 4:** Run; expect PASS; `vite build`; 390px visual check as in Task 9. **Step 5:** Commit by path.

---

### Task 12: Phase 1 close-out

**Files:**
- Modify: `docs/superpowers/specs/2026-12-09-approver-delegation-design.md` (status line: Phase 1 implemented)
- Create: `docs/superpowers/plans/2026-12-09-approver-delegation-phase2.md` (skeleton listing the Phase 2 modules from Task 1's matrix, to be fleshed out with the owner)

- [ ] **Step 1:** Run each Delegation test file one at a time plus `tests/Feature/Rbac/Delegation*`, `tests/Feature/Atlas/RouteNamingTest.php`, and the existing ApprovalInbox tests; expect all PASS.
- [ ] **Step 2:** `npx vite build` clean; `git status` shows only intended paths.
- [ ] **Step 3:** Report to the owner: what shipped, the Special Order issuance type setup step for prod, the pending click-tests, and that delegated authority does nothing until Phase 2 wires modules. Do not merge or deploy without the word.
- [ ] **Step 4:** Commit by path.
