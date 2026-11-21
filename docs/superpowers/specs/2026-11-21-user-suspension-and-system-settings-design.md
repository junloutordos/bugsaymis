# User Suspension + System Settings (Maintenance Mode) — Design

Date: 2026-11-21 · Status: DRAFT, awaiting approval

## Intent
Administrators need (1) to suspend a user account temporarily or indefinitely without deleting it, and (2) a real System Settings page, starting with an in-app Maintenance Mode, so they can take the system down for planned work without a shell on ECS or a redeploy.

## Goals
- Suspend / unsuspend from Access Control → Users, Administrator only, with reason and optional end date.
- Suspended user is fully locked out (decided): no web, API, mobile or token access; live sessions killed immediately.
- `/admin/settings` replaces the empty placeholder: Maintenance, Announcement banner, Security, Notifications groups (decided).
- Everything audited; every change takes effect without a deploy.

## Non-goals
- No per-feature module toggles (deferred).
- No read-only suspended mode (rejected by user).
- No `users.suspend` permission for HR (Administrator only, decided).
- No Cloudflare/ALB-level maintenance page (possible later complement).

## Anti-goals
- Suspension must not reuse `status = inactive` (it strips self-service permissions and means soft-delete).
- Maintenance must never lock out Administrators, ADMS devices (biometric punches) or the ALB health check.
- No destructive migration; all changes additive (blue-green safe).

## Approaches considered
- **A. Table-backed settings + app-level middleware (chosen, my recommendation).** UI-controlled, instant, flexible bypass, scheduling. Depends on DB/cache being up; `artisan down` remains the emergency fallback.
- B. Wrap `artisan down`. File driver is per-container on Fargate; no scheduling or custom bypass. Rejected.
- C. Cloudflare/ALB page. Survives total outage but needs external credentials and sits outside the app. Deferred.

## Part 1 — Suspension
**Schema (additive, nullable, `->after('status')`):** `suspended_at`, `suspended_until`, `suspended_by` (FK users, nullOnDelete), `suspension_reason`. `status` stays `active`.

**Rule:** `User::isSuspended()` = `suspended_at` set AND (`suspended_until` null OR in the future). Expiry is automatic by comparison; no cron.

**Actions** (`AccessControlController` or a small `UserSuspensionController` + `UserSuspensionService`): `POST /admin/users/{user}/suspend`, `POST /admin/users/{user}/unsuspend`. Middleware `role:Administrator` + `mfa.fresh`. Suspend validates reason (required), `until` (optional, future date).
- Guardrails: cannot suspend self; cannot suspend the last active Administrator.
- On suspend: delete rows in `sessions` for the user, revoke Sanctum tokens, write audit log entry, email the user (reason + end date), flush any cached auth state.
- On unsuspend: clear columns, audit, email.

**Enforcement:** `EnsureNotSuspended` appended to the web stack and applied to the Sanctum/API group: logs out and renders `Auth/Suspended` (reason, end date, contact). Also reject at Google login, passkey login, MFA challenge and token issuance (same places that reject `inactive` today). Student/Parent mobile accounts covered by the same User model check.

**UI:** Users tab: "Suspended" badge (with until date), Suspend/Unsuspend action with modal (reason, optional end date), filter for suspended. Mobile-checked at 390px.

## Part 2 — System Settings
**Storage:** `system_settings` (`key` PK, `value` JSON, `group`, `updated_by`, timestamps). `SystemSettings` service with cached reads (cache store is database; short TTL + bust on write) and typed definitions in `config/system-settings.php` (type, default, validation, group, label) so the UI and validation are driven from one place.

**Page:** `GET /admin/settings`, Administrator only; saves take `mfa.fresh`; each change audited with old→new.

**Groups (first release):**
1. **Maintenance** — enabled, message, expected end time (countdown shown), bypass list (Administrators always; extra users; IPs), optional scheduled start/end. `EnforceMaintenance` middleware (web + API): web → 503 Inertia page; API/mobile → JSON 503 with `Retry-After`. Always exempt: Administrators, bypass list, ADMS device routes, ALB health check, login for Administrators, and the settings routes so it can be switched off.
2. **Announcement banner** — text, level (info/warning/critical), expiry; shared via `HandleInertiaRequests`.
3. **Security** — session lifetime and idle timeout (applied at runtime via config override), link to existing MFA policy page.
4. **Notifications** — global outbound-email kill switch (honoured by the mail sending path; dev `.env` sends real mail so this doubles as a safety).

## Constraints / conventions
- Inertia pages, plain-JS Vue, Tailwind per CLAUDE.md; Heroicons; en-PH dates.
- Migrations additive with `down()`; no `migrate --force` changes.
- New audit action codes need `PHRASES` entries (audit log readable).
- Respect existing routes: `/admin/settings` currently renders a stub `Settings/Index`.

## Rollout
Two deploys: (1) Suspension, (2) System Settings with Maintenance first. Deploy only when told. Click-tests owed after each (suspend a test account and confirm session death + login block; toggle maintenance as non-admin).

## Left to the builder
Exact cache TTL; naming of columns/routes beyond above; IP-bypass matching format; the suspended-page and maintenance-page visual design (follow existing auth pages, no AI-slop styling).

## Risks
- Maintenance depends on DB/cache; if both are down, use `artisan down`.
- Session-lifetime override must not break existing MFA fresh-window logic — verify in tests.
- Missing an enforcement point (a login path) leaves a suspended user able in; plan includes a test per path.
