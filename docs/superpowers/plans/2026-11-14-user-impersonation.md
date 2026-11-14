# User Impersonation ("View as") Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an Administrator view the system as any active employee or student (with a required reason, 60-minute cap, full audit), where signing/PIN approvals run in a rolled-back "Rehearsal".

**Architecture:** A session-based swap: `Auth::login($target)` for employees, the four `student_*` portal session keys for students, with the admin's id kept in the session. One middleware (`EnforceImpersonation`) handles expiry, blocked routes and the Rehearsal transaction. Signing is detected at two choke points (`DigitalSignatureService::verifyPin` and the `DigitalSignature::creating` event) which flag the request for rollback.

**Tech Stack:** Laravel 12 / PHP 8.4, PHPUnit 11 (class-style tests in `tests/Feature`), Vue 3 `<script setup>` + Inertia 2, Tailwind 3.

**Spec:** `docs/superpowers/specs/2026-11-14-user-impersonation-design.md`

## Global Constraints

- Work on branch `devoct2026` (the primary checkout may be stale — confirm with `git branch --show-current` and the worktree notes before editing). Stage files by path; never `git add -A`; never `--no-verify`. Do NOT push or deploy.
- Only role `Administrator` (`isSuperAdmin()`) may start; new permission string `impersonation.start`.
- Reason required (min 5 chars, max 255). Cap = `config('impersonation.max_minutes')`, default `60`.
- Targets blocked: Administrators, inactive users (`status = 'inactive'`), self, a user already being impersonated, nesting. Students blocked when `status = 'Withdrawn'`.
- Migrations additive and nullable only (`->after()`), with `down()`. Blue-green safe.
- File uploads, if any, are base64 JSON — never multipart. S3 only via `Storage::disk('s3')`.
- Vue: plain JS, `<script setup>`, Heroicons outline, existing `App*` components, indigo-minimal palette (no gradients, glass or blobs); banner uses amber for the warning state.
- Dates/currency in `en-PH`.
- Test DB: tests use MySQL `bugsaymis_test`; other tools run in parallel, so use a scratch DB: create `bugsaymis_test_imp` and run `DB_DATABASE=bugsaymis_test_imp`. Test command: `cd /Users/junlou/bugsaymis-docker && docker compose exec -e DB_DATABASE=bugsaymis_test_imp php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=<Name>"`.
- Plan-time adjustments to the spec (flag to the user): (a) signing choke point is `verifyPin` + the `DigitalSignature` creating event, not a refactor of ~10 controllers (every PIN check already funnels through `verifyPin`); (b) while impersonating, ALL outbound mail is suppressed and logged (not just mail to the target) so a test session cannot email real approvers; (c) S3 sandbox is a decorating adapter, bucket lifecycle expiry of `impersonation-sandbox/` is a separate infra step for the user.

## Review Focus

1. Admin loses Administrator role or is deactivated mid-session → impersonation ends on the next request (Task 4).
2. Target becomes inactive / student becomes Withdrawn mid-session → ends and returns to the admin (Task 4, 7).
3. Exception thrown inside a Rehearsal request → still rolled back, and the real error payload returned (Task 8).
4. Target has NO PIN set (signature auto-records without `verifyPin`) → still detected as signing and rolled back (Task 8).
5. Logout / session invalidation while impersonating leaves no impersonation keys and no stuck target login (Task 3).

---

## File Structure

