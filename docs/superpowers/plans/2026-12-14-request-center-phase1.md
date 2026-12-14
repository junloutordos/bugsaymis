# Request Center Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Students, alumni (or representatives) and personnel file record requests, offices process them through an editable workflow, and the finished document is released by hand.

**Architecture:** A new `RequestCenter` module (tables prefixed `rc_`). An editable document catalogue and workflow is copied onto each request when filed, so later edits never change open requests. One service owns every state change; controllers stay thin. Outside requesters use email codes and a private tracking link, never an account.

**Tech Stack:** Laravel 12, PHP 8.4, Vue 3 `<script setup>`, Inertia 2, Tailwind, S3, mPDF 8, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-14-request-center-design.md` · mockups `docs/superpowers/mockups/swr-0039/` (SWR-2026-0039)

## Global Constraints

- **Release is manual.** Requesters never download a finished document and offices never upload one. Release records who claimed it, the ID shown, who released it and when.
- **Digital release is kept for future use.** The schema has `release_mode` and attachment `kind`, but only `manual` and `requirement` are accepted in Phase 1. No screen offers digital release.
- Numbers: `A-YYYY-MM-XXX` alumni, `S-YYYY-MM-XXX` current students, `I-YYYY-MM-XXX` internal. Sequence never resets; minimum 3 digits; next number is settable.
- Statuses shown: Submitted, Received, Under Processing, Ready for Release, Released, Returned, Disapproved, Cancelled.
- ARTA limits: simple 3, complex 7, highly technical 20 working days. A document's processing days can never exceed its class limit.
- Working days = not Saturday or Sunday and not `Holiday::isNonWorking($date)`. Dates are Asia/Manila.
- Uploads are base64 in JSON, `Storage::disk('s3')`, PDF/JPG/PNG with `finfo` check, at most 5 MB a file and 12 MB a request (PHP `post_max_size` is 22M).
- Migrations are additive only. No change to the `students` table.
- Public form stays off until Settings has a privacy notice and `public_enabled` is on.
- Public pages are light only and live under `Pages/RequestCenter/Public/` (already matches the `Public` exclusion in `config/appearance.php`).
- Every new screen works at 390px; colours come from the theme classes so `npm run check:theme` adds no new problem.
- Stage files by name. No push, no deploy.

## Review Focus

1. Two requests filed at the same moment: numbers must differ and not skip backwards (row lock). Test in Task 2.
2. A code request or tracking lookup for an email or token that doesn't exist must answer exactly like one that does. Test in Task 5.
3. A request with one paid and one free document: payment is asked once, and release waits for both. Test in Task 3.
4. A workflow edited while a request is open: the open request keeps its old steps, fee and days. Test in Task 3.
5. A due date that spans a weekend and a holiday, or a Returned pause over them: only working days count. Test in Task 2.

## Setup

- [ ] Worktree `.claude/worktrees/request-center`, branch `feat/request-center` off local `main` (`6bcf8b37c` or later), own `vendor` copy (`cp -Rc`, never a symlink) and copied `.env`.
- [ ] Post `{"status":"in_development","note":"branch feat/request-center"}` to SWR-2026-0039.

Test command for every task:
`docker compose exec -T php bash -c "cd /var/www/html/bugsaymis/.claude/worktrees/request-center && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit tests/Feature/RequestCenter"`

## File Structure

| Path | Holds |
|---|---|
| `database/migrations/2026_12_14_1000*_*.php` | tables, permissions, default catalogue |
| `app/Models/RequestCenter/` | `DocumentType`, `WorkflowStep`, `Request` (class `RecordRequest`), `Item`, `ItemStep`, `Attachment`, `Event`, `Setting` |
| `app/Services/RequestCenter/` | `WorkingDays`, `RequestNumber`, `CatalogueService`, `RequestService`, `EmailCode`, `AttachmentStore`, `RequestSlipPdf`, `Notifier` |
| `app/Http/Controllers/RequestCenter/` | `PublicController`, `PortalController`, `MyRequestController`, `QueueController`, `SettingsController` |
| `routes/request-center.php` | all routes, required from `routes/web.php` |
| `resources/js/Pages/RequestCenter/` | `Public/{Create,Track,Find}`, `My/{Index,Create}`, `Queue/Index`, `Settings/Index`, `Components/{DocumentPicker,Requirements,Timeline,ClaimStub}` |
| `tests/Feature/RequestCenter/` | one test file per task |

---

### Task 1: Tables, models, permissions, default catalogue

**Files:** Create the migrations and models above; Test `tests/Feature/RequestCenter/CatalogueSeedTest.php`.

**Produces (tables):**
- `rc_document_types`: `code` unique, `name`, `description?`, `audiences` json (`alumni|student|personnel`), `fee` decimal(10,2), `fee_unit` (`flat|per_page`), `arta_class` (`simple|complex|highly_technical`), `processing_days`, `release_mode` (`manual|digital`, default `manual`), `requirements` json `[{key,label,required}]`, `is_active`, `defaults` json `{fee,processing_days}`.
- `rc_workflow_steps`: `document_type_id`, `position`, `name`, `kind` (`review|order_of_payment|payment|task|prepare|release`), `role_name?`, `user_id?`, `target_minutes`.
- `rc_sequences`: `series` char(1) unique, `next_seq`.
- `rc_requests`: `number` unique, `series`, `requester_kind` (`self|representative|parent_guardian`), `requester_name`, `scholar_name`, `batch_year?`, `pisaysystem_id?`, `user_id?`, `email`, `contact?`, `purpose`, `status`, `token_hash` char(64) unique, `submitted_at`, `received_at?`, `ready_at?`, `released_at?`, `released_by?`, `claimed_by_name?`, `id_presented?`, `or_number?`, `or_date?`, `amount_paid?`, `status_reason?`, `privacy_consent_at?`.
- `rc_items`: `request_id`, `document_type_id`, `name`, `fee`, `fee_unit`, `pages` default 1, `arta_class`, `processing_days`, `release_mode` (copied from the type), `due_date?`, `paused_at?`, `disapproved_at?`.
- `rc_item_steps`: `item_id`, `position`, `name`, `kind`, `role_name?`, `user_id?`, `status` (`pending|current|done|skipped`), `completed_by?`, `completed_at?`, `remarks?`.
- `rc_attachments`: `request_id`, `kind` (`requirement|output`, default `requirement`), `item_id?` (for a future output file), `requirement_key?`, `original_filename`, `mime_type`, `file_size`, `s3_path`, `verified_by?`, `verified_at?`.
- `rc_events`: `request_id`, `item_id?`, `user_id?`, `action`, `from_status?`, `to_status?`, `remarks?`.
- `rc_email_codes`: `email`, `code_hash`, `expires_at`, `attempts`, `consumed_at?`.
- `rc_settings`: `key` unique, `value` text. Keys: `public_enabled`, `privacy_notice`, `claim_location`.

**Permissions** (module `Request Center`, pattern of `2026_10_31_130100_seed_rh_nightly_monitoring_permissions.php`): `request-center.file` → every employee role; `request-center.process` → Registrar, Guidance, Records, Accountant, Cashier; `request-center.manage` → Registrar.

**Default catalogue** (all `processing_days` 4; requirements always `valid_id` required):

| code | name | fee | unit | class | audiences | extra requirement | reviewer / preparer |
|---|---|---|---|---|---|---|---|
| TOR | Transcript of Records (Form 137) | 150 | flat | complex | alumni, student | clearance | Registrar |
| F138 | Report card (Form 138) | 50 | flat | complex | alumni, student | | Registrar |
| DIPLOMA2 | Second copy of diploma | 100 | flat | highly_technical | alumni | clearance | Registrar |
| ENGDIP | English translation of diploma | 100 | flat | complex | alumni, student | | Registrar |
| AUTH | Authentication of school records | 20 | per_page | simple | alumni, student | | Registrar |
| GMC | Certificate of Good Moral Character | 0 | flat | simple | alumni, student | | Guidance |
| CBS | Certification of Bonafide Student | 0 | flat | simple | student | | Registrar |
| CGRADES | Certification of Grades | 0 | flat | simple | alumni, student | | Registrar |
| CGRAD | Certification of Graduation | 0 | flat | simple | alumni, student | | Registrar |
| CENROL | Certification of Enrollment | 0 | flat | simple | student | | Registrar |
| CCAND | Certification of Candidacy for Graduation | 0 | flat | simple | student | | Registrar |
| TRAVEL | Travel Clearance | 0 | flat | simple | student | | Registrar |

Each gets: review (5 min) → order_of_payment (Accountant, 5) → payment (Cashier, 5) → prepare (20) → release (Records, 5). Personnel gets no seeded document; the Registrar adds them.

- [ ] Test `test_seed_matches_the_charter`: TOR fee 150.00, days 4, class complex, 5 steps in that order; GMC reviewer `Guidance`; 12 types; `rc_settings.public_enabled` is `0`.
- [ ] Run (fails), write migrations and models, run (passes), commit `feat(request-center): tables, permissions and charter catalogue`.

### Task 2: Working days and numbering

**Files:** Create `Services/RequestCenter/{WorkingDays,RequestNumber}.php`; Test `NumberingAndDaysTest.php`.

**Produces:** `WorkingDays::add(CarbonInterface $from, int $days): Carbon`; `WorkingDays::between(CarbonInterface $from, CarbonInterface $to): int` (days after `$from` up to `$to`); `RequestNumber::next(string $series, ?CarbonInterface $on = null): string`.

- [ ] Tests:
```php
$this->assertSame('A-2026-12-001', $n->next('A', Carbon::parse('2026-12-14')));
$this->assertSame('A-2027-01-002', $n->next('A', Carbon::parse('2027-01-04'))); // never resets
$this->assertSame('S-2027-01-001', $n->next('S', Carbon::parse('2027-01-04')));
DB::table('rc_sequences')->where('series','I')->update(['next_seq'=>1000]);
$this->assertSame('I-2026-12-1000', $n->next('I', Carbon::parse('2026-12-14')));
// 2026-12-24 (Thu) + 1, with 12-25 a regular holiday => 2026-12-28
```
- [ ] Implement with `DB::transaction` + `insertOrIgnore` + `lockForUpdate`, as `DocumentNumberService` does. Run, commit.

### Task 3: Request lifecycle

**Files:** Create `Services/RequestCenter/{RequestService,CatalogueService,Notifier,AttachmentStore}.php`; Test `LifecycleTest.php`.

**Consumes:** Tasks 1–2.

**Produces:**
- `RequestService::file(array $data, array $typeIds, array $attachments, ?User $user): array{0:RecordRequest,1:string}` (request and plain tracking token; the token is stored only as SHA-256).
- `receive(RecordRequest, User)`, `completeStep(ItemStep, User, array $input = [])`, `returnToRequester(RecordRequest, User, string $reason)`, `resubmit(RecordRequest, array $attachments)`, `disapprove(Item, User, string $reason)`, `cancel(RecordRequest, string $reason)`, `release(RecordRequest, User, string $claimedBy, string $idPresented)`.
- `RequestService::canAct(ItemStep, User): bool` — assigned `user_id`, or holds `role_name`, or Administrator.
- `CatalogueService::save(?DocumentType, array $data, array $steps, User): DocumentType`.

**Rules:**
- Filing snapshots type and steps onto items. A free document's payment steps are `skipped`. Required attachments missing → validation error.
- `receive` (actor of the first step): requires required attachments verified; sets `received_at`, each `due_date = WorkingDays::add(received_at, processing_days)`, status `received`, first step `current`.
- Completing the review step → `processing`. Completing `order_of_payment` or `payment` applies to every item of the request at that kind; `payment` requires `or_number` and `amount_paid`.
- An item's clock pauses while its current step is a payment kind or the request is `returned`; on resume `due_date = WorkingDays::add(due_date, WorkingDays::between(paused_at, now))`.
- Status is `ready` when every non-disapproved item sits at its release step; then `Notifier` emails the requester.
- `release` only from `ready`, only by the release actor; completes all release steps.
- `disapprove` needs a reason; if all items are disapproved the request is `disapproved`.
- `cancel` only while `submitted` or `returned`. Any other illegal transition → 409. Every transition writes an `rc_events` row.
- `CatalogueService::save` rejects: any `release_mode` other than `manual`, days above the class limit, a flow not ending in exactly one `release`, `order_of_payment`/`payment` after `release`. It writes an `AuditLogger::log` entry with action `request_center.catalogue_saved` (add it to `AuditLogPresenter::PHRASES`).

- [ ] Tests (named): `test_mixed_paid_and_free_request_asks_payment_once_and_releases_once`, `test_release_is_refused_before_every_item_is_prepared` (409), `test_only_the_assigned_role_can_complete_a_step` (403), `test_return_and_payment_pause_the_clock`, `test_editing_the_workflow_leaves_open_requests_unchanged`, `test_days_above_the_arta_limit_are_rejected`, `test_release_records_claimant_and_id`, `test_digital_release_mode_is_refused_for_now`.
- [ ] Implement, run, commit.

### Task 4: Settings screen (catalogue and workflow editor)

**Files:** `SettingsController`, `Pages/RequestCenter/Settings/Index.vue`, `routes/request-center.php`, `routes/web.php`; Test `SettingsTest.php`.

**Routes** (`auth` + `permission:request-center.manage`, prefix `/request-center/settings`, name `request-center.settings.`): `GET /` index, `POST documents` store, `PUT documents/{type}` update, `PUT general`, `PUT sequences`.

- Screen follows mockup 5: list, fields, "Reset to default" from `defaults`, steps with add, remove, move up/down (buttons, so it works on phones) and drag.
- Retiring sets `is_active` false; types are never deleted.
- `public_enabled` cannot be turned on while `privacy_notice` is empty. A next number lower than the highest already issued in that series is rejected.

- [ ] Tests: 403 without permission; save round-trips steps; both rejections above. Implement, `npm run check:theme`, commit.

### Task 5: Public filing, tracking and find my requests

**Files:** `PublicController`, `EmailCode`, `Pages/RequestCenter/Public/*`, shared components, `AppServiceProvider` (rate limiters `rc-code` 5/min per IP, `rc-submit` 10/min per IP), a mail class for the code; Test `PublicFlowTest.php`.

**Routes** (no auth, prefix `/requests`, name `request-center.public.`): `GET /` form, `POST code`, `POST /` submit, `GET track/{token}` (`[A-Za-z0-9]{48}`), `POST track/{token}/resubmit`, `POST track/{token}/cancel`, `GET find`, `POST find`.

**Produces:** `EmailCode::send(string $email): void`, `EmailCode::verify(string $email, string $code): bool` (6 digits, 10 minutes, 5 tries, single use, at most 3 sends per email in 10 minutes).

- Series: the form asks "alumnus" or "current student", whoever is filing. Representatives and guardians must attach their own ID and an authorization letter.
- `find` emails the list of that address's requests with fresh tracking links (the token is rotated); the page says the same thing whether or not any exist.
- Honeypot field `website` must be empty. Disabled setting → 404 for the form and submit; existing tracking links keep working.
- The tracking page shows timeline, expected date (latest item `due_date`), per-document state, fee and claim location. No files.

- [ ] Tests: `test_wrong_code_five_times_locks_the_code`, `test_find_answers_the_same_for_unknown_email`, `test_unknown_token_is_404`, `test_form_is_404_until_enabled`, `test_submit_files_an_A_request_and_emails_the_link`, `test_oversize_and_disguised_files_are_rejected`.
- [ ] Implement, screenshot at 390px and desktop, commit.

### Task 6: Student portal and employee filing

**Files:** `PortalController`, `MyRequestController`, `Pages/StudentPortal/Requests.vue`, `Pages/RequestCenter/My/*`, portal nav, `resources/js/Layouts/navigation.js`; Test `SignedInFilingTest.php`.

- Portal (`student.portal`, `student.audit`): list, file, resubmit, cancel; identity from session `student_pisaysystemID`; series `S`; no email code.
- Employees (`permission:request-center.file`): same for series `I`, documents with audience `personnel`; empty catalogue shows "No documents for personnel yet."
- Nobody can open another person's request (404).

- [ ] Tests for each series and the cross-person 404. Implement, commit.

### Task 7: Staff queue and release

**Files:** `QueueController`, `Pages/RequestCenter/Queue/Index.vue`, `navigation.js`; Test `QueueTest.php`.

**Routes** (`permission:request-center.process`, prefix `/request-center/queue`): `GET /`, `GET {request}`, `POST {request}/receive`, `POST steps/{step}/complete`, `POST {request}/return`, `POST items/{item}/disapprove`, `POST {request}/release`, `POST attachments/{attachment}/verify`, `GET attachments/{attachment}` (streamed from S3), `POST walk-in`.

- Tabs: Needs my action, Ready for release, Returned, All. Sort by earliest open `due_date`, unreceived last. Paginate 15.
- ARTA time labels: `N days late` (red), `Due today` (amber), `N days left`, `Not started`, `Clock paused`, `Met`.
- Release form: claimed by, ID presented (both required). No document upload.
- Walk-in: staff files for someone at the counter, no email code, email optional.

- [ ] Tests: queue shows only steps the user can act on under "Needs my action"; attachment route is 403 without permission; release through HTTP. Implement, screenshot, commit.

### Task 8: Printable request slip and emails

**Files:** `RequestSlipPdf`, `resources/views/pdf/request-center/slip.blade.php`, mail classes and views; Test `SlipAndMailTest.php`.

- Slip follows form `PSHS-00-F-REG-12-Ver02-Rev3`: header, date, request number, documents and fees, purpose, scholar, batch, requester, contact, email, approval block, claimed by and date, then the claim slip. Add processing class, processing days, expected date and release date. mPDF `tempDir` = `sys_get_temp_dir()`. No purple or indigo.
- Routes: slip from the tracking page (token), the portal, My requests and the queue.
- Emails: code, submitted (with tracking link), returned (reason), ready for claiming (where, bring ID), released, disapproved (reason). Staff get an in-app notification through `NotificationService::notifyUser` when a step becomes theirs.

- [ ] Tests: PDF starts `%PDF` and contains the number; `Mail::assertSent` per transition; no mail to a blank walk-in email. Implement, render the PDF to PNG and check it, commit.

### Task 9: Whole-module check

- [ ] Run the RequestCenter tests, the existing StudentPortal and HR document request tests, `npm run check:theme`, `npx vite build`.
- [ ] Walk one alumni request from filing to release in tests or a preview harness; screenshot each screen at 390px and desktop and compare with the mockups.
- [ ] Add a Help Center entry for the queue and settings if `HelpCenterService` requires one for new pages.
- [ ] Report to Junlou; wait before merging.

## Not in Phase 1
Digital release (upload of the finished file, requester download, the charter's 20-minute timing for digitally available records): kept for future use.
Printed order of payment, walk-in tickets and Now Serving (Phase 2); ARTA dashboard and CSM (Phase 3); approver delegation on workflow steps. In Phase 1 the Accountant and Cashier complete their steps from the queue and type the OR number.
