# IPCR Function Requests — design

Date: 2026-12-21 · Status: awaiting approval · Scope: IPCR V2 Core/Support functions (employee request → rater decision)

## Intent

Core and Support rows on an IPCR are synced from the employee's Employee Functions. Employees cannot open or edit that module (`EmployeeFunctionAccess::canManage` returns false for anyone acting on themselves; only HR and heads in scope can), so an employee whose real work is missing from their IPCR — or who carries a function that no longer applies — has no way to say so. This feature lets the employee **request to add or remove a function** from their IPCR page, and lets the **rater (immediate supervisor) or the head in scope approve or decline** it. Approval performs the change exactly as the Employee Functions page would. It must look and feel premium and explain itself at every step.

## Decisions made with the owner

- **Employee supplies a name plus chosen Work Distribution Plan(s)** (not free text only). The plan brings the success indicator, so the row rates like any other. The approver may change the plan before approving.
- **One dedicated request record** (own table), shown on the IPCR page and in the Approvals inbox. Not the Employee Functions page (employees cannot open it) and not the Request Center (service requests).
- **Approver is the rater** (immediate supervisor from the IPCR chain; OCD for a Division Chief). Anyone for whom `EmployeeFunctionAccess::canManage($actor, $employee)` is true (HR/admin, heads in scope) may also decide, matching who can already edit that employee's functions.
- **Requests are filed and approved only while the IPCR's targets are editable** (`New Target`, `Returned for Revision`, `For Review`). Afterwards the page says to ask the rater to return the IPCR first.
- **Approval applies the change like the Employee Functions page does, then the existing sync puts the row on the IPCR** and weights rebalance automatically.
- **Functions from the employee's own committee or teaching-load assignments are locked** ("From your committee assignment"): no removal request. They are owned by those modules and re-created by sync.
- Atlas blue only (existing `indigo-*` scale); mockups reviewed in the brainstorm (`.superpowers/brainstorm/…/function-requests-flow.html`).

## Goals

1. An employee can request **Add** (type Core/Support, function name, one or more Work Distribution Plans, a reason) and **Remove** (existing function, a reason) from their IPCR page.
2. The employee sees their requests with status, a 3-step tracker, and the approver's reason when declined; they can withdraw a pending request.
3. The approver sees a decision card: who, what, the success indicator it brings, the reason, and the **before/after weights** (reusing `FunctionWeightBalancer`); actions: Approve, Change plan, Decline (reason required).
4. Approval changes the employee's functions and IPCR rows; decline and withdraw change nothing.
5. In-app and email notice to the approver when a request arrives, and to the employee when it is decided.
6. Every request and decision is audit-logged and readable in the audit log.
7. A short "How function requests work" guide in the panel, consistent with the journey bar's guide.
8. Works at 390px; accessible (status is text and icon, not colour only).

## Non-goals / anti-goals

- No change to Employee Functions access: employees still cannot open that module.
- No removal requests for load-assignment-sourced rows; no bulk requests; no editing of an existing function (only add and remove).
- Not a general approval framework; it is one request type that plugs into the existing Approvals inbox.
- Must never apply a change silently or bypass an approver: an employee can never approve their own request, even if they hold a head scope over themselves (`canManage` already forbids self).
- Must not let a request alter an IPCR that is past editable statuses, and must not drop rated or logged work (existing prune rule stays).

## Data model (new table, additive and blue-green safe)

