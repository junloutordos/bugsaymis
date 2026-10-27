# Calendar of Activities (SWR-2026-0003) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A planning-level Calendar of Activities (title, dates, budget) that everyone can view without budget, that Document Tracking "Activity Proposal" documents are validated against, and that updates immediately when a proposal is logged.

**Architecture:** New `Planning` submodule (models in `App\Models\Planning`, rules in `App\Services\Planning\CalendarProposalService`), surfaced as its own page and hooked into Document Tracking through a `requires_calendar` document-type flag and a draft `calendar_proposals` record. All migrations are additive (blue-green safe). Budget is stripped server-side for users without `planning.calendar.budget`.

**Tech Stack:** Laravel 12, Vue 3 + Inertia 2, Tailwind, PHPUnit (scratch test DB), Heroicons.

**Spec:** SWR-2026-0003 (`~/Downloads/SWR-2026-0003.md`, flowchart `~/Downloads/Calendar of Activities flow chart.png`) plus the decisions in "Approved decisions" below.

## Approved decisions (2026-10-27, user)

1. Planning Officer encodes/imports directly; MIS admin also may.
2. Date-only mismatch (same title + budget) skips cancellation, goes to date selection.
3. Unresponsive date holder escalates to the Planning Officer after 3 working days.
4. Planning Officer may flag an entry `allows_concurrent` (no conflict raised against it).
5. Calendar changes apply at DTS logging with a "pending approval" badge; revert if the document is rejected or cancelled.
6. Calendar entries link to CID Competitions & Winnings so budget per competition is trackable.
7. Calendar is visible to all logged-in employees (no Parent/Student accounts).
8. Premium UI/UX; update Help Center, Page Guide and Module Monitor.

## Global Constraints

- Controllers return `Inertia::render`, thin; logic in services. Philippine locale for dates and ₱ amounts.
- No `FormData`; CSV/Excel import sent as base64 JSON. `Storage::disk('s3')` only.
- Migrations additive + `down()`; never drop/rename existing columns. `calendar_activities` (NOT `activities`, which is the legacy Activity Planner).
- Soft-delete = `status` column. Stage files by name; no push/deploy without the user's word.
- UI: minimal, indigo-dominant, status colors only for real status; no gradient text, glass badges or blob glows; navy text.
- Exact user-facing copy: "Cancelled Activities/Competitions is not sufficient to replace proposed Activities/Competitions." and "Waiting confirmation from proponent of changed dates."
- Budget never in props/exports for users lacking `planning.calendar.budget`, except a proponent's own selected activity.

## Review Focus

- Two proponents claim the same date or the same cancelled budget simultaneously → exactly one wins; the other gets a validation error (row lock test).
- Cancellation chain A→B→C loops or a holder who never answers → capped depth + 3-working-day escalation; test expiry command.
- Document rejected/cancelled after calendar applied → dates, budget and cancelled activities restore exactly.
- Multi-day or non-contiguous dates; weekends/holidays/suspensions (`school_calendar_events`) warn but do not silently pass.
- Budget leak via Inertia props, CSV export, or API JSON for a non-budget user.

---

## File Structure

- Create `database/migrations/2026_10_27_100000_create_calendar_activities_tables.php` (activities, dates, proposals, proposal_cancellations, date_change_requests, logs)
- Create `database/migrations/2026_10_27_100100_add_calendar_links_to_documents_and_types.php` (documents.calendar_activity_id, documents.calendar_proposal_id, document_types.requires_calendar, competitions.calendar_activity_id)
- Create `app/Models/Planning/{CalendarActivity,CalendarActivityDate,CalendarProposal,CalendarDateChangeRequest,CalendarActivityLog}.php`
- Create `app/Services/Planning/{CalendarService,CalendarProposalService,CalendarImportService}.php`
- Create `app/Http/Controllers/Planning/{CalendarController,CalendarManageController,CalendarProposalController,CalendarChangeRequestController,CalendarBudgetReportController}.php`
- Create `routes/planning.php` (required from `web.php`), `database/seeders/PlanningPermissionSeeder.php`
- Create `app/Console/Commands/EscalateCalendarChangeRequests.php` (scheduled daily in `routes/console.php`)
- Create Vue: `resources/js/Pages/Planning/Calendar/{Index,Manage,BudgetReport}.vue`, `resources/js/Components/Planning/{ProposalWizard,ChangeRequestDrawer,CalendarGrid,ActivityBadge}.vue`
- Modify `DocumentTrackingController::{store,update,complete,returnDoc}` (hooks only), `DocumentTracking/Index.vue` (activity dropdown + wizard), `DocumentTypeController` (flag), `ApprovalInboxController`/`ApprovalInboxService` (new type `calendar_changes`), `navigation.js`, `config/atlas-modules.php`, `resources/help/ops.php`, Competitions form/show (link + budget)
- Tests: `tests/Feature/Planning/*`, `tests/Unit/Planning/*`, extend `HelpCenterTest` expectations only if shape changes

