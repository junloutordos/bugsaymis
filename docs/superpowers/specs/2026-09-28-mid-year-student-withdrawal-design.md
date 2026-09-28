# Mid-Year Student Withdrawal — Design Spec

**Date:** 2026-09-28
**Status:** Approved by user (Junlou), pending implementation plan

## 1. Problem

The withdrawal feature shipped earlier today (v2.64.076) only covers students who were enrolled but never assigned a section — a registrar bulk-confirms them from the Pending Placement page. It does not cover the much more common real-world case: a student who **was** actively attending, with a section assigned, and leaves **mid-year** for any reason (transfer, illness, financial hardship, family relocation, etc.). Registrar/Administrator staff need a way to withdraw such a student directly from the Students module, and — because the student was actually integrated into the system (class records, portal/mobile accounts, activity rosters, a Google Workspace account) — withdrawing them needs to actually remove them from active use of those systems, not just flip a status column nobody else checks.

## 2. Current state (verified in codebase)

- `student_enrollments.status` already has a `'withdrawn'` enum value (shipped today). The existing `EnrollmentController::markWithdrawn()` only ever handles the no-section case (`whereNull('section_id')`) and never touches the legacy `students.status` column.
- No occurrence of `'Withdrawn'` exists anywhere as a value of the legacy `students.status` column. Several other checks key off *that* legacy column instead of `student_enrollments.status`, and nothing keeps the two in sync:
  - `StudentPortal\AuthController::submitLink()` and the mobile `GoogleAuthController::link()` (one-time account linking) check `students.status IN ('Enrolled','Grade13')`.
  - `FacultyLoading\SectionController`'s roster page displays (but doesn't filter on) the legacy status.
- **Class Record** (`class_record_students`, one row per student per quarter, `is_active` boolean) has its own disconnected roster snapshot. `ClassRecordRosterService::candidatesQuery()` filters on `student_enrollments.status='enrolled'` only at the moment a student is *added* to a class record — once added, `ClassRecordStudentController::index()` reads only `class_record_students.is_active`, never re-checking enrollment status. An existing `transfer()` method (`ClassRecordStudentController.php:148-214`) already demonstrates the exact pattern for deactivating a student's row: `$classRecordStudent->update(['is_active' => false])`.
- **Student Portal / mobile app** access is session/token-based and never re-validated after initial login:
  - Web: `StudentPortalMiddleware` only checks a session key exists, no DB check at all, every request.
  - Mobile: `Student` model uses Sanctum's `HasApiTokens`; `auth:sanctum` validates a token exists but nothing re-checks the owning student's status per request.
  - `StudentCredential.status` (password-login gate) already exists as a field and is checked at login (`pending_verification`/`inactive`), but nothing in the codebase currently ever sets it to `'inactive'` — the mechanism exists, unused.