| File | Responsibility |
|---|---|
| `config/impersonation.php` | cap, blocked route names, sandbox prefix, `allow_real_commit` flag |
| `database/migrations/2026_11_14_100000_add_impersonator_id_to_audit_tables.php` | nullable `impersonator_id` on `audit_logs`, `student_audit_logs` |
| `database/seeders/ImpersonationPermissionSeeder.php` | `impersonation.start` → Administrator |
| `app/Services/Impersonation/ImpersonationService.php` | start/leave/expire/state for employees and students; rehearsal flag |
| `app/Http/Controllers/Admin/ImpersonationController.php` | `start`, `startStudent`, `leave`, `candidates`, `rolePreview`, dev `resetPin` |
| `app/Http/Middleware/EnforceImpersonation.php` | expiry, blocked routes, PIN injection, Rehearsal transaction |
| `app/Listeners/SuppressMailWhileImpersonating.php` | cancels `MessageSending`, logs |
| `app/Support/Impersonation/SandboxS3Adapter.php` | Flysystem decorator: writes to sandbox prefix, reads sandbox-then-real |
| `app/Observers/DigitalSignatureObserver.php` | `creating` → mark Rehearsal |
| `resources/js/Components/Impersonation/ImpersonationBanner.vue`, `ImpersonateModal.vue`, `ImpersonationLauncher.vue` | UI |
| `tests/Feature/Impersonation/*Test.php` | tests per task |

---

### Task 1: Foundations (config, migration, permission, model fields)

**Files:**
- Create: `config/impersonation.php`, `database/migrations/2026_11_14_100000_add_impersonator_id_to_audit_tables.php`, `database/seeders/ImpersonationPermissionSeeder.php`
- Modify: `app/Models/AuditLog.php`, `app/Models/StudentAuditLog.php` (add `impersonator_id` to `$fillable` — fillable can lie, so also assert via a test), `database/seeders/DatabaseSeeder.php` only if other permission seeders are listed there
- Test: `tests/Feature/Impersonation/FoundationTest.php`

**Interfaces:**
- Produces: `config('impersonation.max_minutes')` (int 60), `config('impersonation.blocked_routes')` (array of route names, filled in Task 4), `config('impersonation.sandbox_prefix')` (`'impersonation-sandbox/'`), `config('impersonation.allow_real_commit')` (bool from `env('IMPERSONATION_ALLOW_REAL_COMMIT', false)`); permission `impersonation.start`; columns `audit_logs.impersonator_id`, `student_audit_logs.impersonator_id` (nullable unsignedBigInteger, indexed).

- [ ] **Step 1: Write failing `FoundationTest`**: `test_audit_tables_have_nullable_impersonator_id` (Schema::hasColumn on both), `test_audit_models_persist_impersonator_id` (create an `AuditLog` and a `StudentAuditLog` with `impersonator_id => 7`, reload, assert 7), `test_seeder_grants_permission_to_administrator_only` (run `ImpersonationPermissionSeeder`; Administrator role has `impersonation.start`, a `Staff` role does not).
- [ ] **Step 2: Run** `--filter=FoundationTest`; expect FAIL (column/seeder missing).
- [ ] **Step 3: Implement** the config, the migration (`->after('user_id')` on `audit_logs`, `->after('pisaysystem_id')` on `student_audit_logs`, `down()` drops both), the seeder (follow `PayrollWorkbenchPermissionSeeder` shape; idempotent `firstOrCreate`), the `$fillable` additions.
- [ ] **Step 4: Migrate dev** (`php artisan migrate --path=database/migrations/2026_11_14_100000_add_impersonator_id_to_audit_tables.php`), run the seeder (`php artisan db:seed --class=ImpersonationPermissionSeeder`), run tests; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): config, audit columns, permission`.

### Task 2: ImpersonationService — employee start/leave/state

**Files:**
- Create: `app/Services/Impersonation/ImpersonationService.php`
- Test: `tests/Feature/Impersonation/ImpersonationServiceTest.php`

**Interfaces:**
- Produces (all in `App\Services\Impersonation\ImpersonationService`, constructor-injectable, no static state):
  - `start(User $admin, User $target, string $reason, Request $request): void` — validates (throws `ValidationException` keyed `user_id`/`reason`), clears any ActingAs substitution (`ActingAsService::exit($request, 'impersonation')`), writes session keys `impersonator_id`, `impersonation_started_at` (ISO), `impersonation_reason`, `impersonation_kind` (`'employee'`), `Auth::login($target)`, `session()->regenerate()`, logs `impersonation.started`.
  - `leave(Request $request, string $why = 'manual'): ?User` — restores the admin (`Auth::loginUsingId`), forgets all impersonation keys, regenerates the session, logs `impersonation.ended` (or `.expired` when `$why === 'expired'`); returns the admin or null when not impersonating.
  - `isActive(Request $request): bool`, `impersonatorId(Request $request): ?int`, `expiresAt(Request $request): ?Carbon`, `hasExpired(Request $request): bool`.
- Consumes: `AuditLogger::log(array)`.

- [ ] **Step 1: Write failing tests**: admin starts → `Auth::id()` is target, `impersonatorId` is admin; `leave` restores admin and clears keys; rules each throw `ValidationException`: Administrator target, inactive target (`status='inactive'`), self, already impersonating (nesting), reason under 5 chars; non-Administrator caller rejected (abort 403 in the service guard); `hasExpired` true after `Carbon::setTestNow(+61 min)`.
- [ ] **Step 2: Run** `--filter=ImpersonationServiceTest`; expect FAIL.
- [ ] **Step 3: Implement** the service; log via `AuditLogger::log(['action' => 'impersonation.started', 'new_values' => [...target id, reason]])` — confirm `AuditLog` column names from the migration `2026_02_13_000000_create_audit_logs_table.php` and adapt.
- [ ] **Step 4: Run tests**; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): service for employee start/leave`.