---

### Task 1: Schema, models, permissions

**Files:** the two migrations, models, `PlanningPermissionSeeder`, `tests/Feature/Planning/SchemaTest.php`

**Interfaces — Produces:**
- `CalendarActivity` fields: `school_year_id`, `kind` (`activity|competition`), `title`, `status` (`programmed|proposed|rescheduled|cancelled|completed`), `budget` decimal(12,2), `budget_remaining` decimal(12,2), `proponent_id`, `office_id`, `allows_concurrent` bool, `source` (`planning|proposal`), `document_id?`, `remarks`, `created_by`; `hasMany dates()`, `forUser(User): array` (omits budget fields unless permitted).
- `CalendarActivityDate`: `calendar_activity_id`, `date` (index on `date`).
- `CalendarProposal`: `proponent_id`, `calendar_activity_id?`, `title`, `proposed_budget`, `proposed_dates` (json), `status` (`draft|awaiting_confirmation|settled|logged|reverted`), `document_id?`; `cancellations()` rows `(proposal_id, cancelled_activity_id, budget_released)`.
- `CalendarDateChangeRequest`: `proposal_id`, `affected_activity_id`, `requested_dates` json, `status` (`pending|accepted|rejected|escalated|expired`), `parent_id?`, `holder_id`, `responded_at`, `due_at`.
- `CalendarActivityLog`: `calendar_activity_id`, `actor_id`, `action`, `before` json, `after` json, `reason?`.
- Permissions: `planning.calendar.manage`, `planning.calendar.budget`, `planning.calendar.override`; roles "Planning Officer" (create if missing) gets manage+budget+override, "Budget Officer" gets budget, Administrator bypasses.

- [ ] Write failing test asserting tables/columns exist, `forUser` hides `budget` for a plain user and shows it for a `planning.calendar.budget` holder.
- [ ] Run test (FAIL), write migrations (additive, `down()`), models, seeder; run test (PASS).
- [ ] Commit: `feat(planning): calendar of activities schema, models, permissions (SWR-2026-0003)`

### Task 2: Calendar service + conflict/budget rules (core engine)

**Files:** `CalendarService.php`, `CalendarProposalService.php`, `tests/Unit/Planning/ProposalRulesTest.php`

**Interfaces — Produces:**
- `CalendarService::conflicts(array $dates, ?int $ignoreActivityId): Collection<CalendarActivity>` — overlaps with active entries, skipping `allows_concurrent`; `warnings(array $dates): array` for weekends/holidays/suspensions.
- `CalendarProposalService::start(User, array $data): CalendarProposal` — compares title/dates/budget with the calendar; returns `needs_cancellation` per rules (title missing or budget > programmed; date-only change does NOT need cancellation).
- `::sufficiency(CalendarProposal): array{ok:bool,shortfall:float,message:?string}` where need = `proposed_budget − programmed budget`, covered by sum of cancelled `budget_remaining`; message is the exact approved string when not ok.
- `::selectDates(CalendarProposal, array $dates): array` — no conflict → accepted; conflict → accepted temporarily, creates `CalendarDateChangeRequest` per affected holder (status `awaiting_confirmation`), cap chain depth 5 then requires Planning Officer override.
- `::respond(CalendarDateChangeRequest, bool $accept, ?array $newDates)` — accept requires new dates and re-checks conflicts (creates child request); reject keeps original dates and returns the proposal to date selection.
- `::settle(CalendarProposal)`, `::apply(CalendarProposal, Document)` (inside `DB::transaction` with `lockForUpdate` on affected activities and dates; revalidates), `::revert(CalendarProposal)` restoring dates/budget/cancelled status from logs.

