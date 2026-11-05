# IPCR V2 Progress Monitoring — Design

Date: 2026-11-05. Scope: IPCR V2 only (V1 is decommissioned and untouched).

## Intent
Raters (immediate supervisors, Academic Unit Heads, Division Chiefs, others) rate an IPCR only at the end of the
period, but each target is a bundle of deliverables over months. Today nothing records progress between "Targets
Approved" and the rating. Goal: give raters an exception-based view of ratee progress during the period, and give the
final rating a documented basis. The official Q/E/T rating stays the only score.

## Decisions (approved by Junlou, 2026-11-05)
1. Diary entries linked to an IPCR item are visible to the rater from "Targets Approved" onward; unlinked entries stay private. The employee is told this.
2. Progress-report cadence is configurable per rating period, default monthly.
3. Interim status is a flag only (On track / At risk / Behind). No interim numeric score.
4. OCD, PMT and HR get the campus-wide dashboard, read-only. Administrator sees everything.
5. Committee heads: read-only committee progress line only; the committee board remains where the work is done.
6. Rater observations are private by default with a "share with ratee" option.
7. Admin "IPCR V2 Monitoring (All Stages)" is renamed "IPCR Records (All)"; Progress monitoring is a separate, shared screen.
8. Start with Phase 1.

## Design
- **Plan:** milestones per target (dated deliverables; computed status).
- **Actual:** the existing My Accomplishments diary, extended with quantity and a milestone link.
- **Review:** periodic progress report by the ratee + per-item rater flag and comment.
- **See:** one `IpcrV2MonitoringService`, scoped by viewer, behind one dashboard; the admin page is its widest scope.
- Rater observations log and item-linked coaching; rating screen shows the per-item trail.

## Scope by viewer
| Viewer | Scope |
|---|---|
| Administrator, OCD, PMT, HR (`ipcr.v2.monitor` roles) | all records |
| Division Chief | records of employees in their division |
| Academic Unit Head / unit head | employees in offices they head or academic units they head (current school year) |
| Other immediate supervisors | resolved via `IPCRWorkflowService::immediateSupervisorFor` (later phase) |

## Phases
1. Visibility + dashboard on existing data (no migration); admin page pagination/filters and rename; diary privacy notice.
2. Milestones + diary extension (quantity, milestone link) + "By target" view in My Accomplishments.
3. Progress reports, cadence setting, rater item flags/comments, notifications.
4. Observations, item-linked coaching, rating-screen trail.
5. Reminders/escalation, roll-ups, Monitoring Report PDF.
6. Auto-feeds (committee tasks, Submission Ratings); later separate cleanup deploy for the V1 plan link.

## Constraints
- Migrations additive only (blue-green). Files as links/base64 JSON, never multipart. Server-side pagination (large Inertia HTML trips Cloudflare Rocket Loader).
- Rater read access never grants rating or edit rights; the existing My Unit / Division views keep their gating.

## Phase 1 specifics
- Metrics per record (status in New Target … Submitted for Rating): item count, items with at least one linked entry, entry count,
  last entry date, unlinked entries in the period window, last coaching date, target-approval date, period elapsed %.
- Attention levels (derived, no stored flag): `high` — approved targets, no linked entry at all and >= 25% of the period elapsed,
  or last entry older than 45 days; `watch` — last entry older than 21 days, or any unlinked entries; otherwise `ok`.
- Records still before "Targets Approved" (New Target / For Review / Returned): `watch` at >= 20% of the period elapsed, `high` at >= 40%.
- Trail view (read-only): items with their linked entries and proofs, coaching sessions, status log. Unlinked entries show as a count only.
- Not in Phase 1: committee-head read-only line (needs the Phase 2 data), `ACIDAA`-over-AUH scope.

## Phase 2 specifics (built 2026-11-05)
- `ipcr_v2_milestones` (title, due date, optional planned quantity, status not_started/in_progress/done/blocked; "overdue" computed) under one core or support item; `accomplishments` gains nullable `quantity` and `milestone_id`.
- Builder's calls: milestones may be planned whenever the record is mutable (not only after targets are approved); due dates must fall inside the rating period; deleting a milestone keeps diary entries (milestone link nulled); deleting an item cascades its milestones.
- A diary entry's milestone must belong to the item it is linked to; moving entries onto another item (Pull into IPCR) clears a milestone link that no longer fits.
- Monitoring: any overdue milestone = watch; 4 or more, or the oldest more than 30 days late = high (revised after the real-data check: employees tick milestones themselves, so a late one is often just un-ticked). The trail shows milestones per target; evidence shows quantity and milestone.
- My Accomplishments: new "By target" tab (milestones, progress, log entry), entry form gains milestone and quantity.

