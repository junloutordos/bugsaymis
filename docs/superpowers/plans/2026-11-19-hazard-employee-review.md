# Hazard Pay — Employee Review & Feedback Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every plantilla roster employee receives their monthly Hazard Pay statement in-app and by email, can Confirm or Raise a concern before the period goes to the committee, and HR resolves concerns and republishes revisions.

**Architecture:** A new review stage `employee_review` sits before committee submission. A `HazardStatementService` snapshots one statement per roster employee (from `HazardReportService::generate(..., withDaily: true)`), and drives confirm / concern / HR decision / republish / close-window. Notification is in-app (`NotificationService::notifyUser`) plus one queued email job per recipient on the `bulk` queue with stored delivery status. Employee page `/my-hazard`; HR "Employee Feedback" tab in the Hazard shell.

**Tech Stack:** Laravel 12 / PHP 8.4, Vue 3 + Inertia 2, Tailwind (Atlas blue), PHPUnit (`tests/Feature/HR`), S3 private disk.

**Spec:** `docs/superpowers/specs/2026-11-19-hazard-employee-review-design.md`

## Global Constraints

- Additive migrations only (blue-green): new tables, nullable columns with `->after()`, always a `down()`.
- No peso amounts anywhere: days, tier/rate, risk level only.
- Non-responders become `no_response`; never auto-confirmed.
- Evidence uploads: base64 data URI in a JSON body → `Storage::disk('s3')` (private), served through an auth-checked proxy route. Never multipart, never `disk('public')`.
- Email: one `ShouldQueue` job per recipient on queue `bulk` (`tries=3`, `backoff [60,300]`, idempotent on `email_status`); the email carries a summary + secure link only.
- Respect notification preferences: new category `hazard` (label "Hazard Pay", not mandatory); request types `Hazard Pay Statement` → `hazard`.
- Employee routes: `auth`+`verified` only, scoped to the viewer's own statement (foreign id → 404). HR actions: `hazard.access:manage`; feedback tab read: `hazard.access:view`.
- Default feedback window: 3 working days via `DtrSubmissionService::addWorkingDays(Carbon, int, ?string)`.
- UI: Atlas blue/indigo scale, existing `HazardShell`, `AppBadge/AppButton/AppModal/AppTextarea`, no gradients/glass; verify desktop and 390px.
- Every new audit action gets a PHRASES entry in `app/Services/AuditLogPresenter.php`.
- Tests: one phpunit run at a time on a private scratch DB (shared `bugsaymis_test` collides with parallel tools); queue tests use `Queue::fake()` / `Mail::fake()`.
- Stage by path; no `git add -A`; do not push or deploy.

## Review Focus

- Employee B requests, confirms or fetches evidence for employee A's statement → 404, nothing changes.
- Evidence payload that is not an image/PDF, is oversize (>5 MB decoded), or is malformed base64 → 422, no S3 write, no message row.
- Double-click / repeated publish → exactly one statement and one email per employee (idempotent); concurrent confirm twice → one confirmation message.
- Employee deactivated or removed from roster after publish (or after republish) → their statement stays readable to HR, no new email, never counted as "no response" in the summary denominator.
- Employee with no email address, or SMTP failure → `email_status=failed` with error, in-app still delivered, Resend works; confirm/concern after the window is closed → 422 with a clear message.
- Concern day outside the period / duplicate days → 422; "view as" (proxy) sessions send no mail/push and do not mark a statement `viewed`.

---

## File Structure

- Create `database/migrations/2026_11_19_090000_create_hazard_employee_statements.php` — tables + review columns + notification-agnostic.
- Create `app/Models/HR/HazardEmployeeStatement.php`, `app/Models/HR/HazardStatementMessage.php`.
- Modify `app/Models/HR/HazardPeriodReview.php` — `EMPLOYEE_REVIEW` const, fillable/casts, `statements()` relation.
- Create `app/Services/HR/HazardStatementService.php` — all workflow logic.
- Create `app/Mail/HazardStatementMail.php`, `resources/views/emails/hazard_statement.blade.php`, `app/Jobs/HR/SendHazardStatementEmail.php`.
- Modify `config/notification_categories.php`, `app/Services/AuditLogPresenter.php`, `app/Services/HR/HazardReviewService.php` (submit gate + feedback summary), `app/Http/Controllers/HR/HazardController.php` (+ HR feedback actions).
- Create `app/Http/Controllers/HR/MyHazardController.php`; modify `routes/web.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/Layouts/navigation.js`.
- Create `resources/js/Pages/Hazard/MyStatement.vue`, `resources/js/Pages/Hazard/Feedback.vue`, partials `Partials/StatementHero.vue`, `Partials/DayHeatStrip.vue`, `Partials/FeedbackThread.vue`, `Partials/ConcernModal.vue`; modify `Partials/HazardShell.vue`, `Review.vue`.
- Tests: `tests/Feature/HR/HazardStatementServiceTest.php`, `HazardStatementMailTest.php`, `MyHazardControllerTest.php`, `HazardFeedbackAdminTest.php`.

