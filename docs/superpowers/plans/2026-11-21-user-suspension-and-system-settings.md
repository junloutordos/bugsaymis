# User Suspension + System Settings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let Administrators suspend users (full lockout) and manage System Settings (Maintenance mode, Announcement banner, Security, Notifications) from the UI.

**Architecture:** Suspension = additive nullable columns on `users` plus an `EnsureNotSuspended` middleware and checks at each login path. Settings = a `system_settings` key/value table behind a cached `SystemSettings` service driven by `config/system-settings.php`; maintenance is an app-level `EnforceMaintenance` middleware. Two deploys: Phase 1 (Tasks 1-4) suspension, Phase 2 (Tasks 5-10) settings.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 (plain JS), Tailwind 3, Sanctum, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-21-user-suspension-and-system-settings-design.md`

## Global Constraints

- Migrations additive only (nullable columns / new tables), with `down()`; never re-add `migrate --force` to the entrypoint.
- Do NOT reuse `status = 'inactive'` for suspension; `status` stays `active`.
- Administrator only (`role:Administrator`); mutating routes also `mfa.fresh`.
- Controllers return `Inertia::render`; heavy logic in `app/Services/`; mutations `back()->with('success', ...)`.
- Plain-JS Vue, Tailwind conventions from CLAUDE.md, en-PH dates, UI verified at 390px.
- Maintenance must always exempt: Administrators, bypass list, `/iclock/*` (ADMS), `/health`, auth routes needed for Administrators to sign in, and the admin settings routes.
- New audit action codes need `PHRASES` entries in `app/Services/AuditLogPresenter.php`.
- Tests: one phpunit run at a time, private test DB, `Queue::fake()`/`Mail::fake()` where relevant (see memory test_run_recipe). Stage files by path; no commits to main; deploy only when told.

## Review Focus

- Suspended user with an already-open session on another device is kicked on next request, not just at next login.
- `suspended_until` in the past: user can log in again with no manual action; `isSuspended()` false.
- Suspending the last active Administrator, or self, is refused with a clear error.
- Maintenance enabled while an Administrator is mid-session: keeps working, can switch it off.
- Maintenance on: `/health` stays 200 and `/iclock/cdata` is not 503 (otherwise ECS kills tasks / punches are lost).
- Mobile/API request during maintenance gets JSON 503 with `Retry-After`, not an HTML page.
- Cache or table empty (fresh DB, cache flushed): settings fall back to config defaults, never throw.
- Mail kill-switch on: no mail sent, and no exception thrown into the request that triggered it.

---

## File Structure

- `app/Models/User.php` (modify): `isSuspended()`, casts, fillable-safe helpers.
- `app/Services/UserSuspensionService.php` (create): suspend/unsuspend logic.
- `app/Http/Middleware/EnsureNotSuspended.php` (create).
- `app/Http/Controllers/Admin/UserSuspensionController.php` (create).
- `resources/js/Components/Access/UsersTab.vue` (modify), `resources/js/Components/Access/SuspendModal.vue` (create), `resources/js/Pages/Auth/Suspended.vue` (create).
- `app/Models/SystemSetting.php`, `app/Services/SystemSettings.php`, `config/system-settings.php` (create).
- `app/Http/Middleware/EnforceMaintenance.php` (create), `resources/js/Pages/Errors/Maintenance.vue` (create).
- `app/Http/Controllers/Admin/SystemSettingsController.php` (create), `resources/js/Pages/Admin/Settings/Index.vue` + `resources/js/Components/Settings/*Group.vue` (create).
- `app/Listeners/BlockMailWhenDisabled.php` (create).
- Tests under `tests/Feature/Suspension/` and `tests/Feature/SystemSettings/`.

---

## PHASE 1 — Suspension

### Task 1: Schema + model

**Files:**
- Create: `database/migrations/2026_11_21_100000_add_suspension_columns_to_users_table.php`
- Modify: `app/Models/User.php`
- Test: `tests/Feature/Suspension/UserSuspendedStateTest.php`

**Interfaces:**
- Produces: `users.suspended_at` (timestamp null), `suspended_until` (timestamp null), `suspended_by` (FK users, nullOnDelete, null), `suspension_reason` (text null), all `->after('status')`; `User::isSuspended(): bool`; `User::suspendedBy(): BelongsTo`.

- [ ] **Step 1: Write failing tests** `test_not_suspended_by_default`, `test_suspended_with_null_until_is_suspended`, `test_suspended_until_future_is_suspended`, `test_suspended_until_past_is_not_suspended`. Assert `isSuspended()` true/true/false respectively.
- [ ] **Step 2:** Run `php artisan test --filter=UserSuspendedStateTest` (via the Docker artisan recipe). Expected: FAIL (column/method missing).
- [ ] **Step 3:** Write migration (additive, `down()` drops FK then columns). Add `isSuspended()` = `suspended_at !== null && (suspended_until === null || suspended_until->isFuture())`; add datetime casts.
- [ ] **Step 4:** Run migration in dev and the test. Expected: PASS.
- [ ] **Step 5:** Commit (`feat(access): suspension columns + User::isSuspended`).

### Task 2: UserSuspensionService + controller + routes

**Files:**
- Create: `app/Services/UserSuspensionService.php`, `app/Http/Controllers/Admin/UserSuspensionController.php`, `app/Mail/AccountSuspendedMail.php` + blade `resources/views/emails/account-suspended.blade.php` (match existing email blade conventions), `AccountUnsuspendedMail` likewise.
- Modify: `routes/web.php` (admin group near line 1655), `app/Services/AuditLogPresenter.php` (PHRASES `user.suspended`, `user.unsuspended`).
- Test: `tests/Feature/Suspension/SuspendUserTest.php`

**Interfaces:**
- Consumes: `User::isSuspended()`.
- Produces: `UserSuspensionService::suspend(User $target, User $actor, string $reason, ?Carbon $until): void`, `::unsuspend(User $target, User $actor): void`; throws `ValidationException` for self / last active Administrator. Routes `admin.users.suspend` (`POST /admin/users/{user}/suspend`), `admin.users.unsuspend`; middleware `role:Administrator`, `mfa.fresh`.

- [ ] **Step 1: Write failing tests:** `test_admin_can_suspend_with_reason`, `test_reason_required`, `test_until_must_be_future`, `test_cannot_suspend_self`, `test_cannot_suspend_last_active_admin`, `test_non_admin_forbidden`, `test_suspend_deletes_target_sessions_and_tokens` (insert a `sessions` row + Sanctum token for the target, assert both gone, other users' rows untouched), `test_suspend_writes_audit_and_queues_mail` (`Mail::fake()`; assert `AuditLog` action `user.suspended` with reason in `new_values`), `test_unsuspend_clears_columns_and_audits`.
- [ ] **Step 2:** Run `--filter=SuspendUserTest`; expect FAIL.
- [ ] **Step 3:** Implement service in a DB transaction: set columns, delete `sessions` where `user_id`, `$target->tokens()->delete()`, `AuditLogger::log(['action'=>'user.suspended','auditable_type'=>User::class,'auditable_id'=>$target->id,'new_values'=>[...]])`, send mail. Controller thin: validate `reason` required|string|max:1000, `until` nullable|date|after:now; `back()->with('success', ...)`.
- [ ] **Step 4:** Run tests; expect PASS.
- [ ] **Step 5:** Commit.

### Task 3: Enforcement at every entry point

**Files:**
- Create: `app/Http/Middleware/EnsureNotSuspended.php`, `resources/js/Pages/Auth/Suspended.vue`
- Modify: `bootstrap/app.php` (append to web stack **before** `EnsureMfa`; alias `not.suspended`), `routes/api.php` + any Sanctum route groups (apply alias), `GoogleAuthController.php` (~line 80), `MfaChallengeController.php` (~line 80), `PasskeyController.php` login path, `StudentAttendance/Api/AuthController.php`, `StudentAttendance/Api/GoogleAuthController.php`, `Api/DynaAuthController.php`, `Api/AtlasSentinelController.php` token issuance.
- Test: `tests/Feature/Suspension/SuspensionEnforcementTest.php`

**Interfaces:**
- Consumes: `User::isSuspended()`.
- Produces: `EnsureNotSuspended::handle(Request, Closure): Response` — for an authenticated suspended user: logs out, invalidates session; JSON requests get 403 `{message, reason, until}`; web gets Inertia `Auth/Suspended` with `reason` and `until`. Shared helper `User::suspensionMessage(): string` for login rejections.

- [ ] **Step 1: Write failing tests:** `test_suspended_user_with_open_session_is_logged_out_on_next_request`, `test_suspended_user_rejected_at_google_callback`, `test_suspended_user_rejected_at_mfa_challenge`, `test_suspended_user_cannot_use_sanctum_token` (JSON 403), `test_suspension_past_until_allows_access`, `test_suspended_page_shows_reason`. Add one test per token-issuing/login endpoint found above.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement middleware and add the check beside each existing `inactive` check (same log style via `securityLog`). `Suspended.vue` follows `Auth/Login.vue` layout, shows reason + end date (en-PH) + MIS contact; no AI-template styling.
- [ ] **Step 4:** Run enforcement tests plus existing `tests/Feature/Auth` suite; expect PASS, no regressions.
- [ ] **Step 5:** Commit.

### Task 4: Access Control UI

**Files:**
- Modify: `app/Http/Controllers/Admin/AccessControlController.php` / the users-list data source used by `UsersTab.vue` (add `suspended_at`, `suspended_until`, `suspension_reason`, `is_suspended`), `resources/js/Components/Access/UsersTab.vue`
- Create: `resources/js/Components/Access/SuspendModal.vue`
- Test: `tests/Feature/Suspension/UsersTabPayloadTest.php`

**Interfaces:**
- Consumes: routes `admin.users.suspend` / `admin.users.unsuspend`.
- Produces: users payload includes `is_suspended: bool`, `suspended_until: ?string`, `suspension_reason: ?string`.

- [ ] **Step 1: Test** payload includes the three fields and `is_suspended` is false for an expired suspension.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Add fields; in `UsersTab.vue` add a "Suspended" badge (status colour amber, with until date), "Suspended" filter, and a row action opening `SuspendModal` (reason textarea required, optional date input, confirm). Use `axios`/`router.post` consistent with the tab's existing calls; handle `mfa.fresh` the same way the matrix save does.
- [ ] **Step 4:** Run test; `npm run build` via the `build` skill; manual check at desktop and 390px in dev preview (reference_ui_preview_without_login).
- [ ] **Step 5:** Commit. **Stop: Phase 1 complete — wait for the user's instruction before any deploy.**

---

## PHASE 2 — System Settings

### Task 5: Settings store

**Files:**
- Create: `database/migrations/2026_11_21_110000_create_system_settings_table.php`, `app/Models/SystemSetting.php`, `config/system-settings.php`, `app/Services/SystemSettings.php`
- Test: `tests/Feature/SystemSettings/SystemSettingsServiceTest.php`

**Interfaces:**
- Produces: table `system_settings` (`key` string PK, `value` json null, `group` string, `updated_by` FK nullable, timestamps). Config keys (default): `maintenance.enabled` false, `maintenance.message` string, `maintenance.ends_at` null, `maintenance.starts_at` null, `maintenance.bypass_user_ids` [], `maintenance.bypass_ips` [], `banner.text` null, `banner.level` `info`, `banner.expires_at` null, `security.session_lifetime_minutes` 120 (use current `config('session.lifetime')` as default), `security.idle_timeout_minutes` null, `notifications.email_enabled` true. Service: `get(string $key): mixed` (cached, falls back to config default, never throws), `set(string $key, mixed $value, User $by): void` (validates by config rule, busts cache, audits old→new as `system_setting.updated`), `group(string $group): array`, `all(): array`, `maintenanceActive(): bool` (enabled, or now within starts_at..ends_at).

- [ ] **Step 1: Write failing tests:** `test_get_returns_default_when_row_missing`, `test_set_persists_and_busts_cache`, `test_set_rejects_invalid_value` (e.g. banner.level `bogus`), `test_set_writes_audit_with_old_and_new`, `test_get_survives_cache_failure`, `test_maintenance_active_by_schedule_window`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement; cache key per setting group with 60s TTL, wrapped so cache exceptions fall back to DB then config. Add PHRASES entry.
- [ ] **Step 4:** Run; expect PASS.
- [ ] **Step 5:** Commit.

### Task 6: EnforceMaintenance middleware

**Files:**
- Create: `app/Http/Middleware/EnforceMaintenance.php`, `resources/js/Pages/Errors/Maintenance.vue`
- Modify: `bootstrap/app.php` (prepend to web and api groups, alias `maintenance`)
- Test: `tests/Feature/SystemSettings/MaintenanceModeTest.php`

**Interfaces:**
- Consumes: `SystemSettings::maintenanceActive()`, `get('maintenance.*')`.
- Produces: `EnforceMaintenance::handle(Request, Closure): Response` — pass-through when inactive or exempt; otherwise web → Inertia `Errors/Maintenance` with `message`, `ends_at`, status 503 + `Retry-After`; JSON → `{message, ends_at}` 503 + `Retry-After`.

- [ ] **Step 1: Write failing tests:** `test_inactive_passes_through`, `test_active_blocks_regular_user_web_503`, `test_active_blocks_api_with_json_503_and_retry_after`, `test_active_allows_administrator`, `test_active_allows_bypass_user_and_ip`, `test_health_and_iclock_exempt`, `test_admin_settings_routes_and_login_reachable_during_maintenance`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement exemptions by route path/name (`health`, `iclock/*`, `admin/settings*`, `login`, `auth/*`, mfa routes) and by user (`isSuperAdmin()`, `bypass_user_ids`) or IP (exact match or CIDR). Maintenance page shows message and live countdown to `ends_at`; no layout requiring auth.
- [ ] **Step 4:** Run; expect PASS.
- [ ] **Step 5:** Commit.

### Task 7: Settings controller + routes + page shell

**Files:**
- Create: `app/Http/Controllers/Admin/SystemSettingsController.php`, `resources/js/Pages/Admin/Settings/Index.vue`
- Modify: `routes/web.php` (admin group: `GET /admin/settings` name `admin.settings`, `PUT /admin/settings/{group}` name `admin.settings.update`, both `role:Administrator`; PUT adds `mfa.fresh`; change stub at line 1419 to redirect to `admin.settings`), `resources/js/Layouts/navigation.js` (add entry for Administrator only)
- Test: `tests/Feature/SystemSettings/SystemSettingsControllerTest.php`

**Interfaces:**
- Consumes: `SystemSettings::group()`, `::set()`.
- Produces: `index()` renders `Admin/Settings/Index` with `groups` (definitions + current values); `update(Request, string $group)` validates against the config rules for that group only and saves all keys atomically.

- [ ] **Step 1: Write failing tests:** `test_admin_sees_settings_page`, `test_non_admin_forbidden`, `test_update_maintenance_group_saves_and_audits`, `test_unknown_group_404`, `test_invalid_payload_422_and_nothing_saved`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement controller (DB transaction across keys) and a tabbed page shell with the four group tabs (components arrive in Tasks 8-10).
- [ ] **Step 4:** Run; expect PASS.
- [ ] **Step 5:** Commit.

### Task 8: Maintenance + Banner UI and banner sharing

**Files:**
- Create: `resources/js/Components/Settings/MaintenanceGroup.vue`, `BannerGroup.vue`
- Modify: `app/Http/Middleware/HandleInertiaRequests.php` (share `systemBanner` = text/level when set and unexpired, else null), main layout component rendering the banner (find via `AdminLayout.vue`)
- Test: `tests/Feature/SystemSettings/BannerSharingTest.php`

**Interfaces:**
- Consumes: `PUT admin.settings.update` with group `maintenance` / `banner`.
- Produces: shared prop `systemBanner: {text, level}|null`.

- [ ] **Step 1: Failing tests:** `test_banner_shared_when_active`, `test_banner_hidden_when_expired`, `test_banner_hidden_when_empty`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement share + layout banner (level colours: info/warning/critical status colours only). `MaintenanceGroup.vue`: enable toggle with confirm dialog ("Non-admin users will be locked out"), message, start/end datetime, bypass user picker (reuse `PersonPicker.vue`), bypass IP list; a visible "Maintenance is ON" state.
- [ ] **Step 4:** Run tests; build; check at 390px.
- [ ] **Step 5:** Commit.

### Task 9: Security group (session lifetime / idle timeout)

**Files:**
- Create: `resources/js/Components/Settings/SecurityGroup.vue`, `app/Http/Middleware/ApplySecuritySettings.php`
- Modify: `bootstrap/app.php` (web stack, before session start where possible), `MfaGroup` link to existing `Admin/MfaPolicy` route
- Test: `tests/Feature/SystemSettings/SecuritySettingsTest.php`

**Interfaces:**
- Consumes: `SystemSettings::get('security.*')`.
- Produces: runtime `config(['session.lifetime' => ...])` override; idle timeout logs out an authenticated user whose last activity exceeds the limit (null = disabled).

- [ ] **Step 1: Failing tests:** `test_session_lifetime_override_applied`, `test_idle_timeout_logs_out_after_limit`, `test_idle_timeout_null_never_logs_out`, `test_mfa_fresh_window_unchanged` (existing MFA fresh logic still passes).
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement middleware (bounds: lifetime 15-1440, idle 5-480); store last-activity timestamp in session. Settings never apply to Sanctum tokens.
- [ ] **Step 4:** Run these plus existing MFA tests; expect PASS.
- [ ] **Step 5:** Commit.

### Task 10: Notifications kill-switch

**Files:**
- Create: `app/Listeners/BlockMailWhenDisabled.php`, `resources/js/Components/Settings/NotificationsGroup.vue`
- Modify: `app/Providers/AppServiceProvider.php` (register listener on `Illuminate\Mail\Events\MessageSending`)
- Test: `tests/Feature/SystemSettings/MailKillSwitchTest.php`

**Interfaces:**
- Consumes: `SystemSettings::get('notifications.email_enabled')`.
- Produces: listener returns `false` from `handle(MessageSending $event): ?bool` when disabled, which cancels sending; logs one warning line per blocked message (no recipient PII beyond count).

- [ ] **Step 1: Failing tests:** `test_mail_sent_when_enabled`, `test_mail_cancelled_when_disabled_without_exception`, `test_security_mail_not_exempt` (suspension mail also blocked; document this in the UI helper text).
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement; UI toggle with warning text that all outbound email stops.
- [ ] **Step 4:** Run; expect PASS. Run the full suite once (one phpunit at a time).
- [ ] **Step 5:** Commit. **Stop: Phase 2 complete — report results; deploy only when the user says so. Click-tests owed (suspend a test account; toggle maintenance as non-admin) — list them in the hand-off.**

---

## Self-Review

- Spec coverage: suspension columns/rule (T1), actions, guardrails, session/token kill, audit, email (T2), enforcement paths (T3), UI badge/modal (T4), storage (T5), maintenance incl. exemptions/JSON 503 (T6), page + MFA + audit (T7), banner (T8), security (T9), notifications (T10). Rollout in two phases noted. Gap checked: "scheduled start/end" is covered by `maintenanceActive()` in T5/T6.
- Type consistency: `isSuspended()`, `suspend()/unsuspend()`, `SystemSettings::get/set/group/maintenanceActive`, route names `admin.users.suspend`, `admin.settings`, `admin.settings.update` are used identically across tasks.
- Open for the builder: exact filename of the users-list data source in T4 and the Sanctum route groups in T3 (grep for `auth:sanctum`).