## Phase 3 specifics (built 2026-11-05)
- `ipcr_rating_periods.progress_cadence` (monthly | quarterly | off, default monthly), set per period on the Rating Periods page.
- Cycles are calendar months/quarters across the period, starting with the cycle in which targets were approved; cycles that closed before approval are not owed. A missing report is `open` until the cycle ends, `due` for 7 days, then `overdue`.
- `ipcr_v2_progress_reports` (one per record per cycle: narrative + automatic snapshot of entries, quantity, milestones) and `ipcr_v2_progress_reviews` (supervisor flag On track / At risk / Behind + comment per item). Flags are signals, never scores.
- Builder's calls: the ratee may edit a submitted report until it is reviewed; "Request action" sends it back and the ratee resubmits; a reviewed report is locked. Only the immediate supervisor, OCD or Administrator can review (same rule as coaching sessions); other in-scope viewers read only.
- Monitoring: 1 overdue report = watch, 2 or more = high; the latest flag per target counts (any Behind = high, At risk = watch), so a later On track clears it.
- Notifications are in-app only (request type "IPCR Progress", category "Requests & approvals"): supervisor on submission, ratee on review. Reminders and escalation are Phase 5.

## Phase 4 specifics (built 2026-11-05)
- `ipcr_v2_observations` (note, date, optional target, `shared_with_ratee`, author) and nullable target links on `ipcr_v2_coaching_sessions`. Additive only.
- Notes: only the immediate supervisor / OCD / Administrator write them; only the author edits or deletes. A private note is visible to its author alone (not to the Division Chief, PMT, HR or Administrator); a shared note is visible to everyone who can see the trail and to the employee, who sees it on the By target card and is notified.
- Coaching: logged from the monitoring page through monitoring-scoped routes (the controller still enforces supervisor/OCD, plus Administrator), because the old V2 coaching routes sit behind `ipcr.v2.approve`, which Academic Unit Heads may not hold. A session can be about one target or general.
- `IpcrV2TrailService` builds the per-target trail (milestones, entries, latest supervisor flag, notes the viewer may see, linked coaching). It feeds the monitoring page and a read-only "Progress during the period" digest on the Division Chief, unit head and Administrator IPCR screens.
- Builder's call: the old V2 coaching list on the monitoring page was replaced by the Notes and coaching panel.

## Phase 5 specifics (built 2026-11-05)
- Reminders: `php artisan ipcr-v2:progress-reminders [--dry-run]`, scheduled weekdays 08:15, in-app only (category "Reminders & digests"). Stages, each sent once per record and cycle (`ipcr_v2_reminder_log`): `ratee_due`, `ratee_overdue`, `rater_overdue` (immediate supervisor), `escalated` (Division Chief, 14 days after the cycle ended, skipped when the chief is already the supervisor), `rater_review` (a submitted report waiting 5 days). Cycles that ended more than 30 days ago are no longer nagged (they still show as overdue in monitoring).
- Roll-up: the same rows grouped by division (campus-wide viewers) or office (everyone else), lagging first; empty when only one group. Shown as a Divisions / Units tab on Progress Monitoring.
- Monitoring Report PDF (`/performance-management/progress-monitoring/report`): summary, roll-up, and the employees who need attention with reasons, for the viewer's own scope and the page's filters. Navy and hairlines; red and amber appear only as status.
- Go-live safeguard (builder's call, not in the original plan): `ipcr_rating_periods.progress_reports_start`. Cycles ending before it are not owed. The migration sets it to the first day of the current month for periods that are open at deploy, so existing periods do not show every employee overdue for every past month on day one. Periods created later leave it empty (owed from target approval).
- Not built: a separate roll-up screen for the Director (OCD sees the campus-wide Divisions tab), and email reminders.

## Phase 6 specifics (built 2026-11-05)
- No new tables and no migration. `IpcrV2ExternalActivityService` reads, and never writes:
  - Submission Rating entries the employee tagged to a target (`submission_rating_ipcr_tags`); untagged entries are ignored.
  - Committee-board accomplishment posts made by the employee in the committee behind a committee-sourced support item (`employee_functions.sync_source_key = committee_assignment:{id}`), inside the rating period; plain notes and other people's posts are ignored.
- Both count as activity in monitoring: "targets with activity", "last activity", "no activity" and the no-activity / stale-activity attention rules now use diary entries + submissions + committee posts. The diary stays the employee's own; nothing is copied into it.
- Trail (monitoring page and the rating-screen digest): per target, submission count with average Q/E/T and last date, and for committee targets the committee's progress line (tasks done / overdue for this employee, posts, last post). This is the read-only committee progress line from decision 5; committee heads keep working on the committee board.
- Not built: the V1 plan link cleanup (`accomplishments.ipcr_plan_id`) — a separate, later "contract" deploy once V1 is fully retired; progress-report snapshots still count diary entries and milestones only.

## Real-data check (2026-11-05)
- Dev DB (production copy) had only 2 V2 records for the current period (New Target, For Review), so the approved-targets path could not be checked on real rows.
- Found and fixed: "how far into the period" was measured from the period start, so employees approved late, or a period already months old at launch, were flagged on day one. It now counts from the later of the period start, the monitoring go-live date, and (for approved records) the approval date.
- Found and fixed: one milestone more than 14 days late made someone "Needs attention"; softened to the rule above.
- All four Division Chiefs in the data also hold PMT (one is OCD), so they see the campus-wide view; the Division Chief scope applies only to a chief without PMT.
- Scale (synthetic, rolled back): 182 ratees in about 65 ms and 17 queries for the list plus roll-up.
