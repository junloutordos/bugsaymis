# Students see their approved Weekly Assessment schedule (Student Portal + AtlasGo) — Design

Status: mockup approved 2026-12-18 (`docs/superpowers/mockups/wat-student-view/index.html`); this doc awaiting approval.
Size: a project (backend + portal page + app screen), one plan.

## Intent
Students are emailed their week once the CID Chief approves their section's Weekly Assessment Tracker (WAT). The email is the only place they can see it, and it is not sent when approval lands after the week's Monday. Give students a place in the Student Portal and AtlasGo that always shows the same approved schedule, with a premium, clean UI.

## Goals
- Student sees, per week, only their own classes: day, time, subject, title, type, teacher, Major/Graded.
- The portal, the app and the email always agree, because they share one builder.
- Past weeks and the next week (if already approved) are reachable by a week navigator.
- Push notification (AtlasGo) when a week is approved, next to the email; email gets an "Open in Student Portal" button.

## Non-goals / anti-goals
- No scores, compliance figures, review internals, comments, or other students' classes — ever.
- No parents (students only, same as the email).
- No new table or stored copy of the schedule (it is computed from the approved review).
- Does not change the existing `GET /api/mobile/student/assessments` (installed 1.5.0 apps keep using it).
- Not a Shorebird patch: the app screen ships with the next store release (it depends on the unreleased redesign).

## Constraints
- Additive only (blue-green): no migration is expected; if one is needed it must be additive.
- Vue plain JS, Inertia; Atlas blue `#0867DB` (`#0054B0`, tint `#EAF2FD`), no indigo/purple on the new page.
- AtlasGo: palette/`ListGroup` design system, offline snapshot cache, 44dp targets, 200% text, light + dark; guard test for hard-coded colours.
- Student identity: portal = `session('student_pisaysystemID')` → `students.id`; app = `$request->user()->id` (student token). Parent tokens must not reach it.

## Approaches considered
- A. Restyle the existing endpoint — cheap, but shows unapproved plots, so the app would disagree with the email. Rejected.
- B. One shared per-student "week" builder over the approved review (chosen). Reuses `WatStudentScheduleService`, which already builds each student's week from the very data the signatories approved, with roster matching for pooled Science Core/Elective.
- C. Snapshot a copy at approval — always matches what was mailed, but needs a table and backfill; not worth it. Rejected.

## Design
**Visibility rule.** For the student's enrolled section in the school year and a Monday `week_start`, find the `wat_reviews` row. Show the week when status is `approved`, or `amended` (a reschedule was accepted, awaiting re-signature). For `amended` or `revision_pending_at` set, show the schedule with an "Update in progress" notice (decision 1: your recommendation). Any other status, no row, or a week outside the current school year → "not approved yet" state (HTTP 200, not an error). Late approvals (after Monday, no email) still show.

**Backend.**
- `WatStudentScheduleService::forStudent(WatReview $review, Student $student): ?array` — same shape as one `forReview()` entry (`days`, `counts`); `forReview()` refactored to reuse the shared per-student logic so email and screens cannot drift. Adds teacher and time already present in the item.
- New `StudentWeeklyAssessmentView` (or method on the service) resolving student → section → review → payload `{ week: {start, end, label}, state: approved|pending_update|not_approved, approved_at, counts, days[], prev, next }`. `prev`/`next` are Mondays within the school year (next only up to the coming week).
- Portal: `StudentPortal/AssessmentController@index` (Inertia, `?week=YYYY-MM-DD`), route `student-portal.assessments`, nav entry in `StudentPortalLayout`.
- App: `GET /api/mobile/student/weekly-assessments?week=` in `StudentSelfController` (new method; old `assessments` untouched), student-only.
- Notifications: on approval (where `NotifyWatApprovedStudentsJob` dispatches), also push to students via the existing push channel; the job's email-only window rule stays, push uses the same recipients. Email template gets an "Open in Student Portal" button.

**Portal UI** (per mockup): week navigator with "This week" and Today marker, summary strip, green "Approved by the CID Chief · date" line, day-by-day timeline cards, dashed empty days, "Update in progress" banner, "Nothing approved for this week yet" state; checked at 390px.

**AtlasGo UI** (per mockup): rebuilt Assessments screen — week navigator, day chips with dots, summary row, day cards, pending-update banner, empty state, offline copy via `cachedGet` with `StaleBannerFor`; Home "This week" tile links to it; falls back to the old endpoint is NOT needed (screen ships with the new app).

## Tests (written first)
Backend: unapproved/missing/other-section week hidden; approved shows; amended/pending shows notice; pooled elective reaches only enrolled students; student A never gets student B's items or any scores; weeks outside the school year refused; parent token 403; late approval still visible; email and screen payload agree for the same student (same builder). App: model parsing, states, offline copy, accessibility/guard tests. Portal: page renders states at 390px (manual check).

## Left to the builder (my calls, flagged)
- Whether a short per-review-cycle cache is needed (only if `weekData` proves slow; default none).
- Exact push copy and deep link target.
- Week navigator limit for past weeks (default: whole current school year).

## Rollout
Portal + API + push can deploy first (no app change needed). The app screen ships with the next store release. Admin/student-facing, so a version bump follows the usual release process; nothing is deployed until you say so.
