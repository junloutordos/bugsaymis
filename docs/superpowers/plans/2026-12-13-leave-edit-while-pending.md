# Edit a Pending Leave Application — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An employee can edit their own leave application until HR certifies it, and no approver can sign a version they did not see.

**Architecture:** A `revision` counter on `leave_applications`. Edit and stage processing both lock the row and re-check state. Approver screens send `seen_revision`. The filing form `Create.vue` doubles as the edit form.

**Tech Stack:** Laravel 12, Inertia 2, Vue 3 (plain JS), Tailwind, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-13-leave-edit-while-pending-design.md`

## Global Constraints

- Editable only when: signed-in user owns it, `status = pending`, `hr_officer_id` null, `cancellation_status` is not `pending`. Requires `hr.leave.file`.
- `control_no` and `filed_at` never change.
- Stale-version message, verbatim: `This application was edited, please review it again.` (validation error key `revision`).
- A missing `seen_revision` counts as 0.
- Migration is additive only (blue-green).
- Files go as base64 JSON, stored with `LeaveDocumentStore` on S3.
- No new emails or notifications.
- Tests: one PHPUnit run at a time. `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit <path>"`, run from `/Users/junlou/bugsaymis-docker`.
- Stage files by name. No push, merge or deploy.

## Review Focus

1. Two tabs of the edit form: the older one saves last. It must be refused, not overwrite (Task 2).
2. Editing only the reason of a late filing after the late window has closed. It must save and keep the flag (Task 2).
3. A wrong PIN on save. Nothing changes, no file is stored (Task 2).
4. Bulk approve with one edited item among unedited ones. Only the edited one is skipped, with the message (Task 3).
5. Leave with an approved-type change from a calendar-day type to a weekday type. Days are recounted (Task 2).

---

### Task 1: Revision columns, editability, stale-version guard

**Files:**
- Create: `database/migrations/2026_12_13_100000_add_revision_to_leave_applications.php`
- Modify: `app/Models/HR/LeaveApplication.php`, `app/Services/HR/ApprovalService.php` (`processLeave`), `app/Http/Controllers/HR/LeaveApplicationController.php` (`approve`, `canOpenDocument`)
- Test: `tests/Feature/HR/LeaveEditTest.php` (new; uses `RefreshDatabase`, `AssumesSignerPin`; fixtures as in `LeaveFilingHttpTest`, test now `2026-12-10 09:00` Asia/Manila)

**Interfaces — Produces:**
- Columns `revision` unsignedInteger default 0, `edited_at` timestamp nullable; both fillable, `edited_at` cast `datetime`, `revision` cast `integer`.
- `LeaveApplication::isEditableBy(User $user): bool` (ownership and state only, not the permission).
- `ApprovalService::processLeave(..., User $approver, int $seenRevision = 0): void`

- [ ] **Step 1: Write failing tests**
  - `test_editability`: true for owner on `pending`; false for another user, for `hr_verified`, `forwarded`, `approved`, `rejected`, `cancelled`, and for `pending` with `cancellation_status = 'pending'`.
  - `test_certifying_an_outdated_version_is_refused`: application with `revision = 1`; HR posts `hr.leave.approve` with `stage=hr_officer, action=certified` and no `seen_revision`, then `seen_revision = 0`: both `assertSessionHasErrors('revision')`, status stays `pending`, `digital_signatures` count 0. With `seen_revision = 1`: status `hr_verified`.
  - `test_rejecting_an_outdated_version_is_refused`: same with `action=rejected`.
  - `test_auh_recommender_can_open_the_supporting_document`: user with no leave permission set as `auh_id`; `Storage::fake('s3')` with the file present; `hr.leave.document` returns 200.
