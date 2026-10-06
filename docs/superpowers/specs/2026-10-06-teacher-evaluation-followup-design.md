# Teacher Evaluation Follow-up (Steps 4–6) — Design

Date: 2026-10-06 · Status: awaiting spec review · Builds on: `2026-10-06-student-teacher-evaluation-design.md` (Plan A, built and merged to local `main`)

## Goal
Carry a released student evaluation through the rest of the CID process flow (PSHS CIM 5.0): **Step 4** post-evaluation conference (CID Chief, AUH, teacher), **Step 5** agreement on an improvement plan, **Step 6** performance monitoring and records filing under **R-13-CID-206** with a copy to HR.

## Decisions confirmed by the user (2026-10-06)
1. **Every teacher** with a released result gets a conference and an improvement plan each period (no GWA threshold). The board sorts low GWAs first.
2. A plan needs **three sign-offs in order: teacher agrees → AUH confirms → CID Chief approves.**
3. The filing copy goes to **HR** (accounts holding the `HR` role), in-app and by email.
4. **Conference notes** are readable by the involved teacher (only their own), the teacher's AUH and the CID (manage permission).
5. **Reminders are in-app only** (no email), run nightly, and the CID board shows when they last ran.

## Assumptions (not yet confirmed)
- Reminder windows: action due in 3 days; overdue once the day after, then weekly; conference reminder the day before; a plan stuck in any waiting stage for 7 days nudges the person it is waiting on, weekly.
- Nightly run at 06:30 via the existing scheduler; the board turns amber if the last run is older than 36 hours.
- **The HR copy excludes conference notes** (notes are confidential to teacher/AUH/CID). It includes the consolidated report, conference date/attendance, and approved plans.
- Filing is allowed while some teachers are incomplete, after an explicit "file anyway" confirmation; the filing records how many were incomplete.
- A teacher who heads their own unit: the CID Chief acts as their AUH; the CID Chief's own plan is approved by an Administrator.
- Plan authoring belongs to the AUH (the teacher agrees and may comment/add progress notes); the CID Chief approves only (does not author).

## Flow
```
released result ──► conference row auto-created (to_schedule)  [one per teacher per period]
CID Chief schedules ► scheduled ► held (notes) ► teacher acknowledges
AUH drafts plan (draft) ► sends to teacher (awaiting_teacher) ► teacher agrees (awaiting_auh)
  ► AUH confirms (awaiting_chief) ► CID Chief approves (approved) ► monitoring ► completed
  any approver may return it with a comment ► back to draft
period: filing checklist ► Secretary files R-13-CID-206 ► HR notified with the packet
```

