# Approver Delegation Phase 2 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (native, inline). Steps use checkbox syntax.

**Goal:** An approved delegation takes effect in the high-volume flows (audit matrix rows 1-11): the delegate sees the delegator's items in the Approvals Inbox, approves or declines them with their OWN PIN and account, and every action is ledgered "for X · SO No.".

**Architecture:** The delegate stays `$request->user()` everywhere, so PIN, signature snapshot and the recorded approver are the delegate's own. A request-scoped `ActingFor` seam (set by `ApprovalInboxController` after `ApprovalAuthority` confirms the delegation) supplies the *effective approver* (the delegator) to the AUTHORITY and STAGE checks only. The Inbox listing runs `ApprovalInboxService` once per delegator and tags items.

**Spec:** `docs/superpowers/specs/2026-12-09-approver-delegation-design.md`, `docs/superpowers/specs/2026-12-09-approval-flow-audit.md`, Phase 1 plan.

## Global Constraints
- Delegate never decides their own request; own authority wins; not transitive (`ApprovalAuthority::capacityFor`).
- Emailed signed links stay delegator-only. No change to them.
- Honoured types live in `config/delegation.php` `honoured_types` (starts empty; each flow task adds its type). Delegation changes nothing for a type not listed.
- Atlas blue, no purple. Tests one phpunit at a time via `dt.sh`.

## Review Focus
- Delegation ended/expired/paused mid-session: the next action is refused 403.
- Delegate who is ALSO an own-authority approver of the same item: acts as own, not tagged.
- Requester is the delegate: refused (escalates as today).
- Item for a delegator the delegate does not cover: 403, never listed.
- Decline path must be gated exactly like approve.

### Task 1: ActingFor seam and Inbox authorisation
**Files:** Create `app/Services/Delegation/ActingFor.php`; modify `app/Http/Controllers/ApprovalInboxController.php` (approve/decline), `config/delegation.php`; test `tests/Feature/Delegation/InboxDelegatedActionTest.php`.
**Produces:** `ActingFor::set(Request,User $delegator,AccessDelegation)`, `ActingFor::approver(Request): User` (delegator when acting else `$request->user()`), `ActingFor::delegation(Request): ?AccessDelegation`; controller method `authoriseApproveOrDelegated($user,$type,$record,$request): void`.
- [ ] Test: a delegate approves an item routed to the delegator (use `vehicle_requests` DC stage once Task 5 lists it; Task 1 uses a fake honoured type through config override) -> 200 path reaches the module; an uncovered user gets 403; type not in `honoured_types` gets 403; requester==delegate gets 403; after revoke gets 403.
- [ ] Implement: on 403 from `authoriseApprove($user)`, if `type` is honoured, loop `ApprovalAuthority::actingForIds($user)`; for the first delegator D where `authoriseApprove(D)` passes and `capacityFor($user,D->id,$requesterId)` is `delegated`, `ActingFor::set`. After a successful (non-error) delegate action call `ApprovalAuthority::record`.
- [ ] Same gate in decline. Commit.

### Task 2: Inbox "Delegated to me"
**Files:** modify `app/Services/ApprovalInboxService.php`, `ApprovalInboxController::index`, `resources/js/Pages/Approvals/Inbox.vue`; test `tests/Feature/Delegation/InboxDelegatedListingTest.php`.
- [ ] Test: delegate's `getPendingItems()` includes the delegator's honoured-type items with `delegated_for` {id,name,so_number}; nothing for non-honoured types; none after revoke; items whose requester is the delegate excluded.
- [ ] Implement: for each delegator id run `new ApprovalInboxService($delegator)` restricted to honoured types, tag items, merge into the tabs. Inbox UI: chip "for NAME · SO No." on tagged rows and drawer line "You are acting for NAME under SO No.". Commit.

### Tasks 3-10: one per flow (each: read module controller, RED test for delegate approve AND decline, seam, GREEN, add type to `honoured_types`, commit)
3 `it_job_requests` (DC, OCD) · 4 `vehicle_requests` · 5 `facility_requests` · 6 `work_requests` · 7 `service_requests` · 8 `messengerial_requests` · 9 `gate_passes` (+ Unit Head) · 10 `leave_applications` (stage resolved for the delegator via `ActingFor::approver`).
Module seam rule: authority/stage checks use `ActingFor::approver($request)`; PIN (`assertSigningPin`), recorded `updated_by`/signature snapshot keep `$request->user()`.

### Task 11: cancellations and HR documents
`leave_cancellations`, `gate_pass_cancellations`, `hr_document_requests` through the same seam.

### Task 12: Notices and UI
Approver action-needed emails also go to the in-force delegate; Delegation page `modulesHonoured` filled from config labels; close-out: all suites one at a time, `vite build`, ledger, report. Phase 3 stays as in the audit matrix.
