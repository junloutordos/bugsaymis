# Hazard Pay — Employee Review & Feedback (design)

Date: 2026-11-19 · Status: approved by Junlou (approach, decisions 1–3) · Size: project, built in one pass.

## Intent
Plantilla employees must receive their generated Hazard Pay calculation for the month, in-app and by email, so they can review it and give feedback **before** the period is finalized. Today only HR and the Hazard Allowance Committee see the numbers.

## Goals
- Every roster employee (Plantilla Teaching / Non-Teaching per `HazardReportService::rosterQuery()`) gets a personal statement: exposure days, rate tier, risk level, day-by-day basis.
- Employees can **Confirm** or **Raise a concern** (specific days + reason, optional evidence).
- HR resolves concerns, can republish a revised statement to affected employees only (versioned), and sees a status board.
- The committee sees a feedback summary at review time.
- Premium, mobile-ready UI consistent with the codebase (Atlas blue, Hazard shell, no gradient/glass).

## Non-goals / anti-goals
- **No peso amount** (decision 1): days, tier and rate only. Salary data is unreliable on prod (`payroll_items` only).
- No auto-confirmation of non-responders (decision 2): they are marked "No response".
- Employees cannot edit numbers; HR remarks/notes remain the only correction path.
- Do not change the existing committee review/endorsement semantics or the computation rules.

## Constraints
- Additive migrations only (blue-green expand/contract).
- Mail: one queued job per recipient on the `bulk` queue with stored delivery status + resend (prod relay drops idle SMTP, 451). Email carries a summary and a secure link, not the daily table.
- File evidence: base64 data URI in a JSON body to S3 (`Storage::disk('s3')`, private, served via proxy route). Never multipart.
- Employee routes: auth only, strictly scoped to the viewer's own statement (no IDOR). No email/push from "view as" sessions (existing NotificationService behaviour).
- Respect notification preferences (new Hazard Pay category). New audit actions need PHRASES entries.
- Verify UI at desktop and 390px.

## Approaches considered
1. **Employee stage before committee (chosen).** `draft → employee_review → under_review → endorsed`. Feedback changes numbers before the committee snapshot freezes, so no committee return/reopen churn.
2. Employee review in parallel with committee review on the same snapshot. Rejected: any accepted concern forces a committee return and reopen.
3. Employee review after endorsement. Rejected: feedback would arrive after the period is final.

## Design

### Workflow
- HR "Publish to employees" (preview + recipient count) on the Hazard Review page: sets `employee_review_opened_at` and `feedback_deadline` (default 3 working days; HR can close early or extend), snapshots one statement per roster employee, notifies each (in-app + email).
- Statement status per employee: `sent → viewed → confirmed | concern_raised → resolved(accepted | adjusted | declined) → (revised → sent again)`; closed window leaves unanswered as `no_response`.
- Submit to committee is allowed only when the window is closed. The committee snapshot includes a feedback summary (confirmed / concerns resolved / no response).
- Reopen/return semantics of the committee stage unchanged.

### Data (additive)
- `hazard_employee_statements`: review_id, user_id, revision, snapshot (JSON), status, viewed_at, responded_at, email_status, email_error, timestamps; unique(review_id, user_id); `revision` counter on the row, messages tagged with the revision (single row per employee per period).
- `hazard_statement_messages`: statement_id, author_id, kind (confirm|concern|reply|decision), body, days (JSON dates), evidence_key (S3), decision (accepted|adjusted|declined), timestamps.
- `hazard_period_reviews` + `employee_review_opened_at`, `feedback_deadline`, `employee_review_closed_at` (nullable).
- Notification category "Hazard Pay" (existing `Prefs` mechanism).

### Backend
- `HazardStatementService` (publish, republish, view, confirm, raise concern, reply/decide, close window, remind, summary).
- `SendHazardStatementEmail` job (per recipient, `bulk` queue, tries 3, backoff, idempotent on `email_status`) + `HazardStatementMail` + blade.
- `HR\MyHazardController` (employee: `/my-hazard`, show/confirm/concern/evidence proxy) and extensions to `HazardController` (feedback tab, publish/close/remind/decide/republish).
- Permissions: employee routes need only auth + own-row scope; HR actions reuse `hazard.access:manage`.

### UI
- Employee `/my-hazard`: hero card (exposure days, rate tier, risk level), month heat strip (full / half / none / WFH / leave / travel), day table (in-campus hours, gate-pass details), collapsed "how this was computed", sticky Confirm / Raise concern actions, concern modal (pick days, reason, optional evidence), message thread with HR. Mobile-first.
- HR "Employee Feedback" tab in the Hazard shell: status board (confirmed / concerns / no response), filters, thread drawer with decision actions, bulk remind, republish affected.
- Committee Review page: feedback summary card.

### Left to the builder
Exact copy, calendar visual details, email layout (existing blade email style), working-day deadline helper reuse.