## Data model (new, additive)
| Table | Purpose |
|---|---|
| `teacher_eval_conferences` | `period_id`, `teacher_id`, `auh_id` (resolved at creation), `status` (to_schedule/scheduled/held/cancelled), `scheduled_at`, `venue`, `held_at`, `conducted_by`, `notes`, `teacher_ack_at`, `teacher_comment`, `last_reminded_on`. Unique `(period_id, teacher_id)` |
| `teacher_eval_improvement_plans` | `period_id`, `teacher_id`, `auh_id`, `status` (draft/awaiting_teacher/awaiting_auh/awaiting_chief/approved/completed), `return_note`, `teacher_agreed_at`, `auh_confirmed_at/by`, `chief_approved_at/by`, `completed_at`, `last_reminded_on`. Unique `(period_id, teacher_id)` |
| `teacher_eval_plan_actions` | `plan_id`, `section_id` (CID-17 section, nullable), `focus`, `action`, `timeline`, `due_date`, `status` (pending/in_progress/done/dropped), `progress_note`, `completed_at`, `updated_by`, `last_reminded_on` |
| `teacher_eval_filings` | `period_id` (unique), `file_code` (`R-13-CID-206`), `filed_at`, `filed_by`, `incomplete_count`, `packet_s3_key`, `scan_s3_key` (optional signed scan), `hr_notified_at`, `hr_recipient_count` |
| `teacher_eval_reminder_runs` | `ran_at`, `sent_count` (the board's "last ran" heartbeat) |

All additive and nullable-safe for blue-green. Conference and plan rows are created idempotently by the release step (`firstOrCreate` per teacher per period), so every released teacher appears on the board.

## Roles and permissions
- Existing `cid.teacher-eval.manage` (CID Chief, CID Secretary, Administrator): schedule/record conferences, view all notes and plans, file.
- **New** `cid.teacher-eval.plan` — AUH: author and confirm plans for teachers in their own unit (scoped by `UnitResolver::isInUnitOf`).
- **New** `cid.teacher-eval.view-filing` — HR: view/download filed packets.
- Existing `cid.teacher-eval.view-own` — teacher: own conference, plan, agree/acknowledge/comment.
- CID Chief approval requires the `CID Chief` role (or Administrator), checked in the service, not only the route.
- Seeded by extending `TeacherEvaluationPermissionSeeder` (prod never auto-seeds; run once via ECS exec).

## Notifications
In-app **and email** for the big events: conference scheduled (teacher + AUH), plan approved (teacher + AUH), filing (HR, with the packet PDF). In-app only: plan sent to teacher, teacher agreed (to AUH), AUH confirmed (to Chief), plan returned, and every reminder. Emails use the existing base layout and `NotificationService::notifyUser`.

## Reminders (in-app, nightly)
`teacher-eval:send-reminders` at 06:30 with `withoutOverlapping()`; idempotent via `last_reminded_on` per row; writes a `teacher_eval_reminder_runs` row each run. Rules in "Assumptions". The CID board shows "Reminders last ran: <time>" and turns amber when stale (the May–July 2026 scheduler outage motivates this).

## Filing and the HR copy
Checklist per period: teachers without a held conference, without an approved plan, results not released. The Secretary files (`manage`): the system builds one PDF (mPDF, `sys_get_temp_dir()`; letterhead as Plan A) — cover with file code and date, the consolidated report, per teacher the conference record (date, attendees, acknowledged) and the approved plan table — stores it in private S3, and notifies every active user with the `HR` role (in-app + email attachment). An optional signed scan is uploaded as base64 JSON (never multipart) to private S3 and served through a proxy route. Re-filing replaces the packet and re-notifies HR with a new version note.

## UI (Vue 3 + Inertia, existing conventions)
- **CID — "Follow-up" tab on the period page:** one row per teacher with stage chips (Released → Conference → Plan → Monitoring), GWA (low first), overdue-action counts, reminder heartbeat; row opens a drawer to schedule/record the conference and see the plan. **"Filing" tab:** checklist, file/re-file, HR notification status, packet download, scan upload.
- **AUH — Unit Results:** per-teacher follow-up panel: conference details and notes, plan editor (actions pre-suggested from the teacher's two lowest sections), send/confirm/return, progress updates.
- **Teacher — My Evaluations:** conference card (date, notes once held, acknowledge + comment) and plan card (actions, agree, progress notes).
- Premium, calm styling matching Plan A (indigo-dominant, no gradient text/glass); local pagination 15/page.

## Privacy rules
- Conference notes only to: that teacher, that teacher's AUH (`isInUnitOf`), `manage`. Never in the HR packet. Note views are audit-logged.
- A teacher never sees another teacher's conference or plan; an AUH never sees another unit's.
- Plan content is visible to the teacher, their AUH, `manage`, and (approved plans only, inside the packet) HR.

## Testing
State-machine tests for every transition and role (including return-to-draft, the AUH-is-teacher substitution, Chief-only approval); authorization matrix (teacher/AUH/other AUH/HR/CID) for conferences, notes, plans, packets; conference/plan auto-creation on release (idempotent, one per teacher); reminders: each rule fires once, idempotent within the interval, heartbeat row written, command registered in the scheduler; filing checklist, "file anyway", packet PDF is a real PDF without notes, HR recipients only active `HR`-role users, re-file; seeder grants. Real browser walkthrough with the owner (dev student/Google login limits apply; use the log mailer).

## Delivery
One implementation plan, ~7 tasks, same method as Plan A (tests first, one whole-branch review at the end): schema/models/permissions; conference service + release hook + board data; plan state machine; monitoring updates + reminders command + heartbeat; filing + packet + HR notice; CID/AUH/teacher UI; verification. Deploy notes: additive migrations only; rerun `TeacherEvaluationPermissionSeeder` once after deploy; the scheduler/cron must be running for reminders; a version bump re-emails all employees.

## Out of scope
Feeding evaluation results or plans into IPCR/PMS; scores below a minimum respondent count (kept as in Plan A); AtlasGo mobile; retention/archiving policy for filed packets.