- [ ] Write failing tests for: exact-match passes; budget over → cancellation required; date-only → no cancellation; insufficient cancellation message; sufficient passes; conflict creates request; accept→new-date chain; reject keeps original; concurrent-flag ignored; budget not reusable twice; `apply` then `revert` restores state; two concurrent applies for the same date → one fails.
- [ ] Run (FAIL), implement, run (PASS).
- [ ] Commit: `feat(planning): proposal validation, conflict and budget engine`

### Task 3: Planning management (encode, import, edit) + audit

**Files:** `CalendarManageController`, `CalendarImportService`, routes, `Manage.vue`, feature tests

**Interfaces:** `POST planning.calendar.store|update|cancel`, `POST planning.calendar.import` (JSON `{file_base64, filename}` of CSV/XLSX with columns title, kind, start, end, budget, proponent_email; dry-run preview then confirm). Every change writes a `CalendarActivityLog`. Requires `planning.calendar.manage`.

- [ ] Failing tests: manage permission gate; create/update/cancel writes log; import preview flags bad rows and unknown proponents; commit imports atomically.
- [ ] Implement; run PASS. Commit: `feat(planning): calendar encoding, import and audit log`

### Task 4: Public calendar view with budget gating

**Files:** `CalendarController::index` (`GET /planning/calendar`), `Index.vue`, `CalendarGrid.vue`, `ActivityBadge.vue`, tests

Everyone logged in as employee (exclude Parent/Student) sees title, dates, kind, status badge ("Pending approval"/"Rescheduled"/"Cancelled"). Budget keys absent from props unless permitted. Filters: kind, month, status, office. Real-time refresh via existing Echo channel broadcast `CalendarUpdated` on every apply/revert ("reflected immediately").

- [ ] Failing tests: payload lacks budget for plain user; present for budget holder; Parent/Student forbidden; filters work.
- [ ] Implement controller + broadcast; build premium UI (month grid + agenda list, sticky header, subtle status chips, empty state, mobile agenda). Run tests PASS.
- [ ] Commit: `feat(planning): calendar of activities page with budget gating`

### Task 5: Proposal wizard API + UI (Steps 1–5)

**Files:** `CalendarProposalController`, `CalendarChangeRequestController`, `ProposalWizard.vue`, `ChangeRequestDrawer.vue`, feature tests

