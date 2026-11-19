# Signature PIN / Image — Credential Security — Design (APPROVED by Junlou 2026-11-18 22:15 with recommended defaults)

## Problem
`UserSignatureController::setPin` / `saveSignature` let anyone in a logged-in session set or replace the signature PIN and image with no proof, no alert, no audit, no rate limit, and `saveSignatureImage` deletes the old image. A stolen/unlocked session can set a new PIN and sign as the CID Chief.

## Decisions (approved defaults)
1. Proof for any credential change (set, change, replace image, remove, forgot, unlock): MFA-enrolled users -> fresh step-up (`mfa.fresh` semantics, session `mfa_fresh_at` within `mfa.step_up_minutes`); everyone else -> 6-digit emailed code (10 min, 5 tries, 1 send/min) which sets session proof for 10 min. First-time setup also needs proof.
2. Changing/removing when a PIN already exists also needs the CURRENT PIN (shares the 5/15-min lockout). Forgot-PIN = proof only, then set a new PIN.
3. Every change: audit row (ip/user agent via AuditLogger), mandatory-category bell + email with a signed "This wasn't me" link that locks signing (`users.signature_locked_at`). Locked users cannot sign anywhere (`DigitalSignatureService::verifyPin` / `assertSigningPin`). Self-unlock needs fresh proof.
4. Admin reset: Administrator only, with fresh MFA, clears PIN + image + lock, audited, user notified, user re-sets up with proof. Nobody can set another person's PIN.
5. Old signature images are kept (never deleted on replace); uploads are validated (PNG, <=500KB, decodable) and re-encoded; all credential endpoints throttled.
6. No 24h cooling-off hold.

## Non-goals (phase 2)
Freezing the image at signing for all modules (only teacher-eval release does it today); requiring MFA step-up at release signing.
