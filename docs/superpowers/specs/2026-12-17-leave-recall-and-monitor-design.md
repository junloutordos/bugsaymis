# Leave Recall + Leave Monitor — Design

Date: 2026-12-17 · Status: DRAFT for approval · Size: project

## Intent
The Campus Director asked for a formal way to recall an employee from approved leave when the exigency of service requires it, and a dashboard where she and the Division Chiefs can see who is out and what recalls are open.

Rules she gave (all binding):
- Only the exigency of service is a valid reason.
- The Division Chief / Head of Office recommends. **HR cannot initiate.** The Campus Director approves.
- A written recall order (memorandum) states the exigency and the exact dates recalled.
- Employee-initiated cancellation (existing flow) stays as is.

## Goals
- New "recall" record and workflow, separate from employee cancellation.
- Configurable per leave type: `recallable` switch. Default ON for Vacation (VL) and Force Leave (FL); HR opts others in.
- On approval: recalled dates dropped, credits restored, DTR days released, substitutions revoked (reuse `LeavePartialCancellationService` / `LeaveCancellationService`).
- Printable recall memorandum (PDF, mPDF, `sys_get_temp_dir()`), signed by the Director.
- Employee is notified and acknowledges the recall.
- "Leave Monitor" page: Director sees campus-wide, each Division Chief sees their division only.

## Non-goals
- No change to employee-initiated cancellation or its HR force-cancel permission.
- No recall of leave already fully taken (all dates in the past).
- No generic approvals engine; no new payroll logic.
- No auto-reinstating of the recalled dates later (employee files new leave).

## Anti-goals
- HR (or anyone below chief) starting a recall. A recall with no exigency text. A recall that leaves credits deducted for days not taken.

## Constraints
- Additive migrations only (blue/green). No Blade, no FormData uploads. Inertia + Vue 3. Indigo-minimal palette, no gradient text/glass badges; verify at 390px.
- Delegation: a chief's acting delegate may recommend (use `ActingFor::approver`, as `decideCancellation` does).
- CSC basis: Omnibus Rules Rule XVI Sec. 25 (forced leave), as amended by MC 41 s.1998: head of agency may cancel scheduled leave for exigency, and cancelled forced-leave days are not forfeited / not deducted. **Citation wording must be verified against the official text before it is printed on the memorandum or shown in the UI** (web check found only secondary sources; none addressed recall of leave already started).

## Approaches considered
A. **Separate `leave_recalls` table + service (chosen).** Clean history, supports several recalls per leave, holds acknowledgement and memo.
B. Reuse cancellation columns with a "recall" type — one slot per leave, muddled history, no acknowledgement. Rejected.
C. Generic leave-change approvals engine — far larger than needed. Rejected.

## Design

### Data (additive)
- `leave_types.recallable` boolean default false; migration sets true for codes VL, FL.
- `leave_recalls`: id, leave_application_id, recall_no (e.g. RC-2026-0001), dates (json), days, exigency (text, min 20), status (`recommended` → `approved` | `rejected` | `withdrawn`), recommended_by/at, decided_by/at, decision_remarks, credits_restored, acknowledged_at, memo_path (S3), timestamps. Index on (status), (leave_application_id).
- Rejection by Director ends it; chief may withdraw before decision.

### Workflow
1. Chief (or delegate) opens an approved leave of someone in their division with `recallable` type and at least one future/today date → picks the dates → writes the exigency → submits. Status `recommended`. Validations: not own leave, dates ⊂ remaining leave dates, no other open recall overlapping those dates.
2. Campus Director (role OCD) gets it in the Approvals Inbox (new "Leave Recalls" tab) and Leave Monitor. Approve / reject with remarks. Cannot be the requester's own.
3. Approve → transaction: partial (or whole, if all dates) cancellation via existing services with `reason = exigency`, record credits restored, generate memo, notify employee, chief, HR (info only). Head of Agency's own leave: out of scope (no one above her; flag to user).
4. Employee sees the recall on the leave page and on a banner; **Acknowledge** button stamps `acknowledged_at` (does not gate the recall taking effect).

### Permissions
- `hr.leave.recall.recommend` (Division Chiefs, delegates), `hr.leave.recall.decide` (OCD), `hr.leave.monitor.view` (Director, chiefs, HR read-only). Migration grants to roles; Administrator bypasses. HR gets view only, never recommend.
- Recallable switch edited on existing Filing Rules page (`hr.leave.rules.manage`).

### Leave Monitor (`/hr/leave/monitor`)
Premium, calm, indigo-minimal. Header with scope chip (Campus / Division name) and date-range control.
- KPI row: On leave today · Starting next 7 days · Recalls awaiting action · Recalled this month.
- Timeline strip: rows = employees, columns = next 30 days, bars colored by leave type family; recalled days hatched; today line.
- Tabs: **On leave / Upcoming**, **Recalls** (pending, history), per-division breakdown (Director only).
- Filters: division, leave type, search. Row action "Recall" (chief/delegate only, recallable types).
- Mobile (390px): KPI 2×2, timeline becomes a per-person list with date chips.
- Server-side scoping by role; paginate; eager load; no N+1.

### Recall memorandum (PDF)
Plain, no AI-template look (no purple/indigo). Memo header, To/From/Date, exact dates recalled, exigency text, CSC reference (verified wording), credit statement, Director signature block (uses existing signature image + QR/verify pattern if one exists for leave), acknowledgement line. Stored in S3, downloadable by employee, chief, Director, HR.

### Notifications
Reuse existing notification/mail pattern: Director on recommend; employee + chief on decision; HR info on approval (DTR/credit follow-up).

### Testing
Feature tests: permission matrix (HR cannot recommend), recallable switch, overlap rules, partial/whole recall credit restoration, DTR release, delegation, reject/withdraw, scoping of monitor by role. JS test for timeline grouping if non-trivial. Click-test list owed after deploy.

## Left to the builder
Exact permission-to-role grants, notification wording, timeline component internals, memo layout details, and whether FL (`requires_approval=false`) leaves appear with status `approved` — verify before coding.

## Open items for the user
1. Head of Agency's own leave: no recall path (nobody above her) — OK to leave out?
2. Deploy: admin/internal feature → no version bump unless you say otherwise.