Routes (all JSON/axios): `GET planning.proposals.options` (programmed activities for dropdown, proponent's own budget only), `POST planning.proposals.start`, `.cancellations`, `.dates`, `GET .{proposal}`, `POST planning.change-requests.{id}.respond`, `POST planning.change-requests.{id}.override` (needs `planning.calendar.override`). Wizard stepper mirrors the flowchart (Select → Validate → Cancellations with live remaining-budget meter → Dates with live conflict highlight → Waiting/Settled).

- [ ] Failing tests per route including authorization (only holder responds; only owner edits draft).
- [ ] Implement; build wizard + holder drawer with accept/reject and new-date picker. Run PASS.
- [ ] Commit: `feat(planning): proposal wizard and date-change confirmation`

### Task 6: Document Tracking integration

**Files:** migration flag (Task 1), `DocumentTypeController` (toggle), `DocumentTrackingController::store/update/complete/returnDoc` hooks, `DocumentTracking/Index.vue`, `tests/Feature/DocumentTracking/CalendarProposalFlowTest.php`

When `document_types.requires_calendar`, the create form shows the activity dropdown (live from the calendar); subject/budget/dates prefill; "Log" disabled until the proposal is `settled` (server enforces: `store` rejects an unsettled proposal). On success: `CalendarProposalService::apply` in the same transaction, `documents.calendar_activity_id` set. Rejected/cancelled/returned-to-origin terminal outcomes call `revert`. Seed the "Activity Proposal" type flag via migration data update (additive).

- [ ] Failing tests: unsettled proposal rejected; successful log updates calendar and broadcasts; reject/cancel reverts; non-calendar types unaffected.
- [ ] Implement; run PASS (existing DTS tests too). Commit: `feat(dts): activity proposals validated against the calendar of activities`

### Task 7: Notifications, Approvals Inbox, escalation

**Files:** `EscalateCalendarChangeRequests` command + schedule (daily 08:00, `withoutOverlapping`), inbox type `calendar_changes`, mail + `NotificationService::notifyUser` calls, tests

Holder gets in-app + email on request; 3 working days (Mon–Fri) unanswered → status `escalated`, Planning Officer notified and may override.

- [ ] Failing tests: request notifies holder; command escalates only overdue pending ones; inbox lists a holder's pending request and approve/reject delegates to `respond`.
- [ ] Implement; PASS. Commit: `feat(planning): change-request notifications, inbox type and escalation`

### Task 8: Competition link + Budget report

**Files:** competitions create/edit/show (select calendar entry, show programmed/proposed budget), `CalendarBudgetReportController`, `BudgetReport.vue`, tests

Budget report (needs `planning.calendar.budget`): per activity programmed vs proposed vs released-by-cancellation, filter by school year/office/kind, ₱ en-PH formatting, CSV export (budget-gated). Competitions list shows budget column to budget holders only.

- [ ] Failing tests: gating; totals reconcile (programmed − released + proposed); competition link stores `calendar_activity_id`.
- [ ] Implement; PASS. Commit: `feat(planning): budget report and competition budget link`

### Task 9: Navigation, Help Center, Page Guide, Module Monitor

**Files:** `navigation.js` ("Calendar of Activities" under Records/Planning for all employees; "Manage Calendar" and "Budget Report" gated), `resources/help/ops.php` (new article `calendar-of-activities` with overview, tasks, flow, problems, `routes` patterns, `page_tasks`, tours using `data-help` anchors on the new pages, plus update the `document-tracking` article for the Activity Proposal step), `config/atlas-modules.php` (new `calendar_of_activities` entry: primary_table `calendar_activities`, `pending_approvals` on `calendar_date_change_requests` status `pending|escalated`, queue/job classes, dependencies `['employees','document_tracking']`, maturity 3, notes), `HelpInfoButton` on the new pages.

- [ ] Run `HelpCenterTest` first (expect FAIL after adding the article without a valid route), fix until PASS; verify the module appears on the Atlas Modules dashboard.
- [ ] Commit: `feat(planning): nav, help center, page guide and module monitor entries`

### Task 10: Polish, verification, release prep

- [ ] Premium UI pass on all new pages (spacing, typography Inter, skeleton/empty/error states, keyboard focus, 390px phone width via `emulate`); screenshot via Vite preview + stub layout.
- [ ] Full PHPUnit for Planning, DocumentTracking, HelpCenter on a scratch DB; `npm run build` in a tracked-only worktree (case-sensitivity check per memory).
- [ ] Do NOT push/deploy. Report outcomes; on user's release word, post `released` + version to the SWR API and add the version seed migration.

---

## Self-review

- Spec coverage: calendar + hidden budget (T1,T4), dropdown in DTS (T6), immediate updates (T4 broadcast, T6 apply), Steps 1–7 (T2,T5,T6), cancellation sufficiency (T2), conflict/holder confirmation (T2,T5,T7), permissions (T1), decisions 1–8 (T3, T2, T7, T2, T6, T8, T4, T9–T10).
- Type consistency: proposal statuses `draft|awaiting_confirmation|settled|logged|reverted` and request statuses are defined once in T1 and used verbatim in T2–T7.
- Open risks: the "Planning Officer" role may not exist on prod; the seeder/migration creates it, and the user assigns people afterward.
