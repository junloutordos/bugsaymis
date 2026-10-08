# Class Record — Quarterly Approval, Lock & Unlock Design

Date: 2026-10-08 · Status: draft for review · Module: `class-records.*`

## 1. Goal

Replace the single, record-wide sign-off with a **per-quarter** approval cycle:

> Teacher submits a quarter → Academic Unit Head (AUH) → Assistant CID Chief for Academic Affairs (ACIDAA) → CID Chief. On final approval the quarter is **locked**. A locked quarter reopens only through an **unlock request** that goes through the same chain (or an audited admin emergency unlock). Every stage is signed with the existing PIN + digital-signature infrastructure and handled from the Approval Inbox.

Success criteria
- Each of Q1–Q4 has its own independent state, signatories, timestamps and signatures.
- A quarter that is in review or approved cannot be edited through *any* write endpoint.
- Approvers act from `/approvals` (inbox) as well as from the record page; no stage can be skipped or signed twice by one person.
- Printed/exported records show the signatories of the quarter being printed.
- Stuck approvals and unsubmitted quarters generate reminders and escalation.

Out of scope: changing grade computation, the grading-option rules, the WAT module, or the past-school-year read-only rule (kept as is).

## 2. Decisions (confirmed by the user, 2026-10-08)

| # | Decision |
|---|---|
| D1 | After an approved unlock, the edited quarter goes through the **full chain again**. |
| D2 | Prod has **no `checked` records**, only `submitted` ones. Each legacy `submitted` record becomes a **Q1 submission** at the stage it is currently in; Q1 is locked; Q2–Q4 start draft. |
| D3 | Unlocking an earlier quarter **cascades**: one request reopens that quarter and every later *approved/in-review* quarter together (Q2–Q4 running grades depend on it). The request form lists the affected quarters. |
| D4 | `class-records.admin` keeps an **emergency unlock**: reason required, audit-logged, approvers/teacher notified. |
| D5 | Submit opens **on the quarter's `end_date`** in the Quarter Calendar (`school_year_quarters`, configured in WAT). Before that date the Submit action is disabled with the date shown. No end date configured → not gated. No other pre-conditions (readiness checklist warns, never blocks; Q(n) does not require Q(n−1) approved). |
| D6 | **Reminders and escalation are in scope** (§8). |

## 3. Current state (what we build on)

- `class_records.status` ∈ draft/submitted/checked/archived, with `auh_checked_*`, `acidaa_checked_*`, `checked_*` columns — one chain for the whole school year.
- `class_record_quarters.is_locked/locked_at` — a manual teacher lock; admin-only unlock.
- `ClassRecordSignoffService` — approver resolution (`unitHeadIds`, `auhIsAcidaa`, `acidaaFor`, `needsAcidaaStage`), PIN-first-then-state-change, atomic `transition()` (409 on race), `sign()` via `DigitalSignatureService` (failures logged, never block), `contentHash()`.
- `ApprovalInboxController` dispatches by `type` (`VALID_TYPES`, `resolveRecord`, `authoriseApprove`, `checkPending`, `delegateApprove`, `delegateDecline`); `Inbox.vue` already hosts the `DigitalSignaturePin` modal. `assessment_deletion_requests` is the in-module precedent.
- `SchoolYearQuarter` (`start_date`/`end_date` per school year + quarter), edited in WAT.

## 4. Data model (additive only — blue-green safe)

### 4.1 `class_record_quarter_approvals` (new)

One row per **cycle** of a quarter's submission or unlock request.

| Column | Notes |
|---|---|
| `id`, timestamps | |
| `class_record_id`, `class_record_quarter_id`, `quarter` (1–4) | FKs; keep FK names ≤ 64 chars (MySQL) |
| `type` | `submission` \| `unlock` |
| `cycle` | 1, 2, … per quarter; increments on every new submission after an unlock |
| `status` | `awaiting_auh` \| `awaiting_acidaa` \| `awaiting_cid` \| `approved` \| `returned` \| `cancelled` |
| `requested_by_id`, `requested_at` | teacher who submitted / requested unlock |
| `reason` | required for `unlock`; the approver's reason when `returned` |
| `auh_user_id`, `acidaa_user_id` | **approvers snapshotted at submit** (nullable = stage not required) |
| `auh_by_id/auh_at`, `acidaa_by_id/acidaa_at`, `cid_by_id/cid_at` | who actually signed, when |
| `cascade_quarters` | JSON, `unlock` only: quarters reopened together (D3) |
| `content_hash` | sha256 of that quarter's content at submit (§6) |
| `acting_as` | null \| `admin` (emergency / admin override) |
| `last_reminded_at`, `reminder_count` | §8 |
| `legacy_record_signoff` | bool — row created by the backfill (D2) |