---

### Task 1: Schema and models

**Files:** Create migration + two models; Modify `HazardPeriodReview.php`; Test `tests/Feature/HR/HazardStatementServiceTest.php` (schema smoke).

**Interfaces — Produces:**
- `HazardEmployeeStatement` (table `hazard_employee_statements`): `review_id, user_id, revision(int default 1), snapshot(array), status, viewed_at, responded_at, email_status(null|queued|sent|failed), email_error`. Constants `SENT='sent' VIEWED='viewed' CONFIRMED='confirmed' CONCERN='concern' RESOLVED='resolved' NO_RESPONSE='no_response'`. Unique `(review_id,user_id)`. Relations `review()`, `user()`, `messages()` (ordered by id).
- `HazardStatementMessage` (table `hazard_statement_messages`): `statement_id, revision, author_id, kind(confirm|concern|reply|decision), body(text null), days(array null), evidence_key(string null), decision(accepted|adjusted|declined null)`. Constants for kinds/decisions; `author()`.
- `HazardPeriodReview::EMPLOYEE_REVIEW = 'employee_review'`; new nullable columns `employee_review_opened_at, feedback_deadline(date), employee_review_closed_at`; `statements()` HasMany. `isFrozen()` unchanged.

- [ ] **Step 1:** Write test `test_statement_tables_and_review_columns_exist` asserting `Schema::hasTable` for both tables and `hasColumns('hazard_period_reviews', ['employee_review_opened_at','feedback_deadline','employee_review_closed_at'])`. Run it; expect FAIL.
- [ ] **Step 2:** Create the migration (additive, `down()` drops the two tables and the three columns, `->after('endorsed_at')`) and the two models + the review model additions. Index `(user_id)` on statements and `(statement_id)` on messages.
- [ ] **Step 3:** Run the migration on the scratch DB (`php artisan migrate --path=...` via the docker recipe), run the test; expect PASS.
- [ ] **Step 4:** Commit `feat(hazard): employee statement schema and models`.

### Task 2: Publish and employee actions

**Files:** Create `HazardStatementService.php`; Modify `config/notification_categories.php`, `AuditLogPresenter.php`; Test `HazardStatementServiceTest.php`.

**Interfaces — Produces** (all on `App\Services\HR\HazardStatementService`; ctor takes `HazardReportService`, `HazardReviewService`, `DtrSubmissionService`):
- `publish(User $by, string $from, string $to, ?Carbon $deadline = null): HazardPeriodReview` — creates/loads the review row, sets status `employee_review`, `employee_review_opened_at=now()`, `feedback_deadline` (default `addWorkingDays(today, 3)`), one statement per roster row with `snapshot = row incl. daily` + `period_from/period_to`; throws `DomainException` if the period is frozen (`under_review|endorsed`), already has statements, or roster is empty. Notifies each employee (see Task 3 for email). Audit `hazard_statements_published`.
- `markViewed(HazardEmployeeStatement $s, User $viewer, bool $isProxy): void` — `sent→viewed`, sets `viewed_at` once; no-op for proxy sessions.
- `confirm(HazardEmployeeStatement $s, User $by): HazardEmployeeStatement` — only owner, window open, status in `sent|viewed|resolved`; status `confirmed`, `responded_at`, a `confirm` message; audit `hazard_statement_confirmed`.
- `raiseConcern(HazardEmployeeStatement $s, User $by, string $body, array $days, ?string $evidenceDataUri = null): HazardEmployeeStatement` — body ≥ 10 chars; `$days` unique Y-m-d dates inside the period (≥1); evidence optional, decoded size ≤ 5 MB, mime image/jpeg|png|webp or application/pdf, stored at `hazard/statements/{review_id}/{user_id}/{uuid}.{ext}` on `s3`; status `concern`; notifies HR/hazard managers; audit `hazard_statement_concern`.
- `windowOpen(HazardPeriodReview $r): bool` — status `employee_review` and `employee_review_closed_at` null.
- Config: add category `hazard` and request types `'Hazard Pay Statement' => 'hazard'`, `'Hazard Pay Feedback' => 'hazard'`; PHRASES for `hazard_statements_published`, `hazard_statement_confirmed`, `hazard_statement_concern`, plus the Task 3 actions.

