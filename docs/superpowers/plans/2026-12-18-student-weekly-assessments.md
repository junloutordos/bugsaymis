# Students See Their Approved Weekly Assessments — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each student can open their approved weekly assessment schedule in the Student Portal and AtlasGo, matching the approval email, with a push when a week is approved.

**Architecture:** One per-student week builder in `WatStudentScheduleService` (already used by the email) plus a thin `StudentWeeklyAssessmentView` that resolves student → section → approved review → payload. The portal (Inertia) and the mobile API both return that payload; AtlasGo renders it with the redesign design system and the offline snapshot cache.

**Tech Stack:** Laravel 12 / PHP, Vue 3 + Inertia + Tailwind (portal), Flutter + Riverpod + dio (AtlasGo), PHPUnit, flutter_test.

**Spec:** `docs/superpowers/specs/2026-12-18-student-weekly-assessments-design.md` (mockup: `docs/superpowers/mockups/wat-student-view/index.html`)

## Global Constraints

- Portal repo `/Users/junlou/bugsaymis-docker/src/bugsaymis`, branch `devoct2026` (commit by path, never `git add -A`; unrelated modified files `.claude/*`, `.codex/memory.md`, `AGENTS.md` must not be staged). No push/deploy until the user says so.
- AtlasGo repo `/Users/junlou/bugsaymis-mobile`: work in a worktree on new branch `feat/student-weekly-assessments` cut from `feat/premium-redesign-v2` (tip `fdbe976`). Never stage `macos/Flutter/GeneratedPluginRegistrant.swift`.
- Additive only: no migration. `GET /api/mobile/student/assessments` is NOT modified.
- Students only. Never expose scores, compliance, review internals, comments, or items from classes the student is not rostered in. Parent tokens get no access.
- Portal page uses Atlas blue `#0867DB` (dark `#0054B0`, tint `#EAF2FD`), no indigo/purple, verified at 390px. Plain JS Vue, no TypeScript.
- AtlasGo: `context.palette` only (guard test `no_hardcoded_colors_test`), 44dp targets, works at 200% text, light + dark.
- Tests run one phpunit at a time: `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit <target> 2>&1 | grep -v -E 'OpenTelemetry|^#[0-9]|^/var/www/html/bugsaymis/vendor' | tail -40"` (cwd `/Users/junlou/bugsaymis-docker`).
- Dates en-PH style; week = Monday–Friday shown, Monday-keyed (`Y-m-d`).

## Review Focus