`employee_function_requests`: `id`; `user_id` (employee, FK cascade); `ipcr_v2_id` (FK, nullOnDelete, the record it was filed from); `action` (`add` | `remove`); `function_type` (`core` | `support`, for add); `label` (string, for add); `output_outcome` (nullable text); `work_distribution_plan_ids` (JSON array, the employee's choice); `approved_plan_ids` (JSON, what the approver finalised, nullable); `employee_function_id` (FK nullOnDelete, for remove); `reason` (text); `status` (`pending` | `approved` | `declined` | `cancelled`); `decided_by` (FK nullable), `decided_at`, `decision_note` (text, required on decline); timestamps. Indexes: `(user_id, status)`, `(status)`. Migration has a `down()`.

Rules: at most one pending **add** per `(user_id, lower(label), function_type)` and one pending **remove** per `employee_function_id`.

## Flows

- **File (employee):** from the IPCR page's Core or Support table. Validate: owner only, IPCR in an editable target status, plans exist for the current fiscal year, reason required, no duplicate pending. Notify the approver(s).
- **Decide (approver):** approve (optionally change the plans first) or decline with a reason. On approve, in one transaction: re-check the request is still `pending` and the IPCR still editable, then apply. **Add:** create the `EmployeeFunction` (source `wdp`, weight mode auto, `created_by` the approver), sync its plans, `FunctionWeightBalancer::rebalance`, then `IpcrV2GenerationService::syncNewFunctions($record)`. **Remove:** the same logic as `EmployeeFunctionController::destroy` (dismissal rows for catalog sources, then delete; pruning of unused IPCR rows is the model's existing event), then rebalance. Notify the employee.
- **Withdraw (employee):** pending → cancelled; no notice needed beyond the approver's list updating.
- **Overtaken:** if the IPCR has moved past editable statuses or the function is already gone, approval is refused with a plain message; the approver can decline, the employee can withdraw.
- **Shared code:** extract the add/remove logic from `EmployeeFunctionController` into one service used by both the controller and the request service, so behaviour cannot drift. Existing controller tests must still pass.
- **Removal warning:** if the function's IPCR row already has accomplishment data, both the employee form and the decision card say "Rows with accomplishments stay on the IPCR" (the existing rule).

## Who sees and decides

- Filing and viewing own requests: permission `ipcr.v2.create` plus ownership of the IPCR (same as other employee actions).
- Deciding: the rater from `IPCRWorkflowService::immediateSupervisorFor($employee)`, or anyone with `EmployeeFunctionAccess::canManage`. Route permission `ipcr.v2.approve` where the actor is a Division Chief or OCD; other raters decide through the Approvals inbox, which the builder must confirm reaches them (see open items).
- The Approvals inbox gets a "Function requests" section following the existing request-type pattern in `ApprovalInboxService` (see the assessment-deletion request for the shape).

## UI (screens, from the approved mockups)

1. **Employee, IPCR page:** "Request a function" button on each of the Core and Support table headers; per-row "Request removal" (lock label for committee or loading rows); a drawer or modal form (type, function, plan picker with search showing the success indicator, reason, a "What happens next" note); a "Your function requests" card with status pills, tracker (Sent → Rater reviews → Added to IPCR) and the decline reason.
2. **Approver:** decision card in the Approvals inbox and on the employee's IPCR page (for raters who open it): who asks, the plan's success indicator, the reason, before/after weights with a small bar, **Approve / Change plan / Decline with reason**.
3. **Guide:** collapsible "How function requests work", plain language, per role.
4. Empty, loading, error and offline-safe states for each; Philippine locale dates (`en-PH`).

## Constraints

- Laravel 12 / Vue 3 `<script setup>` plain JS / Inertia / Tailwind. JSON or Inertia posts only (never multipart; Cloudflare WAF).
- Migration is additive (new table), safe for the blue-green deploy; no destructive change.
- Approver emails go through the existing notification and `IpcrV2StatusMail`-style queued mail; new audit actions need a `PHRASES` entry in `AuditLogPresenter`.
- New UI verified at 390px and desktop. Reuse `AppButton`, the journey bar's visual language, and existing plan-picker components where they exist (`WorkDistributionPlan::forFiscalYear`).

## Approaches considered

1. **Dedicated request record, surfaced on the IPCR page and in the Approvals inbox (chosen).** Clear ownership, an audit trail, one place per role. Costs a new table and one inbox section.
2. **Open the Employee Functions page to employees with limits.** Rejected: it exposes weights and other people's tooling, and bypasses the approval step the owner wants.
3. **Reuse the Request Center.** Rejected: built for service requests and ARTA timing, not for changing IPCR rows.
4. **Free-text-only request, approver attaches the plan.** Rejected by the owner: the employee knows the context; a plan-bearing request rates like any row immediately.

## Parts left to the builder

- Exact file names and the shared service's name; the migration timestamp.
- How the decision card appears on the IPCR page for each rater type (see open items).
- Final copy for notices, the guide, and empty states (drafted from this doc, reviewed by the owner).
- Plan-picker details (search, scope to the current fiscal year, show success indicator and "rated by").

## Open items to verify while building (assistant's calls)

- **Where non-Division-Chief raters act on an IPCR.** `My Unit` is view-only and the Division Chief page is for chiefs. The Approvals inbox is the guaranteed place; if another rater page exists, add the card there too.
- **Which employees hold `ipcr.v2.create`.** Confirm every employee role that files an IPCR has it, or file under `ipcr.v2.view` plus the ownership check.
- **Who is the approver for the employee with no resolvable rater** (`immediateSupervisorFor` returns null): fall back to OCD and show that on the card.
- **Version bump:** this is employee-facing, so it likely ships with a version bump at release; decided at release time.

## Testing

- **Request rules:** filing, duplicate-pending guard, wrong status, non-owner, locked (loading/committee) row removal refused.
- **Decisions:** approve add (function and IPCR row appear, weights rebalance, plans as finalised), approve remove (row pruned, dismissals recorded, accomplishment data kept), decline requires a reason, self-approval impossible, double decision refused, overtaken request refused.
- **Notifications and audit:** approver notified on file, employee on decision; audit rows readable.
- **Shared service:** existing `EmployeeFunctionController` tests unchanged and green.
- **Frontend:** compile checks of touched `.vue` files, node tests for any pure helpers, `vite build`, and a 390px/desktop screenshot of the three screens; click-test owed after deploy.