### Task 3: Controller, routes, logout hygiene

**Files:**
- Create: `app/Http/Controllers/Admin/ImpersonationController.php`
- Modify: `routes/web.php` (inside the authenticated group near `users.*` routes), `app/Http/Controllers/Auth/AuthenticatedSessionController.php:destroy` (nothing needed if the session is invalidated — assert with a test), `bootstrap/app.php` (throttle alias unchanged; use `throttle:10,1`)
- Test: `tests/Feature/Impersonation/ImpersonationRoutesTest.php`

**Interfaces:**
- Produces named routes: `POST /impersonate/start` → `impersonate.start` (`permission:impersonation.start`, `throttle:10,1`; JSON `{user_id, reason}`; returns `{redirect: route('dashboard')}`), `POST /impersonate/leave` → `impersonate.leave` (auth only, deliberately NOT permission-gated), `GET /impersonate/candidates?q=&role=` → `impersonate.candidates` (permission-gated; returns up to 20 `{id, name, position, roles[], kind:'employee'}`; employees only, active, non-Administrator; `role` filter returns users holding that role), `GET /impersonate/role-preview/{role}` → `impersonate.role-preview` (first matching active user; 404 when none).
- Candidates recent list: last 5 target ids kept in the admin's session `impersonation_recent`.

