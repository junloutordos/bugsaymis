# Signature Credential Security Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans (native, chosen by Junlou) — checkbox steps.

**Goal:** Protect changing the digital-signature PIN and image: proof of identity, current PIN, alerts, audit, lock ("wasn't me"), admin reset, safer image handling, and a premium Signature page.

**Architecture:** `SignatureCredentialService` owns proof (MFA step-up or emailed code), current-PIN checks, lock/unlock, admin reset, and recording (audit + mandatory-category notification + email). `UserSignatureController` calls it; `DigitalSignatureService` refuses to verify/sign while locked. Vue `Profile/Signature.vue` is restructured into a security-first page with a proof modal and recent-changes list; the existing `useStepUp` interceptor handles 428 for MFA users.

**Tech Stack:** Laravel 12, existing `RateLimiter`, `Cache`, `AuditLogger`, `NotificationService`, Mailable + `emails.layouts.base`, Vue 3 + Inertia + Tailwind (`AppCard`, `AppButton`, `AppInput`).

**Spec:** `docs/superpowers/specs/2026-11-19-signature-credential-security-design.md`

## Global Constraints
- Docker service `php`; tests: one phpunit at a time, private DB `bugsaymis_test_cc` (recipe in memory); Docker may need `open -a Docker`.
- Migration additive only (nullable columns + down()): `2026_11_19_090000_add_signature_security_to_users.php`.
- Never put PIN/code values in logs, audit rows or emails. Codes stored hashed (`Hash::make`) in Cache.
- Admin view-as Rehearsal rules unchanged: while `rehearsalApplies()`, credential endpoints return 403 (an admin viewing as someone must never change their credentials).
- Notification category `security` (mandatory, ignores toggles/DND): add request type `Signature Security` to `config/notification_categories.php` -> `security`.
- Audit phrases required in `AuditLogPresenter::PHRASES` for every new action code (`signature.pin_set`, `signature.pin_changed`, `signature.image_replaced`, `signature.image_removed`, `signature.locked`, `signature.unlocked`, `signature.admin_reset`, `signature.proof_email_sent`).
- JSON only (no multipart); Vue plain JS, en-PH, premium/consistent with `AppCard`/Tailwind tokens (indigo accents, status colors only for real status), verified at 390px.
- Stage files by path; commit trailers per session attribution; no push/deploy; work on `devoct2026`.

## Review Focus
- Session with no proof cannot set/change/remove (428 for MFA users, 409 `proof_required:email` otherwise); first-time setup also blocked.
- Wrong current PIN changes nothing and counts toward the shared lockout; 6th attempt locked.
- Emailed code: wrong code x5 invalidates it; resend throttled; expired code rejected; code is single-use.
- Locked user: `assertSigningPin` throws even when the user has no PIN, and `verifyPin` returns false; Character/SCM/release flows all refuse.
- "Wasn't me" link: signed, works while logged out, idempotent; unsigned/expired link rejected.
- Replace image keeps the old S3 object; upload of non-PNG / >500KB / undecodable is rejected.
- Admin reset requires Administrator + fresh MFA; non-admin 403; target cannot be self-service bypassed.
- Rehearsal (admin viewing as user): all credential endpoints 403.

## File Structure
- Create: migration; `app/Services/SignatureCredentialService.php`; `app/Mail/SignatureCredentialChangedMail.php` + `resources/views/emails/signature_credential_changed.blade.php`; `app/Mail/SignatureProofCodeMail.php` + view `signature_proof_code`.
- Modify: `app/Http/Controllers/UserSignatureController.php`, `routes/web.php`, `app/Services/DigitalSignatureService.php`, `app/Services/AuditLogPresenter.php`, `config/notification_categories.php`, `app/Models/User.php` (casts), `resources/js/Pages/Profile/Signature.vue`, `resources/js/ziggy.js`.
- Create (Vue): `resources/js/Pages/Profile/Partials/SignatureProofModal.vue`, `SignatureActivity.vue`.
- Tests: `tests/Feature/Signature/CredentialSecurityTest.php` (+ extend `DigitalSignatureServiceTest` if present).

## Tasks
### Task 1: Migration + service core (proof, current PIN, codes)
**Interfaces (produces):** columns `users.signature_locked_at`, `users.signature_credentials_changed_at` (timestamps, nullable, cast datetime). `SignatureCredentialService`: `proofKind(User): 'mfa'|'email'`; `hasFreshProof(User, Request): bool`; `sendEmailCode(User): void`; `verifyEmailCode(User, string, Request): bool`; `assertCurrentPin(User, ?string): void` (ValidationException key `current_pin` only when a PIN exists); `isLocked(User): bool`.
- [ ] Tests: proofKind per MFA enrollment; fresh-proof true only with fresh `mfa_fresh_at` (mfa) or `sigcred_proof_at` (email); code single-use, 5 wrong tries kill it, expiry 10 min, send throttle 1/min; wrong current PIN fails and shares the lockout counter.
- [ ] Implement; commit.

### Task 2: Protected controller endpoints
**Interfaces:** `POST profile/signature/pin` (`new pin`, confirmation, `current_pin` when set), `POST profile/signature` (image + `current_pin` when set), `DELETE profile/signature` (current_pin), `POST profile/signature/code` (send), `POST profile/signature/code/verify`, `POST profile/signature/unlock`. Proof missing -> 428 `{mfa_step_up:true}` (mfa) or 409 `{proof_required:'email'}`. Locked users may only unlock/send code. All throttled (`throttle:6,1`). Rehearsal -> 403. Image: PNG only, <=500KB, decodable, re-encoded; old S3 object kept (`DigitalSignatureService::saveSignatureImage` no longer deletes).
- [ ] Tests for every Review Focus bullet above that touches endpoints; implement; commit.

### Task 3: Lock enforcement, recording, emails, "wasn't me"
**Interfaces:** `SignatureCredentialService::{lock(User,string reason), unlock(User), recordChange(User,string action,array meta=[]), adminReset(User target, User admin)}`; `DigitalSignatureService::verifyPin` returns false and `assertSigningPin` throws `pin` ValidationException "Your signing is locked ..." when `isLocked`. Signed route `GET signature/lock/{user}` (`URL::temporarySignedRoute`, 7 days, no auth) -> locks, flashes, redirects to login/profile signature. Admin reset: `POST admin/users/{user}/signature/reset` Administrator + `mfa.fresh`.
- [ ] Tests: locked user refused by CharacterSheetSigningService/ReleaseSigningService/assertSigningPin (even with no PIN); signed link valid/expired/tampered; every change writes audit + bell + mail (Mail::fake) and mail never contains a PIN; admin reset rules; audit phrases present; commit.

### Task 4: Vue — premium Signature page (mockup gate first)
- [ ] STOP: show a static mockup (desktop + 390px) of the new page: security status header (PIN set/image saved/last changed/lock state), "Change PIN" card (current PIN + new + confirm), "Replace signature" card (draw/upload) with current-PIN field, proof modal (authenticator code or emailed code), "Recent changes" list, locked banner, admin reset confirm. Wait for reaction.
- [ ] Implement `Signature.vue` restructure + `SignatureProofModal.vue` + `SignatureActivity.vue`; axios JSON for all calls (no Inertia form), handle 428 via existing interceptor and 409 by opening the email-code step; vite build; 390px screenshots with a throwaway `_preview/sg-*` harness (delete after).
- [ ] Commit.

### Task 5: Full verification
- [ ] Run the new tests plus `tests/Feature/TeacherEvaluation`, ClassRecord signing, Scm signing suites once; `php -l`; vite build; report. Do not merge/push.
