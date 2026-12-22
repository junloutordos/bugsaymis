# IPCR Rating Chain, Phase 2 (Row Raters) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each IPCR row is rated by its own rater from the chain, with N/A support, a completeness gate and locking, switched off until HR turns it on.

**Architecture:** A record is stamped `rating_rules_version = 2` when it is submitted for rating while the switch is on; every new behaviour keys off that stamp, so version 1 records behave exactly as today. Raters are stored on the item rows at submission. A new rating workspace, open to any employee who has rows to rate, replaces the Division Chief table rating for version 2 records.

**Tech Stack:** Laravel 12, PHP 8.4, Inertia 2, Vue 3, Tailwind 3, MySQL 8.

**Spec:** `docs/superpowers/specs/2026-12-22-ipcr-rating-chain-design.md`

## Global Constraints

- Version 1 records: no change to routes, formulas, screens or printed PDF.
- The switch `ipcr.row_raters_enabled` defaults to **false**. Turning it on changes only records submitted afterwards.
- N/A is skipped, never counted as zero.
- An assigned rater's score is final; the primary supervisor cannot overwrite it. Nobody rates their own row.
- Migrations additive, safe to run twice. No new packages.
- UI: white cards, navy text, one blue for actions, no gradients; works at 390px and in night mode.
- Permission for chain settings: `ipcr.v2.rating-chain.manage`. Workspace routes use `ipcr.v2.view` plus a per-row check (`rater_id` is the user).
- Commit after each task on `devoct2026`, staging files by name. No merge or push without being asked.

## Review Focus

1. A version 1 record submitted before the switch was on: rated, submitted and signed exactly as before.
2. A rater who holds no `ipcr.v2.approve` permission (a coordinator): can rate their rows, and only theirs.
3. A row with no resolvable rater: visible on the record and in health, blocks the PMT gate, never silently skipped.
4. The student-evaluation row when the result has not arrived: stays open (pending), not N/A.
5. A ratee who is the Division Chief: cannot confirm their own N/A; the Campus Director does.

---

### Task 0: The OPCR follows the IPCR's own period (approved addition)

**Files:** `app/Services/IPCRV2/StrategicFunctionService.php` and its callers; test `OpcrPeriodTest.php`.

**Interfaces:** `ratingFiscalYear(?IPCRRatingPeriod $period = null)`, `currentIndicators(?IPCRRatingPeriod $period = null)`, `IpcrV2RatingService::currentOpcrRating(?IPCRRatingPeriod $period = null)`. A record reads the OPCR of the year before **its** period. Applies to all records (bug fix); signed records keep their stored rating.

- [ ] Failing tests: with the current period in 2027, a 2026 record signs with the FY 2025 OPCR and shows FY 2025 indicators.
- [ ] Implement; run `tests/Feature/IPCRV2`; commit `fix(ipcr): read the OPCR for the IPCR's own period`.

### Task 1: Data, settings and the switch

**Files:** Create `database/migrations/2026_12_23_100000_add_row_rating_columns_to_ipcr_v2.php`, `app/Services/IPCRV2/Rating/RowRatingSettings.php`; modify `config/system-settings.php`, `IpcrV2CoreItem.php`, `IpcrV2SupportItem.php`, `IpcrV2Record.php`, `IpcrV2GenerationService.php`; test `tests/Feature/IPCRV2/Rating/RowRatingSchemaTest.php`.

**Interfaces (produces):**
- Item columns (both tables, all nullable): `work_distribution_plan_id`, `rater_id`, `rater_reason`, `rated_by_id`, `rated_at`, `plan_na_columns` (json), `na_columns` (json), `na_columns_by_id`, `na_reason`, `na_requested_by`, `na_confirmed_by`, `na_confirmed_at`.
- Record column `rating_rules_version` unsigned tiny int, default 1.
- Settings, group `ipcr` (own control, not on the admin settings tabs): `ipcr.row_raters_enabled` false, `ipcr.require_all_rows_rated` true, `ipcr.allow_not_applicable` true, `ipcr.rating_reminder_days` 3.
- `RowRatingSettings::{enabled(), requireAllRows(), allowNa(), reminderDays()}`.