- [ ] **Step 1: Write failing tests**: Administrator `postJson` start → 200 + redirect, then `GET /dashboard` is the target; Staff user → 403; missing reason → 422; `leave` returns the admin; `leave` is callable while impersonating even though the target lacks `impersonation.start`; throttle (11th call → 429); logout while impersonating → both guards empty and `session('impersonator_id')` null on the next request (Review Focus 5); `candidates?q=` excludes Administrators and inactive users.
- [ ] **Step 2: Run** `--filter=ImpersonationRoutesTest`; expect FAIL.
- [ ] **Step 3: Implement** controller (thin; logic in the service), routes with names above.
- [ ] **Step 4: Run tests**; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): start/leave routes`.

### Task 4: EnforceImpersonation middleware — expiry, ended-admin, blocked routes

**Files:**
- Create: `app/Http/Middleware/EnforceImpersonation.php`
- Modify: `bootstrap/app.php` (append to the `web` group after `EnsureActingAsWindowValid`), `config/impersonation.php` (`blocked_routes`)
- Test: `tests/Feature/Impersonation/EnforceImpersonationTest.php`

**Interfaces:**
- Consumes: `ImpersonationService::{isActive, hasExpired, leave, impersonatorId}`.
- Behaviour: on every web request while impersonating: (1) expired → `leave($request,'expired')` and redirect to `route('dashboard')` with flash warning; (2) the admin (`impersonatorId`) no longer exists, is inactive, or is no longer Administrator → full logout + redirect `/login` (Review Focus 1); (3) the target became inactive → `leave` + flash (Review Focus 2); (4) the route name is in `config('impersonation.blocked_routes')` → 403 via `abort(403, 'This action is not available while viewing as another user.')` and an `impersonation.blocked` audit entry. `impersonate.leave` is always exempt.
- `blocked_routes` initial list (enumerate real names with `php artisan route:list --json` and keep only those that exist): `password.update`, `profile.signature.pin`, `profile.signature.save`, `profile.destroy` (if present), the Google relink routes, `student-portal.link.submit`, role-assignment routes under `users.*`/`admin.users.*` (`roles.assign` family), `impersonate.start`, `impersonate.student.start`.

- [ ] **Step 1: Write failing tests**: expiry via `Carbon::setTestNow`; admin demoted mid-session; target set `status='inactive'`; each name in `blocked_routes` resolves via `Route::has()` (guard against rot); a blocked route returns 403 while impersonating and works normally when not; blocked attempt writes an `impersonation.blocked` audit row.
- [ ] **Step 2: Run** `--filter=EnforceImpersonationTest`; expect FAIL.
- [ ] **Step 3: Implement** middleware and register it.
- [ ] **Step 4: Run tests**; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): expiry and blocked-action enforcement`.

### Task 5: Audit stamping + readable phrases

**Files:**
- Modify: `app/Services/AuditLogger.php`, `app/Services/StudentAuditLogger.php`, `app/Services/AuditLogPresenter.php` (add `PHRASES` for `impersonation.started`, `.ended`, `.expired`, `.blocked`, `.rehearsal`), `app/Http/Controllers/Reports/AuditLogController.php` (+ student one) to expose and filter `impersonator_id`; matching Vue report pages show "by <admin>"
- Test: `tests/Feature/Impersonation/AuditStampingTest.php`

**Interfaces:**
- Produces: `ImpersonationService::currentImpersonatorId(): ?int` (reads `request()->hasSession()` session key `impersonator_id`; null otherwise). `AuditLogger::log` and `StudentAuditLogger::log` merge `impersonator_id` automatically unless already supplied.