- **Google Workspace**: `WorkspaceProvisioningService::suspendEmployee()`/`reactivateEmployee()` already exist (wrapping `setEmployeeSuspension()` → `GoogleWorkspaceDirectoryService::setSuspended()`), explicitly scoped to employees only — the class docblock says students were deliberately left out pending exactly this kind of feature. The pattern (best-effort, logged, never blocks/rolls back the caller's own transaction) is already established and tested (`EnrollmentApplicationProvisioningTest::enrollment_still_succeeds_when_workspace_provisioning_fails`).
- **AMS activity rosters** (`AMS\ActivityController`) pull section membership from the legacy `section_students` mirror table with no status filter at all, in three places: seeding attendance when a section is added as a participant, removing a section participant, and viewing a section's roster/attendance for an activity.
- **Out of scope, confirmed with user**: the physical gate scan-in system (`AttendanceScanService::record()`) checks no student status at all today, for any reason (dropped/transferred/withdrawn can all already badge in) — this is a pre-existing gap unrelated to withdrawal specifically and is tracked separately, not part of this feature. Library reporting and FacultyLoading's roster *display* are left as-is.

## 3. Decisions (confirmed with user)

| Decision point | Choice |
|---|---|
| Entry point | New icon button (red `UserMinusIcon`) in Students → Active tab's Actions column |
| Permission | `students.enrollment.manage` (same as the existing withdrawal flow — not Administrator-only) |
| Reason | Structured dropdown (Transferred to another school / Illness or health reasons / Financial difficulty / Distance from school / Family relocated / Death / Other) + optional free-text detail (required if "Other") |
| Effective date | Editable date field, defaults to today |
| Side effects included | Class Record deactivation, Portal/mobile access revocation, Google Workspace suspension (all three per-withdrawal toggles) + AMS activity roster removal (see correction below) |
| Side-effect UI | Confirm modal shows the 3 per-withdrawal side effects as checkboxes, default-checked, independently toggleable |
| **Correction found during planning** | AMS roster removal was originally listed as a 4th checkbox, but it's implemented as a query-time filter (any withdrawn student is automatically excluded when a roster is viewed — the same category as Homeroom Attendance/Discipline, which already work this way with no per-instance toggle). A query filter can't be conditionally "remembered" per withdrawal with no stored flag, so this is a **permanent, always-on fix** applied by this feature, not a 4th checkbox. |
| Legacy `students.status` sync | Also set to `'Withdrawn'` as part of the core status change (fixes portal-linking / roster-display checks that key off this field, which the existing no-section flow never touched) |
| Gate scan-in access | Explicitly out of scope — tracked separately |

## 4. Design

### 4.1 Entry point

`resources/js/Pages/Students/Index.vue`: a new icon button next to View/Edit in the Active tab's row actions, visible when a new `can_withdraw_students` prop is true (`StudentController::index()` computes it the same way `can_manage_students` is computed today, but against `students.enrollment.manage`). Opens a modal collecting reason category, optional detail, effective date, and the 4 checkboxes.

### 4.2 Endpoint & orchestration

New `POST /students/{id}/withdraw` → `StudentController::withdraw()` → delegates to a new `app/Services/Registrar/WithdrawStudentService.php`.

```php
withdraw(int $studentId, array $data /* reason, reason_detail, effective_date, deactivate_class_records, revoke_portal_access, suspend_workspace */, User $actor): void
```

Inside one `DB::transaction()`:
1. Load the student's current-SY `StudentEnrollment` (must exist, `status='enrolled'`, `section_id` not null — a 422 guard if not, since a no-section student belongs on the Pending Placement flow instead).
2. Set `status = 'withdrawn'`; append an audit line to `notes` (same style as the existing flow: who, when, reason category + detail).
3. Set `students.status = 'Withdrawn'` (legacy column sync).
4. If `deactivate_class_records`: call `ClassRecordRosterService::deactivateForStudent($studentId, $schoolYearId)` — finds every `class_record_students` row for this student that is currently `is_active=true` and whose parent `ClassRecord.school_year_id` matches the current SY (via `class_record_quarter_id` → `class_record_quarters.class_record_id` → `class_records.school_year_id`), and sets `is_active=false` on each. Past scores/attendance are untouched (no delete, ever).
5. If `revoke_portal_access`: set `StudentCredential.status='inactive'` if a row exists, and delete all of the student's Sanctum tokens (`$student->tokens()->delete()`) so an already-open mobile session is killed immediately, not just blocked on next login.

After the transaction commits (never inside it, matching the existing provisioning precedent):

6. If `suspend_workspace`: call new `WorkspaceProvisioningService::suspendStudent(int $studentId): bool` (mirrors `suspendEmployee()`/`setEmployeeSuspension()` exactly, using `students.student_email` as the Workspace address) — best-effort, logged on failure, never re-throws, never rolls back the withdrawal already committed.

The AMS roster fix (4.5) needs no action at withdrawal time at all and no request flag — it's a permanent, always-on read-time query filter, not a data mutation tied to this specific withdrawal.

### 4.3 Portal/mobile re-entry block (not just token revocation)

Deleting existing tokens (4.2 step 5) handles an *already-open* mobile session. To stop a **future** login attempt (a still-valid Google-authenticated session re-hitting the API, or a fresh web portal Google sign-in) two small additions are needed, both checking the same simple condition — `students.status !== 'Withdrawn'` (deliberately narrow: this blocks specifically what this feature withdraws, not a general "must be actively enrolled" policy that would also affect dropped/transferred/graduated students, which was never asked for and is a separate, bigger decision):
- `StudentPortalMiddleware`: after the existing session-key check, look up the student by the session's `student_pisaysystemID` and reject (redirect to login with an error) if `status === 'Withdrawn'`.
- A new lightweight `EnsureStudentIsActive` middleware on the mobile `auth:sanctum` student route group (`routes/api.php`'s `mobile` prefix), rejecting with 403 under the same condition.

### 4.4 Google Workspace suspension

```php
public function suspendStudent(int $studentId): bool
{
    $student = DB::table('students')->where('id', $studentId)->first();
    if (! $student || ! str_ends_with(strtolower((string) $student->student_email), '@'.self::DOMAIN)) {
        return false;
    }
    try {
        $this->directory->setSuspended($student->student_email, true);
        return true;
    } catch (\Throwable $e) {
        logger()->error('WorkspaceProvisioningService: student suspend failed', [...]);
        return false;
    }
}
```

Exact structural mirror of `setEmployeeSuspension()` — no new patterns introduced.

### 4.5 AMS activity roster filter

`ActivityController`'s roster-*viewing* query (the one showing a section's participant list/attendance for an activity) gets a join against current-SY `student_enrollments` excluding `status='withdrawn'`. The two section-participant add/remove flows are **not** touched — those manage section-level activity membership, not the question of whether an individual withdrawn student still shows up when viewing that roster, which is the actual "remove from rosters" ask.

## 5. Error handling

- Attempting to withdraw a student with no current-SY enrollment, or one already inactive (dropped/transferred/completed/withdrawn), returns a 422 with a clear message — this endpoint is specifically for the "currently active, has a section" case; everything else already has its own path.
- Every side effect that touches an external system (Google Workspace) is best-effort and logged, never blocking or rolling back the core withdrawal — matches existing codebase precedent exactly.
- Side effects that only touch our own DB (Class Record, credentials, tokens) are inside the same transaction as the core status change, so a failure there **does** roll back the whole withdrawal — these are all local, low-risk operations where partial application (e.g., status flipped but Class Record still shows them active) would be a worse, silently-inconsistent state than failing the whole action and letting staff retry.

## 6. Testing plan

- Feature test: withdrawing an active, sectioned student sets `student_enrollments.status='withdrawn'`, `students.status='Withdrawn'`, and the audit note, with all reason/date fields correctly captured.
- Feature test: guard rejects withdrawing a student with no current enrollment or no section (422, directs toward the existing Pending Placement flow conceptually — message only, no redirect).
- Feature test: each of the 3 toggleable side effects, tested independently (`deactivate_class_records` on/off, `revoke_portal_access` on/off including a token-deletion assertion, `suspend_workspace` called with the right email — mock/fake the Workspace HTTP call, don't hit the real API in tests, matching how `WorkspaceProvisioningService`'s existing tests already do this).
- Feature test: the AMS roster-viewing query excludes a withdrawn student unconditionally (no flag involved) once their `student_enrollments.status` is `'withdrawn'`.
- Feature test: `StudentPortalMiddleware` and the new mobile middleware reject a withdrawn student's still-valid session/token.
- Permission test: a `students.enrollment.view`-only user gets 403 on the withdraw endpoint.

## 7. Out of scope

- Gate scan-in access control (tracked separately, not part of this feature).
- Any change to Library reporting or FacultyLoading's roster display.
- A general "block portal/mobile access for any non-enrolled status" policy — this feature only blocks the specific `'Withdrawn'` state it creates.
- Reactivating/un-withdrawing a student (undo) — not requested; if needed later, it's a separate feature mirroring this one in reverse.