- [ ] Failing tests: `test_new_records_are_version_1`, `test_generation_stores_the_work_plan_on_each_item`, `test_the_switch_is_off_by_default`, `test_the_migration_can_be_run_again`.
- [ ] Implement; run; commit `feat(ipcr): row rating columns and switch`.

### Task 2: Columns, row averages and row state

**Files:** Create `app/Services/IPCRV2/Rating/RowScoring.php`; modify `IpcrV2CoreItem.php` (accessors), `EmployeeIpcrV2Controller.php` (self average); test `RowScoringTest.php`.

**Interfaces (produces):**
- `RowScoring::columns(Model $item): array` — `['quality','efficiency','timeliness']`, or the rubric `['student_feedback','supervisor_feedback','im_development','timeliness']` for a core row with no success indicator.
- `RowScoring::applicable(Model $item): array` — columns minus `plan_na_columns` (read live from the plan while null) and `na_columns`.
- `RowScoring::average(Model $item, string $prefix = ''): ?float` — `''` rater, `'self_'` employee; null until every applicable column has a score. Rubric weights 30/20/20/30 shared out in proportion.
- `RowScoring::state(Model $item): 'rated'|'not_applicable'|'na_pending'|'open'`.

- [ ] Failing tests with exact values: E off, Q=5 T=4 → 4.50; rubric without `im_development`, scores 5,4,3 (student, supervisor, timeliness) → `(5*30+4*20+3*30)/80` = 4.00; a missing applicable score → null; student-evaluation row without a result → `open`; self average ignores N/A columns.
- [ ] Implement; run; commit `feat(ipcr): row scoring with not-applicable columns`.

### Task 3: Fix raters when submitting for rating

**Files:** Create `app/Services/IPCRV2/Rating/ItemRowSource.php`, `RaterAssignment.php`; modify `EmployeeIpcrV2Controller::submitForRating`, `updateCoreItem`, `updateSupportItem`; test `RaterAssignmentTest.php`.

**Interfaces:**
- Consumes: `RaterResolver::resolve()`, `RowSource`.
- `ItemRowSource::for(Model $item): RowSource` — from the employee function's sync key (load assignment → teaching / research / designation; committee seat → chair or member; personnel plan) with `work_distribution_plan_id` (older rows: matched by success indicator among the function's plans); otherwise `other`.
- `RaterAssignment::assign(IpcrV2Record $record): void` — when enabled: sets version 2, `rater_id`, `rater_reason`, `plan_na_columns`. A row already holding a rater keeps it.

- [ ] Failing tests: raters stored per the chain (ALP adviser row → ALP Coordinator; committee chair row → Campus Director); switch off → version 1 and no raters; a later rule change does not move a stored rater; after submission a version 2 employee cannot edit accomplishment, link or self-rating (403); a version 1 employee still can.
- [ ] Implement (assignment inside the submit transaction); run; commit `feat(ipcr): fix row raters at submission`.

### Task 4: Rating, N/A and access limits

**Files:** Create `app/Services/IPCRV2/Rating/RowRatingService.php`, `app/Http/Controllers/IPCRV2/RowRatingController.php`; modify `routes/ipcr-v2.php`, `DivisionChiefIpcrV2Controller.php` (rate actions), `CommitteeIpcrRatingService::rate`, `AuditLogPresenter.php`; test `RowRatingControllerTest.php`.

**Interfaces (produces):**
- `RowRatingService::{rate($user,$item,array $scores,array $naColumns,?string $remarks), requestNa($user,$item,string $reason), withdrawNa($user,$item), confirmNa($user,$item)}`.
- Routes (`{type}` is `core|support`): `ipcr-v2.rating.index` GET `/ipcr-v2/rating`; `.show` GET `/ipcr-v2/rating/{record}`; `.rate` PUT `/ipcr-v2/rating/rows/{type}/{item}`; `.na` POST and `.na.withdraw` DELETE `.../na`; `.na.confirm` POST `.../na/confirm`.
- Confirmer: the ratee's Division Chief or the Campus Director, never the ratee.