- [ ] **Step 1: Write failing tests**: an audit row created while impersonating has `impersonator_id` = admin and `user_id` = target; outside impersonation it is null; student log row stamped when `student_impersonated_by` is in session (key introduced in Task 7); presenter returns a plain sentence for each new action (no raw code).
- [ ] **Step 2: Run** `--filter=AuditStampingTest`; expect FAIL.
- [ ] **Step 3: Implement** stamping (guard `request()->hasSession()` — jobs and console have no session) and presenter phrases.
- [ ] **Step 4: Run tests** plus existing `AuditLoggerUrlTest`; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): attribute audit rows to the admin`.

### Task 6: Employee UI — banner, launcher, shared props

**Files:**
- Create: `resources/js/Components/Impersonation/ImpersonationBanner.vue`, `ImpersonateModal.vue`, `ImpersonationLauncher.vue`
- Modify: `app/Http/Middleware/HandleInertiaRequests.php` (new shared prop `impersonating`: `null | {name, roles, started_at, expires_at, reason, kind, rehearsal_enabled, allow_real_commit}`; add `auth.canImpersonate`), `resources/js/Layouts/AdminLayout.vue` (banner fixed above the header, tab title prefix `[VIEW AS] `, launcher in the header for admins), `resources/js/Pages/Users/Index.vue` ("View as" row action, hidden for Administrators/inactive)
- Test: `tests/Feature/Impersonation/SharedPropsTest.php` (Inertia assertions); manual browser check

**Interfaces:**
- Banner: shows "Viewing as {name} ({roles}) · {mm:ss} left · Exit"; Exit does `axios.post(route('impersonate.leave'))` then `window.location = response.redirect`. Launcher: search box → `route('impersonate.candidates')`, "Preview role" dropdown → `impersonate.role-preview`, recent list; picking opens `ImpersonateModal` (reason textarea, required) → `axios.post(route('impersonate.start'), {user_id, reason})`. JSON only.

- [ ] **Step 1: Write failing `SharedPropsTest`**: `impersonating` is null normally; populated (with `expires_at`) while impersonating; `auth.canImpersonate` true only for the Administrator.
- [ ] **Step 2: Run**; expect FAIL.
- [ ] **Step 3: Implement** the prop and the three components; wire the layout and the Users page.
- [ ] **Step 4: Run tests + `npm run build`** (use the `build` skill); then click-test on dev via Vite preview (per `reference_ui_preview_without_login` — dev login is Google-only, never forge a session): banner visible at phone width, Exit works.
- [ ] **Step 5: Commit** `feat(impersonation): banner and launcher UI`.

### Task 7: Student impersonation

**Files:**
- Modify: `app/Services/Impersonation/ImpersonationService.php`, `app/Http/Controllers/Admin/ImpersonationController.php`, `routes/web.php`, `app/Http/Middleware/StudentPortalMiddleware.php`, `app/Http/Middleware/EnforceImpersonation.php`, `app/Services/StudentAuditLogger.php`, `resources/js/Layouts/StudentPortalLayout.vue`, student profile page (`/students/{id}`) and the launcher (students in search with `kind:'student'`)
- Test: `tests/Feature/Impersonation/StudentImpersonationTest.php`

**Interfaces:**
- Produces: `startStudent(User $admin, Student $student, string $reason, Request $request): void` (sets `student_pisaysystemID`, `student_grade_level`, `student_name`, `student_google_email` (nullable), `student_impersonated_by`, `impersonation_started_at`, `impersonation_reason`, `impersonation_kind='student'`; the admin's web login is untouched), `leaveStudent(Request $request, string $why = 'manual'): void` (forgets those keys). Route `POST /impersonate/student/start` → `impersonate.student.start`; leave reuses `impersonate.leave` (service dispatches on `impersonation_kind`).
- `StudentPortalMiddleware`: when `student_impersonated_by` is set, skip only the Google-link recheck; keep the Withdrawn check (it ends the session → Review Focus 2).

- [ ] **Step 1: Write failing tests**: start sets keys and `GET student-portal.dashboard` returns 200 as that student; no Google link row needed; Withdrawn student rejected at start and ends a running session; expiry clears keys; a normal student (no flag) with a missing link is still logged out; student audit rows carry `impersonator_id`; the admin cannot start a student impersonation while impersonating an employee.
- [ ] **Step 2: Run**; expect FAIL.
- [ ] **Step 3: Implement** as above; grade level derived the same way `StudentPortal\AuthController` does at lines ~205–213 (reuse, do not copy logic if a helper can be extracted).
- [ ] **Step 4: Run tests**; click-test the portal banner at phone width.
- [ ] **Step 5: Commit** `feat(impersonation): view as student`.

### Task 8: Rehearsal core (signing detection + rollback)

**Files:**
- Create: `app/Observers/DigitalSignatureObserver.php`, tests
- Modify: `app/Services/DigitalSignatureService.php` (`verifyPin`), `app/Providers/AppServiceProvider.php` (register observer), `app/Http/Middleware/EnforceImpersonation.php`, `app/Services/Impersonation/ImpersonationService.php`
- Test: `tests/Feature/Impersonation/RehearsalTest.php`

**Interfaces:**
- Produces on the service: `markRehearsal(): void`, `isRehearsing(): bool` (request-scoped; bound as a singleton and reset per request).
- `DigitalSignatureService::verifyPin(User $user, string $pin): bool` — when `ImpersonationService::isImpersonatingEmployee()` it calls `markRehearsal()` and returns `true` without touching `RateLimiter`/`Hash` (never counts toward the target's lockout).
- `DigitalSignatureObserver::creating(DigitalSignature $s): void` → `markRehearsal()` when impersonating (covers targets with no PIN — Review Focus 4).
- Middleware for impersonated non-GET/HEAD employee requests: if `pin` input absent, `$request->merge(['pin' => '000000'])`; `DB::beginTransaction()`; run the pipeline in try/finally; commit when `! isRehearsing()`, otherwise `DB::rollBack()`, flash `impersonation_rehearsal=true`, set header `X-Impersonation-Rehearsal: 1`, write an `impersonation.rehearsal` audit entry (written AFTER the rollback so it persists). On exception: rollback if rehearsing, rethrow (Review Focus 3).

- [ ] **Step 1: Write failing tests** using a route that calls `DigitalSignatureService::sign` (use an existing signing endpoint, e.g. a minimal approval route from the Approvals tests, or a test-only route registered in the test): (a) target with a PIN, any pin value → 200, **no** `digital_signatures` row and no state change persisted, response header present; (b) target with no PIN → same (observer path); (c) exception after marking → rollback and the error JSON payload (`ErrorRenderer` shape) returned; (d) a non-signing write by the same impersonated user (e.g. profile phone update) **is** committed and stamped; (e) real PIN lockout counter untouched (`RateLimiter::attempts('signature-pin:'.$id) === 0`); (f) non-impersonated PIN verification behaviour unchanged (existing signature tests still pass).
- [ ] **Step 2: Run** `--filter=RehearsalTest`; expect FAIL.
- [ ] **Step 3: Implement** as specified. Nested-transaction note: Laravel uses savepoints, so this works under `RefreshDatabase`.
- [ ] **Step 4: Run** `--filter="RehearsalTest|Signature|Approval"` to catch regressions in the existing signing suites; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): rehearsal for signing and PIN approvals`.

