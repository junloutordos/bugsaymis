# PRAISE Rewards & Recognition — Phase 4: System-Level Tier, Appeals, and Annual Reporting

**Status:** Draft for review
**Author:** Claude (session continuing from Phases 1-3), with Junlou Tordos
**Date:** 2026-09-27
**Source documents:**
- `docs/superpowers/specs/2026-09-22-praise-phase1-foundation-design.md` (Phase 1, shipped — established the `level` (`campus`/`system`) distinction on award types, nominations, and committee members, never exercised as an actual workflow until this phase)
- `docs/superpowers/specs/2026-09-23-praise-phase2-specialized-awards-design.md`, `docs/superpowers/specs/2026-09-27-praise-phase3-survey-collection-design.md` (Phases 2-3, shipped)

## 1. Context

Phases 1-3 built the full campus-level PRAISE lifecycle: nomination, screening, evaluation (committee, specialist, and survey-collected), and approval. This phase adds the three capabilities the original 4-phase breakdown reserved for last: a real System-level committee tier (the schema has supported this since Phase 1, but nothing has ever used it), a formal appeals process for rejected nominations, and a physical annual report document for the Executive Director.

One design decision shapes this phase throughout: **the System-level tier is a forwarding/second-review layer on top of a campus decision, not a parallel re-scoring pipeline.** A campus-approved nomination can be forwarded for a System-level chair's up/down decision; the System-level committee never re-runs the criteria/rubric engine Phases 1-3 built. This keeps the phase additive — nothing in `PraiseScoringService` or the existing evaluation workflow changes.

## 2. Goals

- Let an authorized campus user (chair or HR/secretariat) forward a campus-`APPROVED` nomination to the System-level PRAISE Committee for its own approve/reject/defer decision, using the System-level committee-chair seat Phase 1 already modeled.
- Let a nominator/nominee appeal a campus `screened_fail`/`rejected` decision, or a System-level rejection, within a 5-day filing window, decided by the relevant chair — granting an appeal returns the nomination to the exact workflow step it was at before the disputed decision, reusing Phase 1-3's existing transitions rather than inventing new ones.
- Let HR generate a formal annual PDF report (nominations, awards, incentives, system-forward outcomes, appeal outcomes) for a chosen year, with signature blocks for the Committee Chairperson and the Executive Director.

## 3. Non-goals (deferred)

- No cross-campus/multi-tenant data model. "System-level" means PSHS-CRC's own System-level PRAISE Committee tier (per Phase 1's `level` design), not a multi-campus architecture — this installation serves one campus.
- No automated notifications (email/SMS) for forwards, appeals, or decisions — actors check the relevant page, consistent with Phase 3's same deferral for pending surveys.
- No re-scoring engine at the System level (§1).
- No appeal of a scored evaluation itself or of an `approved`/`awarded` decision — only rejections (campus `screened_fail`/`rejected`, or a System-level rejection) are appealable.
- No automated annual-report scheduling — HR triggers it manually per year.

## 4. Data model

### 4.1 New table: `praise_system_forwards`

One row per forwarded nomination — a nomination can be forwarded at most once.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `nomination_id` | FK → praise_nominations, cascade, **unique** | |
| `forwarded_by` | FK → users, cascade | The campus chair/HR who forwarded it. |
| `forwarded_at` | timestamp | |
| `status` | enum('submitted', 'approved', 'rejected', 'deferred') default 'submitted' | |
| `decided_by` | FK → users, nullable, nullOnDelete | The **System-level** chair. |
| `decided_at` | timestamp, nullable | |
| `remarks` | text, nullable | |
| timestamps | | |

### 4.2 New table: `praise_appeals`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `nomination_id` | FK → praise_nominations, cascade | |
| `scope` | enum('campus', 'system') | Which decision is being appealed — a campus screening/approval decision, or a System-level forward's rejection. |
| `filed_by` | FK → users, cascade | Nominator or nominee. |
| `filed_at` | timestamp | |
| `reason` | text | The appellant's stated grounds. |
| `status` | enum('pending', 'denied', 'granted') default 'pending' | |
| `decided_by` | FK → users, nullable, nullOnDelete | Campus chair (`scope='campus'`) or System chair (`scope='system'`). |
| `decided_at` | timestamp, nullable | |
| `decision_remarks` | text, nullable | |
| timestamps | | |

**Eligibility for filing** (enforced in the service layer, not a DB constraint): `scope='campus'` requires the nomination's current status to be `screened_fail` or `rejected`; `scope='system'` requires the nomination to have a `praise_system_forwards` row with `status='rejected'`. Filing window: within 5 calendar days of the decision being appealed (`praise_nominations.updated_at` for a campus decision, `praise_system_forwards.decided_at` for a system one) — a stated assumption, since the source manual doesn't specify a window; adjustable later without a schema change. A nomination+scope pair may not have more than one `pending` appeal at a time — filing is rejected while an earlier appeal on the same decision is still undecided, matching the existing "cannot screen a nomination twice" style of guard already used throughout `PraiseWorkflowService`.

