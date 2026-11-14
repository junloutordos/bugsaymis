# User Impersonation ("View as") — Design

Date: 2026-11-14 · Branch: devoct2026 · Status: AWAITING APPROVAL

## Why
The Administrator needs to reproduce errors and test role behaviour exactly as a real user sees it, without editing roles or creating test accounts.

## Decisions (from the user)
1. Writes allowed while impersonating (audited); sensitive actions blocked.
2. Employees AND students (student portal). Parents / AtlasGo mobile (Sanctum) out of scope.
3. A reason is required at start.
4. Only the Administrator role may impersonate.
5. Hard cap 60 minutes (config `impersonation.max_minutes`).

## Goals / non-goals / anti-goals
Goals: faithful view of the target's permissions/UI; every action attributable to "target, by admin"; impossible to forget you are impersonating.
Non-goals: impersonating Administrators; parents/mobile tokens; nested impersonation.
Anti-goals: signing/approving as someone else; emailing real people as a side-effect; audit rows that hide the admin.

## Employee flow (web guard)
- `POST impersonate.start` (`permission:impersonation.start`, rate-limited): body `{user_id, reason}` as JSON. Validates target: active, not Administrator, not self, not currently impersonated.
- Session keeps `impersonator_id`, `impersonation_started_at`, `impersonation_reason`; `Auth::login($target)`; session id regenerated.
- `POST impersonate.leave`: reachable without target permissions; restores admin; regenerates session. Also hit on expiry.
- Middleware `EnforceImpersonation` (web group, beside `EnsureActingAsWindowValid`): expires after the cap, restores the admin, and flashes a notice. It also blocks sensitive routes (below).
- Shared Inertia prop `impersonating` `{name, roles, started_at, expires_at}`; `ImpersonationBanner.vue` fixed on top of AdminLayout, plus a tab-title prefix and an Exit button.
- The existing `ActingAsService` substitution is cleared on start and not combined with impersonation.

## Student flow (portal session)
- The admin stays on the web guard. Start sets the four `student_*` portal session keys and `student_impersonated_by`, and redirects to the portal.
- `StudentPortalMiddleware` skips the Google-link recheck when `student_impersonated_by` is set. The Withdrawn check stays.
- Exit clears the student keys and returns to the admin page. The 60-minute cap applies.
- `StudentAuditLogger` actor resolution stamps `impersonator_id` in `new_values`/a new nullable column.

## Audit
- Migration (additive only, nullable): `audit_logs.impersonator_id`, `student_audit_logs.impersonator_id` (both `->after(...)`, `down()` drops).
- `AuditLogger::log` and `StudentAuditLogger::log` auto-fill it from the session.
- `impersonation.started` / `.ended` / `.expired` / `.blocked` entries with reason, IP and target. PHRASES entries so Audit Logs reads in plain language.

## Signing / PIN approvals while impersonating (revised 2026-11-14)
The admin never learns or bypasses a real PIN, and never creates a binding signature as someone else. Instead, signing runs in **Rehearsal**:
- On a signing/approving request the whole request runs inside a DB transaction that is **rolled back**; queued jobs, mail and notifications are faked/suppressed; S3 writes go to a throwaway `impersonation-sandbox/` prefix (or are skipped). The PIN comparison is replaced by a "rehearsal pass" so everything after it executes for real: permission checks, workflow preconditions, `canSign`, hashing, signature-image load, PDF stamping, state transitions.
- Result: the real success response or the real exception/ERR payload, plus a banner "Rehearsal only — nothing was saved or signed".
- Dev environment only: a "commit for real" option (the dev DB is a prod snapshot, so it is not binding), and the admin may reset the target's PIN on the dev copy to test PIN-specific faults (wrong PIN, lockout, no PIN set).
- PIN-specific faults (hash mismatch, lockout) are covered by Pest tests, not by impersonation in prod.
- Needs one choke point: all signing goes through `SigningGate` (wrapping `DigitalSignatureService::verifyPin/sign` and the `canSign/performSign` trait); ~10 controllers with inline `signature_pin` checks are routed through it. A test greps for stray `signature_pin` checks outside the gate.

## Blocked while impersonating (403 + clear message)
Password/email/role changes, signature PIN set/change, Google relink, account deletion, starting another impersonation. (Signing and approving are NOT blocked; see Rehearsal above.) Implemented as a route middleware alias (`not-impersonating`) applied to a reviewed list of routes, with a test that fails if a listed route name disappears.

## Outbound side-effects
- Mail and notifications addressed to the impersonated user are suppressed and logged (listener on `MessageSending` for mail, notification channel guard) — not a change to the 74 call sites.
- No presence/online or read-receipt broadcasts for the target while impersonating.

## UI
- Employees page: "View as" action (reason modal).
- Global quick switcher (search, recent). A "Preview role" picker chooses a sample active user holding the role.
- Students: "View as student" from the student profile page.
- The Help Center article names the feature; sidebar entry under Admin.

## Permissions
New `impersonation.start` permission, seeded and granted to Administrator only (via a seeder; no `$fillable` assumptions).

## Tests (Pest)
Blocked targets; non-admin 403; reason required; session swap and restore; expiry; sensitive-route blocks; audit stamping (both tables); student portal start/exit incl. missing Google link; mail suppression; no nesting.

## Rollout
One release. Inert until used. The migration is additive, so it is blue-green safe. Deployed only when the user says so.

## Builder's calls (mine, not the user's)
Rate limit 10/min on start; "recent" list is the last 5 targets kept in the admin's session; the cap is configurable via `config/impersonation.php`.

## Implementation notes (as built, 2026-11-14)
- Signing choke points are `DigitalSignatureService::verifyPin` + `::assertSigningPin` and the `DigitalSignature` `creating` event — not a refactor of ~10 controllers. A bypass only works inside the rollback scope opened by `EnforceImpersonation`; outside it signing **fails closed**. `SigningChokePointGuardTest` fails if a new path writes a signature or compares a signature PIN elsewhere.
- Mail is held back for **all** recipients while impersonating, including mail queued by such a session (the queue payload carries `impersonation_suppress`, so the worker holds it too). In-app notifications to other people are still created.
- Rehearsal swaps the `s3` disk for a decorator that writes under `impersonation-sandbox/` and reads through to the real bucket; if the sandbox cannot be built, the rehearsal stops (fail closed). Writes made before the first signing step in the same request reach the real bucket. Expiring `impersonation-sandbox/` after ~7 days is an AWS bucket lifecycle rule (not applied by this change).
- Dev only (`IMPERSONATION_ALLOW_REAL_COMMIT=true`): "Sign for real" toggle and "Set PIN" on the banner; the routes 404 when the flag is false (default).
- Known gaps (live under Option A, audited): signed-state writes that use neither the service nor `assertSigningPin` — `StudentClearanceService::updateItem`, legacy `IPCRWorkflowService::finalize`, `SnapshotService` signature copies.
- The reason prompt reuses `promptReason` (SweetAlert) instead of a new modal; the launcher flag is the top-level shared prop `canImpersonate`.