### Task 9: Rehearsal/impersonation side effects (mail, S3, chat read receipts)

**Files:**
- Create: `app/Listeners/SuppressMailWhileImpersonating.php`, `app/Support/Impersonation/SandboxS3Adapter.php`
- Modify: `app/Providers/AppServiceProvider.php` (listen to `Illuminate\Mail\Events\MessageSending`; return `false` and log `impersonation.mail_suppressed` with subject+recipients), `app/Services/Impersonation/ImpersonationService.php` (`markRehearsal()` swaps the `s3` disk with `Storage::set('s3', ...)` wrapping the original via `SandboxS3Adapter`), `app/Http/Controllers/ChatController.php::markAsRead` (no-op returning the normal JSON when impersonating), any presence/read-receipt broadcast found by `grep -rn "broadcast(\|ShouldBroadcast" app` that reveals the target's activity
- Test: `tests/Feature/Impersonation/SideEffectsTest.php`

**Interfaces:**
- `SandboxS3Adapter(FilesystemAdapter $real, FilesystemAdapter $sandbox, string $prefix)` implements `League\Flysystem\FilesystemAdapter`: `write`, `writeStream`, `delete`, `move`, `copy`, `createDirectory`, `setVisibility` act on the sandbox under `$prefix`; `read`, `readStream`, `fileExists`, `lastModified`, `fileSize`, `mimeType` read sandbox first, else real; `delete` never touches the real file.

