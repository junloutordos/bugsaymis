# Hazard Pay Advance Computation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (chosen: native). Steps use checkbox syntax.

**Goal:** An advance Hazard Pay computation (actual DTR to a cut-off, projection after it), kept separate from the actual one.

**Architecture:** `HazardReportService::generate()` takes an optional cut-off; non-null means advance basis. A new `HazardDayCalendar` supplies the days that have no usable DTR record. `hazard_period_reviews` gets a `basis`, so each basis has its own statements, sign-offs and snapshot.

**Tech Stack:** Laravel 12, Inertia 2 / Vue 3, mPDF, Maatwebsite Excel, PHPUnit on `bugsaymis_test`.

**Spec:** `docs/superpowers/specs/2026-12-14-hazard-advance-computation-design.md`

## Global Constraints
- Basis values: `actual` (default), `advance`. Cut-off defaults to yesterday, clamped to [period_from - 1, period_to].
- Never write to `dtr_records`.
- Migration must run safely beside the deployed code.
- No peso amounts.
- New screens verified at 390px.
- No commits, pushes or deploys until asked.

## Review Focus
- Approved leave on a date with no DTR record shows in both bases, never twice.
- Today's half-finished DTR (time-in only) is projected, not scored 0.
- Holiday, weekend, and calendar-day leave over a weekend add no working day.
- An endorsed advance is unchanged after DTR regeneration and actual endorsement.
- An existing period URL without `basis` behaves exactly as before.

---

### Task 1: Day rules

**Files:** Create `app/Services/HR/HazardDayCalendar.php`; modify `app/Services/HR/HazardReportService.php`; test `tests/Feature/HR/HazardAdvanceComputationTest.php`.

**Interfaces (produces):**
- `HazardReportService::generate(string $from, string $to, bool $withDaily = false, ?string $cutOff = null): array`
- `HazardReportService::dailyBreakdown(User $user, string $from, string $to, ?string $cutOff = null): array`
- `HazardReportService::defaultCutOff(string $from, string $to): string`
- Row keys added: `projected_days`, `missing_dtr_days`, `basis`, `cut_off`. Daily `kind` adds `projected`, `missing`.
- `HazardDayCalendar::load(Collection $users, string $from, string $to)` then `isWorkingDay(User, string): bool`, `absenceLabel(User, string): ?array{kind: string, label: string}` (approved leave, full study leave, OCD-approved travel request).

- [ ] Tests (period 2026-12-01..31, cut-off 2026-12-11, holidays Dec 8/24/25/30/31 seeded):
  - actual basis: future approved leave appears in `remarks` and `working_days`; no record needed.
  - advance basis: 18 working days; all-present employee with leave Dec 21–23 has `projected_days` 9, exposure = actual + 9; a partial record dated after the cut-off is projected 1.
  - working day <= cut-off without record: credit 0, counted in `missing_dtr_days`.
  - OCD-approved travel request and full study leave after the cut-off: credit 0.
- [ ] Run, expect failures. Implement. Rule order: record on/before cut-off (today's rules) → non-working day (skip) → absence → `missing` if <= cut-off → `projected`. Run, expect pass; also run `HazardReportRosterFilterTest`, `HazardModuleTest`.

### Task 2: Basis on the review

**Files:** Create `database/migrations/2026_12_14_100000_add_basis_to_hazard_period_reviews.php`; modify `HazardPeriodReview`, `HazardReviewService`, `HazardStatementService`, `HazardOverviewService`, `HazardController`, `HazardFeedbackController`, `MyHazardController`, `HazardStatementMail`, `emails/hazard_statement.blade.php`.

**Interfaces (produces):**
- Columns `basis string(10) default 'actual'`, `cut_off_date date null`; unique `(period_from, period_to, basis)` replaces `(period_from, period_to)`.
- `HazardPeriodReview::forPeriod(string $from, string $to, string $basis = 'actual')` (query builder).
- `HazardReviewService::{find,isPeriodFrozen,sections,signatories}(..., string $basis = 'actual')`; `sections($from, $to, $withDaily, $basis, $cutOff)`; `submit(User $by, $from, $to, $basis, ?$cutOff)`; `cutOffFor($from, $to, $basis, ?$requested): ?string` (stored wins once frozen or statements exist).
- `HazardStatementService::publish(User $by, $from, $to, ?Carbon $deadline, $basis, ?$cutOff)`.
- Request inputs everywhere: `basis`, `cut_off`.

- [ ] Tests: an advance and an actual review coexist for December; endorsed advance snapshot unchanged after DTR edits and actual submit; statements publish for both; no `basis` in the URL gives actual; note edit allowed on actual while advance is endorsed.
- [ ] Run, fail, implement, pass; rerun all `tests/Feature/HR/Hazard*` and `MyHazard*`.

### Task 3: Differences and warnings

**Files:** Create `app/Services/HR/HazardAdvanceComparison.php`; modify `HazardOverviewService`, `HazardController`.

**Interfaces (produces):** `HazardAdvanceComparison::differences(string $from, string $to, array $actualSections): ?array` — null without an endorsed advance, else rows `{user_id, name, advance_days, actual_days, advance_rate, actual_rate}` where days or rate differ or the person is in only one.

- [ ] Tests: one absent day after cut-off yields one row; no endorsed advance yields null; advance overview lists pending leaves (`leave_pending`), `missing_dtr`, and leaves approved or cancelled after `snapshot_at` (`leave_changed`).
- [ ] Run, fail, implement, pass.

### Task 4: Screens, PDF, Excel

**Files:** `Hazard/Partials/HazardShell.vue` (Actual/Advance switch on period tabs), `Report.vue` (cut-off input, actual/projected split, differences panel), `Overview.vue`, `Review.vue`, `Feedback.vue`, `MyStatement.vue`, `Partials/DayHeatStrip.vue` (projected and missing tones), `hazard-report-pdf.blade.php`, `app/Exports/HazardReport*.php`.

- [ ] Test: advance PDF view contains "Advance Computation" and the cut-off date; Excel advance sheet has "Actual Days" and "Projected Days" headings.
- [ ] Implement; `npm run build` succeeds; screenshot Report at desktop and 390px with the preview harness.

### Task 5: Verify
- [ ] All hazard tests, `HelpCenterTest`, `php -l` on changed files, build. Update the Help Center hazard article if one exists. Fresh review of the diff.