Indexes: `(class_record_id, quarter, cycle)`, `(status)`, `(auh_user_id, status)`, `(acidaa_user_id, status)`.

### 4.2 Existing tables

- `class_record_quarters.is_locked/locked_at` **kept** as the enforced flag. Set true on submit; stays true while in review and after approval; set false on return, approved unlock, or admin emergency unlock. All existing lock guards keep working.
- `class_records.status` and the `auh_/acidaa_/checked_` columns **kept, no longer authoritative**. `status` becomes derived: `checked` when all four quarters approved, `submitted` when any quarter is in review, else `draft`. Nothing is dropped (expand/contract: any later drop is a separate deploy).
- `digital_signatures` unchanged; new rows use `signable_type = ClassRecordQuarterApproval`.

### 4.3 Derived quarter state (for the UI)

`not_started | draft | awaiting_auh | awaiting_acidaa | awaiting_cid | approved | returned | unlock_pending | reopened`, computed from the latest approval row(s) of the quarter.

## 5. Backend architecture

### 5.1 `QuarterApprovalService` (new, replaces `ClassRecordSignoffService` for sign-off)

Single engine for both `submission` and `unlock` types.

- **Resolution** — move/reuse `unitHeadIds`, `auhIsAcidaa`, `acidaaFor`, `needsAcidaaStage`; run once at submit and snapshot into the row. If a snapshotted approver is later deactivated or loses the designation, an admin can **reassign** the stage (audit-logged); until then the item stays visible to Administrator and CID Chief.
- **Transitions** (each: `assertSigningPin` first → atomic `transition()` with expected state → `sign()` → notify next stage):
  `submit`, `approveAuh`, `approveAcidaa`, `approveCid`, `return(reason)`, `cancel` (teacher withdraws before the AUH acts), `requestUnlock(reason, cascade)`, `adminEmergencyUnlock(reason)`.
