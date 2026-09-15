# Attendance Monitoring Module (HR / Administrator / OCD / Division Chief)

**Date:** 2026-09-15
**Status:** Approved (design phase) — pending implementation plan

## Problem

There is no single place for HR, Administrator, OCD, or a Division Chief to
see "who is present, late, absent, or on leave today" at a glance. The
existing `/hr/biometric` page is a raw device punch-log tool (HR-only,
resolve/import focused, not scoped by division, not a status view) — it
answers "what did the device record" rather than "who's here today."

## Goal

A daily attendance status roster, scoped by role, that HR/Administrator/OCD
can view campus-wide and a Division Chief can view for their own division,
updating live as punches arrive (from either biometric device — GT200 or
the new FacePro2 — once
`2026-09-15-facepro2-adms-direct-integration-design.md` ships; it also works
today off whatever `dtr_records` already contains from manual imports).

## Scope decision: status roster, not a raw punch feed

The existing `/hr/biometric` live-feed panel already covers "watch raw
punches arrive." This module is deliberately the complementary view: a
per-employee daily status roster, not a duplicate scrolling log. It reuses
the same live broadcast event for its "just updated" affordance but the
primary UI is the roster.

## Role scoping (reuses the existing Executive Dashboard pattern)

`ExecutiveDashboardController::resolveLens()` already implements exactly
the scoping this module needs for a different module — this design copies
that pattern rather than inventing a new one:

- **Administrator** (`isSuperAdmin()`), **OCD** (`hasRole('OCD')`), and
  **HR** (holder of `hr.employees.manage`, the existing HR-officer
  permission) get the **campus-wide lens**: all active employees, with an
  optional division filter dropdown.
- **Division Chief** (a user who is `divisions.division_chief_id` for some
  active division, and doesn't already qualify for the campus-wide lens
  above) is **locked** to their own division — no filter control shown,
  same as the Executive Dashboard's behavior for this role.

New permission: `hr.attendance.monitor` (view-only), granted to the HR
Officer role, OCD role, and Division Chief role via the permission seeder.
Administrator bypasses via `isSuperAdmin()` as usual. This is intentionally
separate from `hr.biometric.manage`/`hr.biometric.monitor` — those gate the
raw log/import tool; this permission gates the new roster, and a Division
Chief should never gain access to raw punch-log resolve/import tooling
through it.

## Data & status classification

Roster rows come from `dtr_records` (joined to `users`, `divisions`,
`offices`) for the selected date (default: today), scoped per the lens
above. Reuses the existing `attendance_status` values written by
`DTRService`: `present`, `half_day`, `absent`, `on_leave`, `holiday`,
`wfh`, `on_official_business` — no new status vocabulary invented.
`late_minutes` renders as a secondary badge/indicator on top of `present`.

**Today-specific rule:** `dtr_records` rows only get created once a punch
(or a leave sync) actually happens for that date — there is no
pre-populated "everyone starts as absent" row. For **today only**, an
employee in scope with no `dtr_records` row yet must render as **"Not Yet
Recorded"**, never as "Absent" — the workday may simply not have started
or reached that employee's check-in time yet. This distinction only
applies to the current date; a past date with no record is a genuine
absence and renders as such.

Summary cards above the roster: counts per status for the current
scope/date (e.g. "142 Present · 8 Late · 3 Absent · 5 On Leave · 12 Not Yet
Recorded").

## Live updates

Subscribes to the existing `BiometricPunchRecorded` broadcast (the same
private channel `/hr/biometric` already listens on) and, on receipt, either
patches the matching row's status in place or re-fetches that one row —
implementation detail for the plan to settle, but the event and channel
already exist and don't need any backend change for this module to consume
them.

## Components

- **`AttendanceMonitoringController@index`** (Inertia page) — resolves the
  lens (reusing/extracting the `resolveLens()`-style logic, ideally sharing
  it with `ExecutiveDashboardController` rather than copy-pasting, if that
  extraction is low-risk within the plan's scope; otherwise a parallel
  implementation following the identical pattern is acceptable and lower
  risk).
- **`AttendanceMonitoringService`** — builds the roster + summary counts for
  a given `(divisionId|null, date)`, eager-loading `user.division`,
  `user.office`, and the matching `dtr_records` row per user, applying the
  "Not Yet Recorded" rule for today.
- **`Attendance/Monitoring/Index.vue`** — roster table + summary cards +
  (campus-lens only) division filter + date picker, Echo subscription for
  live row updates. Philippine locale date formatting per project
  convention.

## Drill-down

Clicking a roster row links to the existing `/dtr/{user}/show` page when
the viewer already holds `hr.dtr.*` access (most likely true for HR/OCD/
Administrator); for a Division Chief who doesn't hold that permission, an
inline expand of that day's AM/PM times is shown instead rather than a
broken/403 link.

## Testing

- Feature tests for role scoping: a Division Chief sees only their own
  division's roster and cannot pass a `division_id` param to see another
  division; OCD/Administrator/HR see campus-wide and can filter; a random
  Faculty/Staff user without `hr.attendance.monitor` gets 403.
- Feature test for the "Not Yet Recorded" vs "Absent" distinction: an
  employee with no `dtr_records` row for today renders as "Not Yet
  Recorded"; the same employee with no row for a past date renders as
  "Absent".
- Feature test for summary count accuracy against a seeded mixed-status
  roster.

## Out of scope for this design

- Any change to `/hr/biometric` itself — it remains the raw log/import
  tool, unchanged.
- Device-health monitoring (is a device currently reachable/offline) —
  `biometric_devices.last_relay_at` already exists for this and could
  surface here later, but is not part of this module's first version.
- Historical trend reporting (weekly/monthly attendance analytics) — this
  is a daily/point-in-time status view; reporting is a separate concern.