- [ ] **Step 2: Run** `tests/Feature/HR/LeaveEditTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** In `processLeave`, first thing inside the transaction: `$application = LeaveApplication::lockForUpdate()->findOrFail($application->id);`, then throw `ValidationException` on `(int) $application->revision !== $seenRevision`, before the status check. The controller passes `(int) $request->input('seen_revision', 0)` and calls `$leaveApplication->refresh()` afterwards, because the service now works on its own instance and `is_auto_approved` is read next. In `canOpenDocument`, `academic_unit_head_id` → `auh_id`.
- [ ] **Step 4: Run** `LeaveEditTest.php`, then `LeaveApprovalWorkflowTest.php` and `LeaveHeadOfAgencyAutoApprovalTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(leave): revision guard so approvers sign only the version they saw`

### Task 2: Edit and update endpoints

**Files:**
- Modify: `routes/web.php` (beside `hr.leave.show`), `LeaveApplicationController.php`
- Test: `tests/Feature/HR/LeaveEditTest.php`

**Interfaces — Consumes:** Task 1. **Produces:**
- `GET /hr/leave/{leaveApplication}/edit` `hr.leave.edit` → `edit()`: renders `HR/Leave/Create` with the `create()` props plus `application` {id, control_no, revision, leave_type_id, leave_type_code, dates (from `leaveDates()`), leave_details, leave_details_specify, reason, emergency_declared, has_document}.
- `PUT /hr/leave/{leaveApplication}` `hr.leave.update` → `update()`: same fields as `store` plus `remove_document` (nullable boolean), `seen_revision` (integer), `pin`. Redirects to `hr.leave.show` with success `Leave application updated.`
- `show()` gains prop `canEdit` (bool: `isEditableBy` and `hr.leave.file`).

- [ ] **Step 1: Write failing tests**
  - `test_owner_updates_type_dates_reason`: values changed, `days_applied` recounted, `revision` 1, `edited_at` set, `control_no` and `filed_at` unchanged, one new `submission` signature with `metadata.revision = 1`.
  - `test_only_owner_with_permission_can_edit`: other user 403 on both routes; owner without `hr.leave.file` 403.
  - `test_cannot_edit_once_certified_or_cancellation_pending`: 409 on both routes, row unchanged.
  - `test_changed_dates_are_checked_as_of_today`: VL with `min_days_notice = 5`, move to `2026-12-12` without tick → errors `late_filing_ack`; with tick → `filing_flag = short_notice`, `emergency_declared` true. Moving to a date beyond `max_days_after` → errors `dates`.
  - `test_unchanged_dates_keep_the_flag_after_the_window_closes`: late SL, set test now 60 days later, edit reason only → saves, `filing_flag` still `late`, `emergency_declared` unchanged.
  - `test_type_change_recounts_days`: Maternity (calendar) Fri–Mon = 4 → VL = 2.
  - `test_stale_edit_is_refused`: `revision = 1`, `seen_revision = 0` → errors `revision`, row unchanged.
  - `test_wrong_pin_changes_nothing`: signer has a PIN, wrong one sent with a new document → errors `pin`, row unchanged, `Storage::disk('s3')` empty.
  - `test_document_keep_replace_remove`: no field keeps the key; new base64 replaces it; `remove_document = true` nulls it. Old S3 objects are not deleted.
  - `test_head_of_agency_can_edit_until_hr_certifies`.
- [ ] **Step 2: Run.** Expected: FAIL (route not defined).
- [ ] **Step 3: Implement.** Extract lines 208–242 of `store` into `private function flashBalanceWarnings(User $user, LeaveType $type, float $days): void` and reuse. "Changed" means a different `leave_type_id` or sorted dates differing from `leaveDates()`. Order in `update`: authorize → `abort_unless(owner, 403)` → `abort_unless(isEditableBy, 409)` → validate → filing rules (only if changed) → `requirePin` → store new document → transaction (lock row, re-check `isEditableBy` 409, `seen_revision` match, update, `revision + 1`, `edited_at = now()`) → `performSign` stage `submission`, content `LeaveApplication::class.$id.'submission'.$revision`, `extraMeta ['revision' => $revision]`, with the same warning redirect as `approve` if it returns false. `edit()` passes `credits` etc. through a private method shared with `create()`.
- [ ] **Step 4: Run** `LeaveEditTest.php` and `LeaveFilingHttpTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(leave): edit and re-sign a pending application`

### Task 3: Approvals Inbox carries the revision

**Files:**
- Modify: `app/Services/ApprovalInboxService.php` (`normaliseLeaveApplication`), `app/Http/Controllers/ApprovalInboxController.php` (`bulkApprove`), `resources/js/Pages/Approvals/Inbox.vue`
- Test: `tests/Feature/HR/LeaveEditTest.php`

**Interfaces — Produces:** inbox item keys `revision` (int); field `Edited` (`M d, Y h:i A`) in "Leave Details" and in `details` rows, only when `edited_at` is set. `bulk-approve` accepts `revisions: {id: int}`.

- [ ] **Step 1: Write failing tests**
  - `test_inbox_item_shows_revision_and_edited_date`.
  - `test_inbox_approve_and_decline_refuse_an_outdated_version`: `approvals.approve` / `approvals.decline` without `seen_revision` on `revision = 1` → errors `revision`, still `pending`.
  - `test_bulk_approve_skips_only_the_edited_item`: two items, one edited, `revisions` stale for it → `approved` has one id, `skipped[0].reason` is the stale message.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** The per-item sub-request in `bulkApprove` gets `seen_revision` from `revisions[$id] ?? 0`. In `Inbox.vue`: add `seen_revision: item.revision` to the approve payload and the decline payload; `submitBulk` sends `revisions` built from the selected items; approve and decline `onError` show `errors.revision` and reload the inbox.
- [ ] **Step 4: Run** `LeaveEditTest.php`, `ApprovalInboxServiceAuhTest.php`, `ApprovalInboxControllerAuhTest.php`, `tests/Feature/Delegation/LeaveDelegationTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(inbox): refuse approval of an edited leave the approver has not seen`

### Task 4: Screens

**Files:**
- Modify: `resources/js/Pages/HR/Leave/Create.vue`, `resources/js/Pages/HR/Leave/Show.vue`

**Interfaces — Consumes:** `application` prop, `canEdit`, routes `hr.leave.edit` / `hr.leave.update`.

- [ ] **Step 1: `Create.vue` edit mode** (prop `application`, default null). Prefill type (including the "Other purpose" group), dates, details, reason, tick. Title `Edit Leave Application`, button `Save Changes`, confirm label `Sign & Save`. `form.put` with `seen_revision`. Document field shows "A file is attached" with a `Remove` checkbox when `has_document`. While type and dates equal the originals, skip the filing check (`filing = null`) and keep the original tick. The prefill must not be wiped by the type/date watcher that clears `late_filing_ack`. Show `form.errors.revision` above the actions.
- [ ] **Step 2: `Show.vue`.** `Edit` button when `canEdit`; "Edited on <date>" (en-PH) under the header when `edited_at`; approve form sends `seen_revision: application.revision` (set at submit time, not at setup); show `errors.revision` in a visible banner and close the PIN modal.
- [ ] **Step 3: Verify.** `npm run build` succeeds. Screenshot the edit form and Show page at desktop and 390px width using the Vite preview + stub layout method (no dev login).
- [ ] **Step 4: Run** `tests/Feature/HR` and `tests/Feature/Delegation` once. Expected: PASS.
- [ ] **Step 5: Commit** `feat(leave): edit button and prefilled form`