- **Final approval of a submission** → quarter stays locked, record status re-derived.
- **Final approval of an unlock** → every quarter in `cascade_quarters` gets `is_locked=false`, derived state `reopened`; the next submit creates `cycle+1`. Earlier approval rows and signatures are retained as history.
- **Return** (decline from any stage, reason required) → `status=returned`, quarter unlocked, teacher notified; resubmission is a new cycle.
- **Guards kept from today**: a teacher never approves their own record; no person signs two stages of one cycle; the CID Chief role stage cannot be done by someone who already signed AUH/ACIDAA; Administrator acting on a stage is recorded `acting_as=admin`.
- **Concurrency**: double-click/race returns 409 (existing pattern).
- **Submit gate (D5)**: `SchoolYearQuarter` row for (record's school year, quarter); allowed when `end_date` is null or `today >= end_date`. Error message names the date. Past-school-year read-only rule unchanged.
- **Shared PEHM records**: any teacher in `allTeacherIds()` may submit/request unlock; none may approve.

### 5.2 Lock enforcement

One `QuarterLock` guard (`assertEditable(ClassRecord, quarter)`) called from **every** write endpoint that mutates quarter data: scores, assessments (create/update/delete/copy/plot), students/roster changes that affect the quarter, attendance and ILA entries tied to a quarter, WAT-driven writes, grading-option changes. Part of Phase 1 is a grep-driven audit of all `ClassRecord*Controller` write paths plus an automated test that iterates routes and asserts a locked quarter returns 403/422. The ad-hoc `status==='submitted' && !admin` checks (`ClassRecord::canChangeGradingOption`, `ClassRecordController` ~L634) are replaced by the guard.

The old manual `lock` endpoint is removed from the UI (a locked state now means "in review/approved"); the route stays for one release returning 410 to avoid breaking cached clients. `unlock` becomes the admin emergency unlock (D4).

### 5.3 Controllers & routes

- `ClassRecordQuarterApprovalController`: `submit`, `cancel`, `requestUnlock`, `emergencyUnlock`, `show` (timeline JSON for the panel).
- Approver actions are reachable from both the record page and the inbox through the same service methods (inbox delegates).
- Routes under `class-records/{classRecord}/quarters/{q}/approval/...` with named routes; permissions via service-level checks (stage-based, like today), not a new global permission, plus one new permission `class-records.approvals.reassign` for reassigning stranded stages (granted to Administrator).

### 5.4 Approval Inbox integration

- New types in `VALID_TYPES`: `class_record_quarters` and `class_record_unlock_requests` (both backed by `class_record_quarter_approvals`, differentiated by `type`).
- `ApprovalInboxService::getPendingItems()`: tab per type; AUH sees rows where `auh_user_id = me AND status = awaiting_auh`; ACIDAA `acidaa_user_id = me AND awaiting_acidaa`; CID Chief (role) `awaiting_cid`; Administrator sees the union.
- `normaliseClassRecordQuarter()` builds the card: subject/section/teacher, quarter + cycle, submitted date, **stats** (enrolled, assessments, score completeness %, class average, at-risk count), signer timeline, `view_url` to the read-only record.
- `authoriseApprove`/`checkPending`/`delegateApprove`/`delegateDecline` extended; decline requires a reason and maps to `return`.
- The sidebar badge (`totalPendingCount`) picks these up automatically.
- Read-only record access for approvers reuses `ClassRecordMonitorScopeService::canView` extended to "has an open or past approval row on this record as snapshotted approver".

### 5.5 Notifications & email

Bell notification at each hand-off (existing `NotificationService`, deep link to the record/inbox). Email only for: final approval, return, unlock approved/declined (queued; adapt `ClassRecordCheckedMail` to name the quarter). **Dev `.env` sends real mail** — tests must use `Mail::fake()` and the dev run uses a log mailer.

## 6. Signatures & integrity

- `contentHash` narrowed to one quarter: assessments (id, max score) and every active student's scores for that quarter (existing algorithm, scoped by quarter). Stored on the approval row at submit.
- Each stage signs the same hash with metadata `{stage, quarter, cycle, type, acting_as?}`; PIN verified before any state change; signing failure logged and never blocks (existing behaviour).
- Because the quarter is locked from submit to approval, the hash cannot drift; a periodic/on-demand verify compares the stored hash to the live content (surface "content changed since approval" to admins — defensive, since lock bypass should be impossible).
- Optional (Phase 5): on final approval, freeze computed quarter grades via the existing `SnapshotService` so printed grades equal approved grades.

## 7. Legacy migration (D2)

Data migration (idempotent, resumable, additive):
- For each non-archived `class_records` row with `status = 'submitted'`: create one `class_record_quarter_approvals` row — `quarter=1`, `cycle=1`, `type=submission`, `legacy_record_signoff=true`, copy `requested_by_id`/`submitted_at`, and copy whichever of `auh_checked_*`, `acidaa_checked_*` are set; `status` = `awaiting_auh`/`awaiting_acidaa`/`awaiting_cid` according to `ClassRecordSignoffService::stage()` logic. Snapshot approvers from the same resolvers. Set Q1 `is_locked=true`. Existing legacy `digital_signatures` rows stay attached to the `ClassRecord` and are displayed as the Q1 signatures.
- `draft` records: no rows. `archived`/past-SY: untouched.
- The old record-level stage endpoints (`check-auh`, `check-acidaa`, `check`, `submit`) stay for one release as thin wrappers over the new service acting on Q1 so in-flight browser sessions and cached UIs don't 404, then are removed.
- Dry-run command first (`class-records:backfill-quarter-approvals --dry-run`) printing counts per stage; run against prod only when the user says so. Order of rollout: expand (tables + backfill + wrapper endpoints) is safe alongside old code.

## 8. Reminders & escalation (D6)

Scheduled command `class-records:send-approval-reminders` daily 06:45 (`withoutOverlapping`), in `routes/console.php`; thresholds are class constants.

| Trigger | Action |
|---|---|
| Quarter `end_date` reached, quarter not submitted | Bell to the teacher on the end date, then every 3 days until submitted |
| Approval pending at a stage > 2 days | Bell + one digest email per approver listing their pending items; repeat every 2 days |
| Approval pending at a stage > 5 days | Escalate: notify the CID Chief and the ACIDAA (once per 3 days), mark the item "Overdue" in the inbox and monitor |
| Unlock request pending > 2 days | Same as approvals |

`last_reminded_at`/`reminder_count` on the row prevent duplicates. Calendar gaps (no `end_date`) → no unsubmitted-quarter reminders. The scheduler outage history (cron dead May–Jul) means the command also exposes "last run" on the Monitor page so a silent failure is visible.

## 9. UI/UX

Follows project rules: indigo-dominant, status colours only for real status, no gradient text/glass badges/blob glows, Heroicons outline, `en-PH` dates, plain JS.

### 9.1 Record page (`Show.vue` stays; logic moves into new components)

- **`QuarterStatusStrip`** — Q1–Q4 stepper above the grid; each step shows a status chip (Draft · In review · Approved & locked · Returned · Reopened) and the active quarter is selected. Locked steps carry a lock icon.
- **`ApprovalTimeline`** — Teacher → AUH → ACIDAA → CID Chief with name, time, "Verified signature" link (existing verify route), current step highlighted, skipped stage shown as "Not required — <reason>". Cycle history in a collapsible list.
- **`SubmitQuarterModal`** — readiness checklist (missing scores, empty assessments, students without grades — warnings only), quarter stats, the quarter-calendar date gate (disabled with "Opens on <date>"), PIN field via the existing PIN component.
- **`UnlockRequestModal`** — reason (required), the list of quarters that will reopen together (D3), PIN.
- **Banners** — locked (read-only grid, request-unlock button), returned (approver's reason, resubmit), unlock pending, overdue.
- Approver view: same page read-only with a sticky action bar "Approve & sign / Return with reason" when it is their stage.
- `useQuarterApproval` composable owns the fetch/actions (returns refs).

### 9.2 Approval Inbox

Two tabs (Class Record Quarters, Unlock Requests) with a detail drawer reusing the generic sections plus a stats row and the timeline; actions: **Approve & sign** (PIN modal), **Return with reason**, **Open record**. Overdue badge. Empty state copy per tab.

### 9.3 Elsewhere

- `Index.vue`: four quarter pips per row instead of one status; filter by quarter state.
- `Monitor/Index.vue`: quarter × state matrix, overdue column, reminder last-run indicator.
- PDF/Excel footers (`ClassRecordFooterBuilder`, `ClassRecordPdfService`, `ClassRecordExcelService`): per-quarter signatories and verification QR of that quarter's final signature; unapproved quarters print "Pending approval".
- `ClassRecordFinalGradeController` / annual tab: shows each quarter's approval state; annual finalisation requires Q1–Q4 approved (warning in this release, not a hard block).

UI verification: screenshot via the Vite-preview/stub-layout method (no dev login forging); frontend-design skill applied at implementation.

## 10. Testing

Feature tests (scratch test DB, never drop `bugsaymis_test`):
- Full chain happy path per quarter; AUH-is-ACIDAA, no-ACIDAA, ACIDAA-teaches, shared PEHM variants; wrong-person 403; double-sign guard; PIN failure leaves state unchanged; 409 race.
- Submit gate before/after `end_date`; null calendar.
- Return → resubmit cycle 2; unlock request → full chain → reopen; cascade D3; admin emergency unlock logged + notifies.
- Lock enforcement iterating every write route (§5.2).
- Inbox: per-role visibility, approve/decline delegates, badge count, admin union.
- Backfill: each legacy stage maps correctly, idempotent, dry-run counts.
- Reminders: thresholds, no duplicates, escalation.
- Note: 5 stale WAT tests already fail; reported separately, not touched.

## 11. Phasing (each phase shippable; migrations additive; deploy only when told)

1. **Engine** — migrations, models, `QuarterApprovalService`, `QuarterLock` + write-endpoint audit, legacy wrappers, backfill command (dry-run), tests.
2. **Record-page UX** — strip, timeline, submit/unlock modals, banners, notifications, derived record status.
3. **Inbox integration** — types, tabs, cards, delegates, badge.
4. **Unlock & admin emergency unlock** — request flow, cascade, UI, notifications.
5. **Reminders & escalation** — command, schedule, overdue UI, monitor last-run.
6. **Outputs & polish** — PDF/Excel footers, Monitor matrix, Index pips, annual-tab state, snapshot freeze, user guide + What's New entry.

Note: local `main` carries unpushed class-record commits (ACIDAA stage, 4th-signatory); deploying this refactor ships them too.

## 12. Risks

| Risk | Mitigation |
|---|---|
| A write endpoint missed → edits to a locked quarter | Central guard + route-iterating test; hash re-verify |
| Stranded item (approver gone) | Snapshot + admin reassign + escalation to CID Chief |
| Cascade surprises teachers | Request form lists affected quarters before submit |
| Legacy in-flight sessions break | One-release wrapper endpoints |
| `Show.vue` size | New logic only in new components/composable |
| Real emails from dev | `Mail::fake()` in tests; log mailer in dev |