- [ ] **Step 1: Write failing tests**: (a) `Mail::raw` while impersonating sends nothing (assert via the real `MessageSending` event with the array transport and a sent-count of 0) and an audit row is written; mail is delivered normally when not impersonating; (b) adapter unit test with two in-memory Flysystem adapters: write lands only in sandbox under the prefix, read falls through to real, delete of a real key leaves it intact; (c) `markAsRead` while impersonating does not change `last_read_at`.
- [ ] **Step 2: Run** `--filter=SideEffectsTest`; expect FAIL.
- [ ] **Step 3: Implement.** Queue needs no change: `QUEUE_CONNECTION=database` shares the DB, so jobs queued during Rehearsal roll back with it (assert in Task 8 test (a) by checking the `jobs` table is unchanged).
- [ ] **Step 4: Run tests**; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): suppress mail, sandbox S3, skip read receipts`.

### Task 10: Signing inventory guard

**Files:**
- Create: `tests/Feature/Impersonation/SigningChokePointGuardTest.php`
- Modify: whatever the sweep finds

**Interfaces:** none produced.

- [ ] **Step 1: Write the guard test**: scan `app/` (PHP files) for `Hash::check(` applied to a PIN, `new DigitalSignature`, `DigitalSignature::create`, and `DigitalSignature::insert`; assert the set of matching files equals an explicit allowlist (`DigitalSignatureService.php` only, after the sweep). A new stray path fails the test with a message pointing to the spec.
- [ ] **Step 2: Run**; it fails if other writers exist. For each extra writer found (check also `electronic_signature` stamps and `*_signed_at` writes in `app/Services/ClassRecord`, `IPCRV2`, `HomeroomAttendance`, `ResidenceHall`, `Committee`, `Payroll`), route it through `DigitalSignatureService::sign` or call `ImpersonationService::markRehearsal()` before it writes; list them in the commit message.
- [ ] **Step 3: Run** the guard plus `RehearsalTest`; expect PASS.
- [ ] **Step 4: Commit** `test(impersonation): guard signing choke points`.

### Task 11: Dev-only real commit and PIN reset

**Files:**
- Modify: `ImpersonationService`, `ImpersonationController` (`resetPin`), `routes/web.php`, `ImpersonationBanner.vue`, `.env.example` (`IMPERSONATION_ALLOW_REAL_COMMIT=false`)
- Test: `tests/Feature/Impersonation/DevRealCommitTest.php`

**Interfaces:**
- Session flag `impersonation_commit_real` settable by `POST /impersonate/commit-mode` (`impersonate.commit-mode`, JSON `{enabled: bool}`); honoured only when `config('impersonation.allow_real_commit')` is true; when honoured, `verifyPin` performs the real check (so it needs the real PIN) and `markRehearsal()` is a no-op. `POST /impersonate/dev-reset-pin` (`impersonate.dev-reset-pin`, JSON `{pin}`, 404 unless the flag is true) sets the target's PIN via `DigitalSignatureService::setPin`.
- Prod default is false and the routes 404 there.

- [ ] **Step 1: Write failing tests**: with the flag false both routes 404 and Rehearsal stays on; with it true commit mode makes a signing request persist; `dev-reset-pin` changes the target's hash only.
- [ ] **Step 2: Run**; expect FAIL. **Step 3: Implement.** **Step 4: Run**; expect PASS.
- [ ] **Step 5: Commit** `feat(impersonation): dev-only real commit and PIN reset`.

### Task 12: Docs, sidebar, full verification

**Files:**
- Modify: `resources/js/Layouts/navigation.js` (Admin entry only if a page is needed — launcher is in the header, so skip if redundant), Help Center content following the existing article pattern (locate via `app/Services/HelpCenterService.php`), `docs/superpowers/specs/2026-11-14-user-impersonation-design.md` (record the plan-time adjustments)
- Test: full suite subset

- [ ] **Step 1: Add the Help article** (Administrator-only audience): what it does, Rehearsal meaning, blocked actions, 60-minute cap.
- [ ] **Step 2: Run** `php artisan test --filter=Impersonation` and the existing Auth, Approvals, Signature, StudentPortal suites; expect all PASS. Run the `lint` skill and `npm run build`.
- [ ] **Step 3: Write the click-test checklist to the user** (no click-test claims without running): start/exit employee, role preview, student view, banner at 390px, expiry, blocked action 403, an approval + PIN rehearsal showing "nothing saved", audit page shows "by <admin>", no email arrives.
- [ ] **Step 4: Commit** `docs(impersonation): help article and spec notes`. Stop: report to the user and wait for the word to merge/deploy.