- [ ] **Step 1:** Write failing tests in `HazardStatementServiceTest`: `test_publish_creates_one_statement_per_roster_employee_with_snapshot_and_deadline`, `test_publish_twice_is_rejected_and_creates_no_duplicates`, `test_publish_is_rejected_when_period_is_frozen`, `test_confirm_sets_status_and_message`, `test_confirm_by_another_user_is_forbidden` (throws `AuthorizationException`/DomainException — pick `DomainException('Not your statement.')`), `test_concern_requires_days_inside_period_and_min_body`, `test_concern_rejects_oversize_or_non_image_evidence_without_s3_write` (`Storage::fake('s3')`), `test_confirm_after_window_closed_is_rejected`, `test_proxy_view_does_not_mark_viewed`. Reuse the roster/DTR factory helpers from `HazardModuleTest`. Run; expect FAIL.
- [ ] **Step 2:** Implement the service methods above; wrap publish in a transaction with a unique `(review_id,user_id)` guard so a double click is idempotent. Run tests; expect PASS.
- [ ] **Step 3:** Commit `feat(hazard): publish statements and employee confirm/concern`.

### Task 3: Email and in-app delivery

**Files:** Create `HazardStatementMail.php`, `hazard_statement.blade.php` (extends `emails.layouts.base` like `announcement.blade.php`), `Jobs/HR/SendHazardStatementEmail.php`; Modify `HazardStatementService`; Test `HazardStatementMailTest.php`.

**Interfaces:**
- `HazardStatementMail(HazardEmployeeStatement $statement, string $recipientName)`; subject `Your Hazard Pay for {Month YYYY} is ready for review`; body: exposure days, tier rate, risk level, feedback deadline (en-PH date), button → `route('my-hazard.show', $statement)`.
- `SendHazardStatementEmail(int $statementId, bool $force = false)` on queue `bulk`; skips when `email_status==='sent'` and not forced, when the user has no email, or `Prefs::shouldDeliver($user,'hazard','email')` is false; sets `email_status` sent/failed + `email_error`; throws on failure to use retries; `failed()` logs.
- Service: `notifyPublished(HazardEmployeeStatement $s): void` (in-app `NotificationService::notifyUser($user,'Hazard Pay Statement',$reference,'Your hazard pay computation is ready for review',route('my-hazard.show',$s))` + dispatch job, `email_status='queued'`), `resendEmail(HazardEmployeeStatement $s): void`.

- [ ] **Step 1:** Tests: `test_publish_dispatches_one_email_job_per_employee_on_bulk_queue`, `test_job_sends_once_and_marks_sent`, `test_job_does_not_resend_when_already_sent`, `test_job_marks_failed_when_mail_throws_and_inapp_still_delivered`, `test_user_with_no_email_gets_inapp_only`, `test_email_pref_off_skips_mail_but_keeps_inapp_when_inapp_on`, `test_mail_renders_days_rate_deadline_without_peso_sign` (assert body lacks `₱`). Run; expect FAIL.
- [ ] **Step 2:** Implement mail, blade, job and service hooks; hook `publish()` to `notifyPublished` per statement. Run tests; expect PASS.
- [ ] **Step 3:** Commit `feat(hazard): statement email and in-app delivery`.

### Task 4: HR resolution, window lifecycle, summary

**Files:** Modify `HazardStatementService`, `HazardReviewService`; Test `HazardStatementServiceTest.php`.

