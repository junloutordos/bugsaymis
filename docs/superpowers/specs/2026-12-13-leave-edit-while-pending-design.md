# Edit a pending leave application — design

Approved 2026-12-13.

## Intent
An employee can correct their own leave application while HR has not certified it, without cancelling and refiling.

## Goals
- Owner edits leave type, dates, details, reason, emergency tick and supporting document (keep, replace, remove).
- Allowed only while `status = pending` and no cancellation request is pending.
- Control number and `filed_at` never change.
- No approver can sign a version they did not see.

## Non-goals
- HR or anyone else editing another person's leave.
- Editing after HR certification (the existing cancellation flow covers that).
- A version history screen (model updates are already in the audit log).
- New emails or notifications.

## Approaches
- **A. Edit in place (picked):** same record, re-signed.
- B. Withdraw and refile, prefilled: simpler, but leaves a cancelled record and a new control number per correction.

## Rules
- Days are recounted and the balance warnings shown again. No credits move (none are deducted before final approval).
- Type or dates changed: filing rules are evaluated as of today, and the flag and emergency tick are replaced.
- Type and dates unchanged: `filing_flag` and `emergency_declared` are kept and no rule can block the save.
- PIN or passkey is required. A new `submission` signature is added; the earlier one stays.

## Concurrency
- New columns on `leave_applications`: `revision` (unsigned int, default 0) and `edited_at` (nullable). Additive only.
- Edit bumps `revision`. Edit and stage processing both lock the row and re-check status.
- The application page and Approvals Inbox (single, drawer, bulk) send `seen_revision`. If `revision > 0` and it does not match, the action is refused: "This application was edited, please review it again." A missing value counts as 0, so never-edited leave works from already-open pages.

## Screens
- Edit button on the application page (owner, editable only).
- The filing form reused and prefilled.
- "Edited on <date>" on the application page and in the inbox item.

## Also fixed
`canOpenDocument()` reads `academic_unit_head_id`; the column is `auh_id`.

## Left to the builder
Method and component structure, label placement.