## 5. Workflow

### 5.1 Forwarding to the System level

New method on `PraiseWorkflowService`: `forwardToSystem(PraiseNomination $nomination, User $forwarder): PraiseSystemForward`. Preconditions: `$nomination->level === 'campus'`, `$nomination->status === PraiseNomination::STATUS_APPROVED`, and no existing `PraiseSystemForward` row for this nomination (the unique constraint backs this up at the DB level too). Authorization matches §2's "chair or HR/secretariat" framing precisely rather than any general committee member (forwarding commits the campus's official submission upward, a more deliberate act than ordinary scoring): `$forwarder` must be `isPraiseCommitteeChair('campus')` **or** hold an active campus committee seat with `is_secretariat = true` — reusing the `is_secretariat` flag Phase 1 already put on `PraiseCommitteeMember` for exactly this "named administrative role" distinction, no new column needed. New `User` helper: `isPraiseCommitteeSecretariat(string $level = 'campus'): bool`, mirroring the existing `isPraiseCommitteeChair()`. Creates the `praise_system_forwards` row with `status='submitted'`; does not touch `praise_nominations.status`.

New method: `decideSystemForward(PraiseSystemForward $forward, string $decision, ?string $remarks, User $chair): PraiseSystemForward`. Precondition: `$chair->isPraiseCommitteeChair('system')`. Sets `status` to `approved`/`rejected`/`deferred`, `decided_by`, `decided_at`, `remarks`. A `deferred` forward can be decided again later; `approved`/`rejected` are terminal *unless* reopened by a granted appeal (§5.2), which resets this same row's `status` back to `submitted` rather than creating a second forward record — the unique constraint on `nomination_id` means there is only ever one `praise_system_forwards` row per nomination, reused across a full reopen-and-redecide cycle.

### 5.2 Appeals

New method: `fileAppeal(PraiseNomination $nomination, string $scope, string $reason, User $filedBy): PraiseAppeal`. Validates the eligibility and filing-window rules from §4.2, throws `ValidationException` otherwise (matching every other precondition check already in `PraiseWorkflowService`).

New method: `decideAppeal(PraiseAppeal $appeal, string $decision, ?string $remarks, User $chair): PraiseAppeal`. Precondition: the deciding chair matches the appeal's `scope` (`isPraiseCommitteeChair('campus')` or `isPraiseCommitteeChair('system')`). On `denied`: just records the decision, nothing else changes. On `granted`:
- `scope='campus'`, nomination was `screened_fail` → nomination status reverts to `submitted` (re-enters screening).
- `scope='campus'`, nomination was `rejected` → nomination status reverts to `evaluated` (chair can `decide()` again).
- `scope='system'` → the associated `praise_system_forwards` row's `status` reverts to `submitted` (System chair can `decideSystemForward()` again).

No new state machine — granting an appeal only ever sets an existing status back to a value Phase 1-3's own transitions already read and act on.

## 6. Frontend

- **Nomination Show page**: for an `APPROVED` campus-level nomination with no existing forward, a "Forward to System Level" action (any active campus committee member); once forwarded, shows the forward's status and (once decided) the System chair's remarks. For a `screened_fail`/`rejected` nomination within the filing window, a "File an Appeal" action for the nominator/nominee; for a forward's `rejected` status, the same action scoped to `system`.
- **New page: System-Level Review** (`rewards.system-forwards.index`) — lists `submitted`/`deferred` forwards for the System chair to decide, mirroring the existing Approvals page's list-plus-decide pattern.
- **New page: Appeals** (`rewards.appeals.index`) — lists `pending` appeals scoped to the viewer's chair level(s), mirroring the same pattern.
- **Annual report**: a "Generate Annual Report" action on the existing Reports page, year-scoped, opening the generated PDF the same way `PraiseNominationController::downloadPdf()` already does (temporary S3 URL redirect).

## 7. Testing approach

TDD per project convention, extending Phase 1-3's test files and patterns: schema tests for the two new tables; model tests for the new relations; workflow-service tests for `forwardToSystem()`/`decideSystemForward()`/`fileAppeal()`/`decideAppeal()` covering every precondition and both appeal-grant reopening paths; controller/feature tests for the three new pages' authorization and actions; a service test for the annual report's data aggregation (not a byte-for-byte PDF snapshot, matching how `PraisePdfTest` already asserts on rendered HTML content rather than binary PDF output).