**Interfaces — Produces:**
- `reply(HazardEmployeeStatement $s, User $by, string $body): void` (HR or owner; kind `reply`; notifies the other side).
- `decide(HazardEmployeeStatement $s, User $by, string $decision, string $body): HazardEmployeeStatement` — `$decision ∈ accepted|adjusted|declined`, body ≥ 5, only when status `concern`; status → `resolved`; notifies employee (`Hazard Pay Feedback`); audit `hazard_statement_decided`.
- `republish(HazardPeriodReview $r, User $by, array $userIds): int` — only while window open; regenerates those rows (live report with the HR note/remark edits), bumps `revision`, resets status to `sent`, re-notifies; returns count; audit `hazard_statements_republished`.
- `closeWindow(HazardPeriodReview $r, User $by): array{confirmed:int,resolved:int,concern:int,no_response:int}` — marks remaining `sent|viewed` as `no_response`, sets `employee_review_closed_at`, status → `draft`; open `concern` statements block closing unless `force=true` is passed as 3rd arg (`bool $force=false`); audit `hazard_window_closed`.
- `extendWindow(HazardPeriodReview $r, User $by, Carbon $deadline): void`; `remind(HazardPeriodReview $r, User $by): int` (re-notify `sent|viewed` only; audit `hazard_statements_reminded`); `summary(HazardPeriodReview $r): array` with counts + denominator = statements of employees still active on roster.
- `HazardReviewService::submit()` additionally throws `DomainException('Close the employee review window before submitting to the committee.')` while the status is `employee_review`; `submit()` stores `snapshot['feedback'] = summary(...)` when statements exist.

- [ ] **Step 1:** Tests: `test_decide_requires_concern_status_and_sets_resolved`, `test_republish_bumps_revision_resets_status_and_only_touches_listed_users`, `test_republish_rejected_when_window_closed`, `test_close_window_marks_no_response_and_blocks_on_open_concerns_without_force`, `test_submit_to_committee_blocked_while_window_open`, `test_submit_snapshot_contains_feedback_summary`, `test_deactivated_employee_is_excluded_from_summary_denominator`, `test_extend_and_remind_only_notify_unresponded`. Run; expect FAIL.
- [ ] **Step 2:** Implement; run all `Hazard*` service tests plus the existing `HazardModuleTest` (must stay green). Expect PASS.
- [ ] **Step 3:** Commit `feat(hazard): resolve concerns, republish, close window, committee summary`.

### Task 5: Employee endpoints and access

**Files:** Create `MyHazardController.php`; Modify `routes/web.php`, `HandleInertiaRequests.php`, `navigation.js`; Test `MyHazardControllerTest.php`.