1. A student rostered in a pooled Science Core/Elective class sees it; a classmate not rostered does not (and vice versa for another section's student).
2. A review that is `approved` but was approved after Monday (no email) is still visible.
3. A week with `revision_pending_at` set, or status `amended`, shows the schedule with state `pending_update`, never hides it.
4. A requested `week` outside `[earliest reviewed week, current week + 1]`, or not a Monday-parseable date, is refused (404), not silently remapped.
5. A student with no current-year enrollment, or a student whose section has no review row for the week, gets `not_approved` (200), not an error; a parent token gets 403 on the API.

---

### Task 1: Per-student week builder + visibility view (backend core)

**Files:**
- Modify: `app/Services/ClassRecord/WatStudentScheduleService.php` (extract shared per-student logic from `forReview()`; add `forStudent`)
- Create: `app/Services/ClassRecord/StudentWeeklyAssessmentView.php`
- Test: `tests/Feature/ClassRecord/StudentWeeklyAssessmentViewTest.php` (copy the fixture style of `WatStudentScheduleEmailTest.php`: `BuildsClassRecordWorld`, alice/bob/dina students, record + quarter + plotted assessments, approved review)

**Interfaces:**
- Produces: `WatStudentScheduleService::forStudent(WatReview $review, int $studentId): array` → `['days' => [...], 'counts' => ['total','graded','major']]` using the same day/item shape as `forReview()`; always returns five day buckets (empty counts when nothing rostered). `forReview()` output unchanged (email test stays green).
- Produces: `StudentWeeklyAssessmentView::forStudent(int $studentId, ?string $week = null): array` → `['school_year' => ?string, 'section_label' => ?string, 'week' => ['start','end','label'], 'state' => 'approved'|'pending_update'|'not_approved', 'approved_at' => ?string (ISO), 'counts' => [...], 'days' => [...], 'prev' => ?string, 'next' => ?string]`. Throws `Illuminate\Database\Eloquent\ModelNotFoundException` for a refused week (Review Focus 4). Constants: `STATE_APPROVED`, `STATE_PENDING_UPDATE`, `STATE_NOT_APPROVED`.
- Rule: student's section = their `enrolled` `StudentEnrollment` in the `is_current` SchoolYear; review = `WatReview` for (section, school year, `week_start` Monday). Visible when status `approved` or `amended`; state is `pending_update` when `amended` or `revision_pending_at` set. Otherwise `not_approved` with empty `days`/zero counts. `prev`/`next` are adjacent Mondays inside the allowed range (earliest review week for that section & year, or current Monday if none, up to current Monday + 7 days), else null. Default week = this Monday.

- [ ] **Step 1: Write failing tests** in `StudentWeeklyAssessmentViewTest`, one per behaviour: approved week returns alice's items with correct counts and `state=approved`; bob (not rostered) gets zero items; dina (other section) gets `not_approved`; amended and `revision_pending_at` → `pending_update` with items; review in `open`/`coordinator_reviewed` status → `not_approved`; approval dated after Monday still `approved`; week = Monday+14 beyond range → `ModelNotFoundException`; a `forReview()` entry for alice equals `forStudent` output for alice (same builder); payload for alice contains no key named `score`, `max_score`, `compliance`.
- [ ] **Step 2: Run, verify RED** (class/method missing). Expected: FAIL "Class StudentWeeklyAssessmentView not found".
- [ ] **Step 3: Implement** `forStudent` by lifting the per-student filter + `groupByDay` + counts out of `forReview()` into a private `scheduleFor(Collection $items, array $rosterByQuarter, Collection $quarterOf, int $studentId, Carbon $monday)`; `forReview()` and `forStudent()` both call it. Implement the view class per the Interfaces rule.
- [ ] **Step 4: Run `StudentWeeklyAssessmentViewTest` and `WatStudentScheduleEmailTest`.** Expected: both PASS.
- [ ] **Step 5: Commit** the three paths: `feat(wat): per-student approved week builder`.

### Task 2: Student Portal page

**Files:**
- Create: `app/Http/Controllers/StudentPortal/AssessmentController.php`, `resources/js/Pages/StudentPortal/Assessments.vue`
- Modify: `routes/web.php` (inside the `student.portal` group), `resources/js/Layouts/StudentPortalLayout.vue` (nav entry), 
- Test: `tests/Feature/StudentPortal/AssessmentControllerTest.php` (follow `StudentPortal/AdmissionSlipControllerTest.php` session setup)

**Interfaces:**
- Consumes: `StudentWeeklyAssessmentView::forStudent`.
- Produces: route `student-portal.assessments` → `GET /student-portal/assessments?week=YYYY-MM-DD`; Inertia page `StudentPortal/Assessments` with prop `week` = the view payload. Refused week → 404.

- [ ] **Step 1: Write failing tests**: logged-in student gets the Inertia page with only their items; `?week=` of another valid week works; out-of-range week → 404; unauthenticated redirected; payload has no scores.
- [ ] **Step 2: Run, verify RED** (route missing → 404/redirect).
- [ ] **Step 3: Implement** controller (student id as in `AdmissionSlipController::studentId()`), route, nav entry (label "Assessments", `ClipboardDocumentCheckIcon`, in `secondary` unless space in `primary`; check 390px mobile sheet).
- [ ] **Step 4: Build `Assessments.vue` per the approved mockup**: `StudentPortalLayout` + `StudentPageHeader`; week navigator (prev/next via `router.get` with `preserveScroll`, "This week" button, next disabled when `week.next` null); summary strip; green "Approved by the CID Chief · {date}" line when `approved_at`; amber "Update in progress" banner for `pending_update`; per-day cards (time column, 3px left rule Atlas blue or amber for Major, chips Quiz/Major/Graded/Not graded); dashed empty days; Today chip on today's day; `not_approved` empty card. Atlas blue colour classes via arbitrary values (`bg-[#0867DB]`, `text-[#0054B0]`, `bg-[#EAF2FD]`). en-PH dates.
- [ ] **Step 5: Run `AssessmentControllerTest`; build** (`/build` skill) and screenshot the page at desktop and 390px (use `reference_ui_preview_without_login` approach: Vite preview + stub layout; dev login is Google-only, never forge a session). Compare with the mockup.
- [ ] **Step 6: Commit** the five paths: `feat(student-portal): My Assessments page`.

### Task 3: Mobile API endpoint

**Files:**
- Modify: `app/Http/Controllers/StudentAttendance/Api/StudentSelfController.php` (new `weeklyAssessments(Request $request)`), `routes/api.php` (inside the `student.only` group, next to `assessments`)
- Test: `tests/Feature/StudentAttendance/StudentWeeklyAssessmentsApiTest.php` (follow `AdmissionSlipApiTest.php` auth fixtures)

**Interfaces:**
- Produces: `GET /api/mobile/student/weekly-assessments?week=YYYY-MM-DD` → JSON = view payload; route name `student.weekly-assessments`; 404 `{message}` for a refused week; existing `assessments` untouched.

- [ ] **Step 1: Write failing tests**: student token gets own week; another student's items never appear; out-of-range week 404; parent token 403 (blocked by `student.only`); old `/assessments` still returns its original shape.
- [ ] **Step 2: Run, verify RED.**
- [ ] **Step 3: Implement** (`resolveStudentId`, call the view, map `ModelNotFoundException` → 404).
- [ ] **Step 4: Run test file, then the existing student API tests for `assessments`.** Expected: PASS.
- [ ] **Step 5: Commit** three paths: `feat(api): student weekly-assessments endpoint`.

### Task 4: Push on approval + email button

**Files:**
- Modify: `app/Jobs/NotifyWatApprovedStudentsJob.php`, `app/Mail/ClassRecord/WatStudentScheduleMail.php`, `resources/views/emails/wat-student-schedule.blade.php`
- Test: extend `tests/Feature/ClassRecord/WatStudentScheduleEmailTest.php`

**Interfaces:**
- Consumes: `App\Services\StudentAttendance\StudentPushService::send(int $studentId, string $title, string $body, array $data)` (already used by `NotifyWatScheduleChangedStudentsJob`).
- Produces: `WatStudentScheduleMail` gains last constructor arg `public readonly ?string $portalUrl = null`; push payload `['type' => 'wat_week_approved', 'wat_review_id' => $review->id, 'week' => <Monday Y-m-d>]`, title "Your assessments are ready", body "{n} assessments scheduled for {weekRange}." Same recipients and same send window as the email; push is sent even for students with no email address; a push failure is logged and never stops the loop.

- [ ] **Step 1: Write failing tests**: push called once per student with assessments (fake `StudentPushService`) with the payload above; student without email still gets push, no mail; push exception does not stop other students; email body contains the `student-portal.assessments` URL for that week; revision_no > 0 and outside-window cases send nothing (existing behaviour).
- [ ] **Step 2: Run, verify RED.**
- [ ] **Step 3: Implement**: inject `StudentPushService` in `handle()`, restructure the per-student loop so push runs regardless of the email `continue`; pass `portalUrl: route('student-portal.assessments', ['week' => Monday])`; add an "Open in Student Portal" button to the blade using the layout's existing button style.
- [ ] **Step 4: Run the whole `WatStudentScheduleEmailTest`; then render the mail once (headless screenshot) to check the button.** Expected: PASS.
- [ ] **Step 5: Commit** four paths: `feat(wat): push + portal link when a week is approved`.

### Task 5: AtlasGo screen (separate repo/branch)

**Files (all under `/Users/junlou/bugsaymis-mobile`, worktree off `feat/premium-redesign-v2`):**
- Create: `lib/src/features/student/student_week_provider.dart`, `test/features/student/student_week_provider_test.dart`, `test/features/student/student_assessments_screen_test.dart`
- Modify: `lib/src/features/student/student_assessments_screen.dart` (rebuild), Home "This week" tile target if it does not already open the screen, `pubspec.yaml`/`AppConstants` only if the release process bumps (do not bump here)

**Interfaces:**
- Consumes: `GET /api/mobile/student/weekly-assessments`, `cachedGet(ref, ...)`, `snapshotKey`, `StaleBannerFor`, `staleSinceProvider`, `context.palette`, `ListGroup`/`StatusDot`/`SegmentedSwitch`-style widgets from the redesign.
- Produces: `StudentWeek` model (`fromJson`) with `schoolYear, sectionLabel, weekStart, weekEnd, weekLabel, state (enum approved|pendingUpdate|notApproved), approvedAt, counts, days (List<WeekDay{date,label,items}>), prev, next`; `studentWeekProvider = FutureProvider.autoDispose.family<StudentWeek, String?>` keyed by week Monday (null = this week); offline snapshot key name `weekly-assessments/<week|current>`.

- [ ] **Step 1: Write failing tests**: model parses all three states and unknown fields; provider requests `?week=` when given; offline error serves the cached copy and marks stale; screen shows summary strip, day chips with dots only for days with items, Major/Graded tags, "Update in progress" banner for pendingUpdate, empty state for notApproved, prev/next buttons call the provider with `prev`/`next` and next is disabled when null, selecting a day chip scrolls/selects that day; 200% text scale does not overflow; every tappable control has a semantics tap action (follow `test/accessibility/semantic_tap_test.dart`).
- [ ] **Step 2: Run, verify RED** (`flutter test <files>`).
- [ ] **Step 3: Implement** provider/model, then the screen per the approved mockup (light + dark via palette; 44dp week buttons and day chips; one blue accent; offline `StaleBannerFor`).
- [ ] **Step 4: Run new tests, `flutter analyze`, the guard test `no_hardcoded_colors_test`, then the full suite.** Expected: all PASS; restore `GeneratedPluginRegistrant.swift` before committing.
- [ ] **Step 5: Commit** by path on `feat/student-weekly-assessments`. Do not build, tag, or upload. Push-notification tap routing to this screen: add only if the app already routes other `type` pushes (follow `wat_schedule_changed` handling); otherwise leave and report.

### Task 6: Whole-branch verification (no code)

- [ ] Run the new/changed portal tests together once (`StudentWeeklyAssessmentViewTest`, `AssessmentControllerTest`, `StudentWeeklyAssessmentsApiTest`, `WatStudentScheduleEmailTest`, `WatScheduleChangedNoticeTest`), then the `ClassRecord` suite in batches.
- [ ] Final whole-branch review (most capable reviewer) with this plan's Review Focus.
- [ ] Report what is NOT verified on a device/browser (real portal click-test at 390px, real push receipt, AtlasGo on a device), then use finishing-a-development-branch. No deploy until told; mobile ships with the next store release; portal/API/push can go first.