- [ ] Failing tests: a coordinator rates their row (no approve permission); another rater, the ratee and the primary supervisor get 403 on it; unticking every column is rejected; student-evaluation row accepts only E and T; N/A needs a reason and confirmation; the Division Chief cannot confirm their own; `allow_not_applicable` off → refused; the old Division Chief rate routes and the committee chair screen refuse a version 2 row that is not the user's (version 1 unchanged); rating is refused outside `Submitted for Rating`; every action is audited.
- [ ] Implement; run; commit `feat(ipcr): rate rows as the assigned rater`.

### Task 5: Completeness gate and final rating

**Files:** Modify `IpcrV2WorkflowService::transition` and `finalize`, `IpcrV2RatingService.php`, `IpcrV2SummaryService.php`; test `RowRatingGateTest.php`, `FinalRatingNaTest.php`.

**Interfaces:** `RowRatingService::openRows(IpcrV2Record): Collection`. The gate sits in `transition()` for moves to `Rated` and `Submitted to PMT`, so Division Chief, HR and batch submit all pass through it.

- [ ] Failing tests: submit refused while a row is `open`, `na_pending` or has no rater, naming the count; allowed when `require_all_rows_rated` is off; an all-N/A core part shares its weight (strategic 30/core 50/support 20 with strategic 4, support 5 → `(4*30+5*20)/50` = 4.40); no assigned support rows treated the same; every part N/A → signing refused; missing OPCR rating with a strategic weight → signing refused; version 1 numbers unchanged (existing tests stay green).
- [ ] Implement; run `tests/Feature/IPCRV2`; commit `feat(ipcr): completeness gate and not-applicable weighting`.

### Task 6: Rating workspace

**Files:** Create `resources/js/Pages/IPCRV2/Rating/{Index,Show}.vue`, `Components/IPCRV2/Rating/{RatingRow,ScoreButtons,NaDialog}.vue`, `resources/js/Utils/rowRating.js`, `tests/js/rowRating.test.mjs`; modify `RowRatingController` (props), `navigation.js` (“Rows to Rate”, shown to anyone with `ipcr.v2.view`).

- Index: one line per ratee with open / total. Show: progress, group by target or person, 1–5 by click or keys 1–5, accomplishment and evidence beside each row, per-column N/A tick, whole-row N/A with reason, save per row, and why this person is the rater.
- Group by target lists the same target across ratees.

- [ ] Failing JS tests: `groupRows(rows, 'target'|'person')`, `progress(rows) -> {done,total}`, `previewAverage(row)` matching Task 2’s values.
- [ ] Failing PHP test: the show page sends only the viewer’s rows.
- [ ] Implement; `npm run test:js`, `npm run build`; screenshots at 1280px, 390px, night mode; commit `feat(ipcr): rating workspace`.

### Task 7: Record screens, PDF and committee screen

**Files:** Create `Components/IPCRV2/RowRaterPanel.vue` (“Who rates this IPCR”: rater, reason, status, N/A confirm button); modify the items tables, the six IPCR show pages’ props, `resources/views/ipcr-v2/pdf.blade.php`, `Committees/{Show,MyCommittees}.vue`, the Rating Chain page (a “Row raters” card with the four settings).

- [ ] Failing tests: a version 2 record page lists raters and states; the PDF shows `N/A` for an off column; only chain managers can change the settings, and changing them is audited.
- [ ] Implement; build; screenshots; commit `feat(ipcr): show raters and N/A on the record`.

### Task 8: Notices

**Files:** Create `app/Mail/IpcrV2RowsToRateMail.php` and view; modify `RaterAssignment`, `RowRatingService`; test `RowRatingNoticeTest.php`.

- [ ] Failing tests: each rater gets one notice per record however many rows; the Division Chief is told once when the last row resolves, and again only if a row is reopened and resolved; no notice for version 1.
- [ ] Implement; run `tests/Feature/IPCRV2`, `npm run test:js`, `npm run build`; commit `feat(ipcr): rater notices`.

### Finish

One fresh reviewer over the whole phase, one fix pass, full PHP suite, then report.