**Interfaces — Produces** (names/URLs): `GET /my-hazard` `my-hazard.index` (latest statement redirect or empty state), `GET /my-hazard/{statement}` `my-hazard.show`, `POST /my-hazard/{statement}/confirm` `my-hazard.confirm`, `POST .../concern` `my-hazard.concern` (JSON body `{body, days[], evidence_base64?}`), `POST .../reply` `my-hazard.reply`, `GET .../evidence/{message}` `my-hazard.evidence` (streams S3 via proxy). All bound with an owner check (`abort(404)` if `statement.user_id !== auth id`). `show` renders `Hazard/MyStatement` with props: `statement{id,status,revision,period_from,period_to,deadline,window_open,row{days,rate,risk_level,working_days,days_not_in_campus,remarks,daily[]}}`, `messages[]`, `history[]` (the user's earlier periods). Shared Inertia prop `hazard.has_statement` (cached 5 min like `sidebarFlag`) drives a nav item "My Hazard Pay" (synthetic role `HazardStatement`).

- [ ] **Step 1:** Tests: `test_owner_sees_statement_and_it_is_marked_viewed`, `test_other_employee_gets_404_on_show_confirm_concern_and_evidence`, `test_concern_json_with_base64_evidence_stores_to_fake_s3`, `test_evidence_proxy_streams_only_to_owner_or_hazard_viewer`, `test_response_props_contain_no_peso_fields`, `test_nav_flag_true_only_for_employees_with_a_statement`. Run; expect FAIL.
- [ ] **Step 2:** Implement controller, routes (own `auth`/`verified` group, not under the `hazard.access` prefix), proxy, nav flag; run tests; expect PASS.
- [ ] **Step 3:** Commit `feat(hazard): my-hazard employee endpoints`.

### Task 6: Employee statement UI (`MyStatement.vue`)

**Files:** Create `Pages/Hazard/MyStatement.vue` and partials `StatementHero.vue`, `DayHeatStrip.vue`, `FeedbackThread.vue`, `ConcernModal.vue`.

- [ ] **Step 1:** Build per spec: hero card (exposure days, rate tier, risk level, deadline chip with days left), month heat strip (legend: full / half / none / WFH / leave / travel; tap a day for hours and gate-pass detail), day table (in-campus hours, gate-pass out/in, remarks), collapsed "How this was computed" (tier table), thread, sticky action bar (Confirm / Raise a concern) that wraps to a bottom sheet at ≤640px. `ConcernModal`: multi-select days from the period, reason textarea (min 10), optional evidence read with `FileReader.readAsDataURL` and sent as JSON (`axios.post`, never `FormData`), inline errors. Past-deadline and no-statement empty states. Peso signs must not appear. Locale `en-PH`.
- [ ] **Step 2:** `npx vite build` passes; add a Pest/PHPUnit Inertia assertion in `MyHazardControllerTest` that the page component is `Hazard/MyStatement`.
- [ ] **Step 3:** Preview via the Vite preview + stub-layout recipe at 1280px and 390px; confirm no horizontal scroll, bottom sheet works, thread readable. Commit `feat(hazard): employee statement page`.

### Task 7: HR Feedback tab, publish controls, committee summary

**Files:** Modify `HazardController.php`, `routes/web.php`, `HazardShell.vue`, `Review.vue`; Create `Pages/Hazard/Feedback.vue`; Test `HazardFeedbackAdminTest.php`.

**Interfaces — Produces:** routes under `hazard.access:view` `GET /hazard/feedback` `hazard.feedback` (period query like other tabs); under `hazard.access:manage`: `POST /hazard/statements/publish`, `/statements/close`, `/statements/extend`, `/statements/remind`, `/statements/republish`, `POST /hazard/statements/{statement}/decide`, `/reply`, `/resend-email` (names `hazard.statements.*`). Shell tab key `feedback` ("Feedback", icon `ChatBubbleLeftRightIcon`, period-aware) with a count badge of open concerns.

- [ ] **Step 1:** Tests: `test_publish_requires_manage_and_audits`, `test_feedback_board_lists_counts_and_filters_by_status`, `test_decide_and_republish_flow_updates_employee_statement`, `test_resend_email_dispatches_forced_job`, `test_non_hr_employee_cannot_reach_feedback_routes` (403). Run; expect FAIL.
- [ ] **Step 2:** Implement controller actions (thin; call service, `back()->with('success', …)`, `DomainException` → `back()->withErrors`). Build `Feedback.vue`: summary tiles (Sent / Viewed / Confirmed / Concerns / Resolved / No response), status filter chips, searchable table with email-status badge + Resend, thread drawer (`FeedbackThread` reused) with Accept / Adjust / Decline decision form, toolbar (Publish, Remind, Extend deadline, Republish selected, Close window). Review page: "Publish to employees" step in the stepper (Prepared → Employee review → Committee → Endorsed), feedback summary card, disabled committee submit with reason while the window is open.
- [ ] **Step 3:** Run `Hazard*` tests, `npx vite build`; preview HR pages at desktop and 390px. Commit `feat(hazard): HR feedback tab, publish controls, committee feedback summary`.

### Task 8: Hardening, docs, final verification

- [ ] **Step 1:** Add the Review Focus tests not already covered by earlier tasks (roster change after publish, duplicate concern days, proxy session no mail) to the owning test files; run the full `tests/Feature/HR/Hazard*` set, one phpunit at a time on the scratch DB.
- [ ] **Step 2:** Add a short "Employee review" help entry in `resources/help/hr.php` (what employees see, deadline, how to raise a concern).
- [ ] **Step 3:** Run `/code-review`-level self check, `check:confirms` guard if it applies to new confirm dialogs, `npx vite build`, a clean tracked-only worktree build (CI case-sensitivity), then commit `chore(hazard): employee review hardening and help`.
- [ ] **Step 4:** Report what was verified and what is owed (click-test on real data, a real-SMTP self-test before first publish on prod). Do not push or deploy until told.
