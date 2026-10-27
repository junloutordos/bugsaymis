# Document Tracking Approval Steps + Co-proponents Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (the user chose Native inline execution for this feature family). Steps use checkbox syntax.

**Goal:** Activity Proposals (and any type configured the same way) route through real approval steps — Division Chief of the filer → Accountant → Budget Officer → FAD Chief → Campus Director — with Approve/Reject decisions that finalize or revert the Calendar of Activities, and can be prepared by a main proponent plus co-proponents.

**Architecture:** Additive columns on `document_type_routing_steps` (`receiver_mode`, `step_kind`, `decision_label`) and `document_routings` (`step_kind`, `step_label`, `decision`); new tables `document_co_proponents`, `calendar_activity_co_proponents`. `App\Services\DocumentTracking\ApprovalRoutingService` resolves/previews/validates a chain; `ApprovalFlowService` decides (approve → next step / complete+finalize calendar; reject → cancel + revert calendar, escalating to Planning on drift). Existing types behave exactly as before.

**Tech Stack:** Laravel 12, Vue 3 + Inertia, PHPUnit on scratch DB `bugsaymis_scratch_apv`.

**Spec:** user messages 2026-10-27 (chain, co-proponents, defaults) — see "Approved decisions".

## Approved decisions (2026-10-27)
1. Filer is the Division Chief → that step is skipped and recorded ("filed by the Division Chief").
2. Role steps: any ONE holder of the role decides; the others' copies close.
3. Accountant / Budget Officer certify with remarks only (no amount).
4. Reject is final (document cancelled, calendar reverted); existing Return stays; the UI prompts the approver to confirm the rejection reason (server also requires `confirm=true` + remarks ≥ 5 chars) and points to Return for revisions.
5. Co-proponents (employees) can view/edit details, are notified, share the calendar entry (see budget, answer date requests); only the main proponent or an admin withdraws.
6. After final approval notify filer, co-proponents and Planning Officers.

## Global Constraints
- Additive migrations only (blue-green); existing steps/routings default to `receiver_mode=user`/`step_kind=action` and behave unchanged.
- Controllers thin; logic in services; no multipart; Philippine locale; stage files by name; no push/deploy without the user's word.
- Budget visibility stays behind `CalendarActivity::forUser()` / `canSeeBudget()`.

## Review Focus
- Filer is the Division Chief / has no division / chief inactive / a role has no holders → filing blocked or step skipped exactly as decided, never a silently stuck document.
- Two holders of the same role decide at the same time → exactly one decision wins, the other is closed.
- Reject after the calendar drifted → document still rejected, Planning notified, no exception to the approver.
- A non-approval completion path (Mark Complete & File) must not bypass unfinished approval steps.
- Co-proponent powers don't leak edit/withdraw/budget access to anyone else.

## Tasks
1. Schema + models (`receiver_mode`, `step_kind`, `decision_label`, routing snapshots/decision, co-proponent tables).
2. `ApprovalRoutingService` (resolve step receivers incl. filer's Division Chief, `previewChain`, validation) + hook into `DocumentTrackingController::store` + `GET document-tracking/chain-preview`.
3. `ApprovalFlowService::decide` + `POST routings/{routing}/decide` (approve/reject/confirm), calendar finalize/revert link, complete-guard, notifications.
4. Co-proponents (filing, access/edit, calendar entry sharing, notifications).
5. UI: Types step form (mode/kind/label), filing form (co-proponents + chain preview), document page (approval panel, reject-confirm modal, timeline, Rejected badge).
6. Help Center / page guide / Module Monitor updates, version-neutral; final review.
