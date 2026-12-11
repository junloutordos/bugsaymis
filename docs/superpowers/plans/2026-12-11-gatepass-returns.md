# Gate Pass Returns Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR can report, remind about and act on unreturned gate passes, and a DTR covering one is not printed.

**Architecture:** "Unreturned" is derived live from the `gatepass` table by one service, which every caller (report,
reminders, print block, banners) uses. Small additive columns/tables hold HR resolutions, reminder history and
print releases; switches live in `SystemSetting`.

**Tech Stack:** Laravel 12, Inertia 2, Vue 3 `<script setup>`, Tailwind 3, Maatwebsite Excel, mPDF 8.

**Spec:** `docs/superpowers/specs/2026-12-11-gatepass-returns-design.md`

## Global Constraints
- Work in `.claude/worktrees/gprtn` (branch `feat/gatepass-returns`). Do not merge, push or deploy. Commit only if the user asks; stage by path.
- Migrations are additive only (blue-green).
- Permission `hr.gatepass.returns.manage`; setting keys `gatepass_returns.{block_enabled,tracking_from,grace_days,auto_reminders,month_end_summary}` with defaults `false, null, 3, false, false`.
- Deduction cut-over date: `2026-11-25` (for `Approved` passes and for the applied-time-in fallback).
- Actual time in is optional; effective time in = actual, else applied `gatepass_timein`. Never write the fallback into `actual_timein`.
- Plain JS, App* components, en-PH dates, 390px usable; PDFs without purple/indigo; mPDF `tempDir` = `sys_get_temp_dir()`.
- Tests use `Mail::fake()` (dev mail is real). One phpunit at a time:
  `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis/.claude/worktrees/gprtn && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_gprtn php -d memory_limit=2G vendor/bin/phpunit <path>"`
  (create the DB once; symlink `vendor`, copy `.env` into the worktree).

## Review Focus
- Legacy `gatepass_date` that does not parse: skipped, never a 500.
- Employee with no or blank `badge_id`: no passes, DTR prints.
- COS print by date range spanning two months: blocks only for passes inside the range.
- Block switched on with no tracking date: nothing is blocked.
- Batch print where every selected employee is held: renders the held list, no blank print dialog.

---

### Task 1: Deduct `Approved` passes, with optional actual time in

**Files:** Modify `app/Models/GatePass.php`, `app/Services/HR/DTRService.php`, `app/Http/Controllers/HumanResource/GatePassController.php` (`finalizeCancellation`, `update`), `app/Http/Controllers/HR/DtrRecordController.php` (`loadGatepassByDate`), `app/Services/HR/HazardOverviewService.php` (missing-time count), `resources/js/Pages/HumanResource/GatePass/Index.vue` (actual time modal and list), `tests/Feature/HR/GatePassHrCheckTest.php`; Create `app/Console/Commands/RecomputeGatepassDeductions.php`; Test `tests/Feature/HR/GatePassDeductionStatusTest.php`

**Interfaces — Produces:** `GatePass::FINAL_STATUSES = ['Approved','OCD Approved']`, `GatePass::APPROVED_DEDUCTS_FROM = '2026-11-25'`, `GatePass::deductsFromDtr(string $status, string $date): bool`, `GatePass::effectiveTimeIn(object $pass, string $date): ?string` (actual, else applied when `$date >= APPROVED_DEDUCTS_FROM`, else null).

- [ ] Failing tests: `Approved` pass dated 2026-11-26 with 14:30–16:00 gives `gatepass_deduction_minutes === 90` (every pass in these status tests is `Personal`); same pass dated 2026-11-24 gives 0; `OCD Approved` dated 2026-07-01 still gives 90; cancelling an `Approved` pass resets the day to 0; `gatepassPassesForBadges` includes the 11-26 pass; an 11-26 `Personal` pass with out 14:30, blank actual in, applied in 16:00 gives 90 and `actual_timein` stays blank; an 11-24 `OCD Approved` one like it gives 0; applied in blank or earlier than actual out gives 0; checklist `consumed_minutes` is 90 for the fallback case.
- [ ] Failing tests for undertime and double counting, all dated 2026-11-26, official 07:30–16:30, lunch 12:00–13:00: (a) punches 07:30 / 15:00, `Personal` out 15:00, blank in, applied 16:30 → hours 6.5, undertime 90, `gatepass_deduction_minutes` 0; (b) punches 07:30 / 16:30, `Personal` 09:00–10:00 → hours 7.0, undertime 60; (c) same as (b) but `Official Business` or `Official Time` → hours 8.0, undertime 0, `gatepass_deduction_minutes` 0, while `inCampusBreakdown` for that day still gives 420 minutes; (d) time-in punch only, `Personal` out 15:00, applied 16:30 → undertime includes 90 and hours do not go below the punch-based figure minus overlap; (e) an `OCD Approved` `Personal` pass dated 2026-07-01 computes exactly as before.
- [ ] Implement in `DTRService`: for passes on or after the cut-over, hours deduction = pass ∩ punched presence (extract the presence ranges `inCampusBreakdown` already builds into a shared private method); undertime = pass minutes (official window, minus lunch) for `personal`/`undertime` types, less any part after the last departure punch when punch-based undertime already covers it. Apply in both `generate()` and `recompute()`.
- [ ] In `GatePassHrCheckTest`, replace `test_only_the_departure_time_does_not_mark_it_checked_yet` with: recording only the time out stamps `hr_checked_by`/`hr_checked_at` and calls `applyGatepassToDate` once.
- [ ] Run; expect the 11-26 and cancellation cases to fail.
- [ ] Implement: both queries use `whereIn('status', GatePass::FINAL_STATUSES)`; `groupGatepassRows` drops rows where `deductsFromDtr` is false; cancellation recomputes when the old status was final; `update` stamps the HR check and recomputes on time out alone; the modal marks Actual Time In "optional" and shows the applied time that will count.
- [ ] Command `gatepass:recompute-deductions {--apply}`: for each deductible pass dated >= cut-over with an actual time out, recompute the unlocked DTR day inside a transaction (rolled back without `--apply`); print user, date, before → after for late, undertime, hours; list locked days separately. Test: dry run changes nothing, `--apply` changes, locked day untouched.
- [ ] Run the new tests plus `tests/Feature/HR/DtrPennedReviewAndHazardReportTest.php`; expect pass.

### Task 2: Schema, permission and the returns service

**Files:** Create migrations `2026_12_11_200000_add_return_resolution_to_gatepass_table.php`, `2026_12_11_200100_create_gatepass_return_tables.php`, `2026_12_11_200200_seed_gatepass_returns_permission.php`; Create `app/Models/HR/{GatePassReturnReminder,DtrPrintRelease}.php`, `app/Services/HR/GatePassReturnService.php`, `app/Services/HR/GatePassReturnSettings.php`; Modify `app/Models/GatePass.php`; Test `tests/Feature/HR/GatePassReturnServiceTest.php`

**Schema:** `gatepass` + nullable `return_resolution` (string 20: `not_used`|`waived`), `return_resolution_reason`, `return_resolved_by`, `return_resolved_at`. `gatepass_return_reminders`: `user_id`, `sent_by` nullable, `kind` (`manual`|`auto`|`blocked_print`), `gatepass_ids` json, `sent_on` date, timestamps. `dtr_print_releases`: `user_id`, `gatepass_ids` json, `reason`, `released_by`, timestamps.

**Interfaces — Produces:**
- `GatePassReturnSettings::all(): array` / `save(array $values, int $userId): void`
- `GatePassReturnService::isReturned(object $pass): bool`
- `::outstanding(string $from, string $to, ?array $userIds = null, ?Carbon $asOf = null): Collection` of `['gatepass_id','user_id','controlno','date','type','destination','working_days','overdue' => bool]`
- `::blockingFor(User $user, string $from, string $to): Collection` (same shape)
- `::report(array $filters): array{employees: Collection, stats: array{passes:int,employees:int,over_seven:int,return_rate:?float}}` with filters `from,to,category,division_id,search`; category map identical to `DtrRecordController::printBatch` plus `all`.

- [ ] Failing tests, one each: only final statuses count; blank time out → listed; time out only → returned, whatever the type; `not_used`/`waived` excluded; pass today excluded; grace 3 with a weekend and a holiday in between (`overdue` false on day 3, true on day 4); pending cancellation still counted; unparsable date skipped; blank badge yields none; `blockingFor` empty when switch off, when `tracking_from` null, for passes before it, for released pass ids, and still returns a pass created after a release; category and division filters; stats numbers for a fixture of 3 returned + 1 unreturned (`return_rate === 75.0`).
- [ ] Run; expect failure (class missing).
- [ ] Implement. Query rows once, parse dates in PHP (the column is a string), match users by `CAST(badge_id AS CHAR)`, one `HolidayCalendar::forRange` per category, counting only holidays where `excusesWork()`.
- [ ] Seed permission to Administrator and every role holding `hr.gatepass.cancel.force`.
- [ ] Run; expect pass.

### Task 3: Returns page and HR actions

**Files:** Create `app/Http/Controllers/HR/GatePassReturnController.php`, `resources/js/Pages/HumanResource/GatePass/Returns.vue`, `resources/js/Components/GatePass/{ReturnStatTiles,ReturnEmployeeRow,ReturnSettingsPanel}.vue`; Modify `routes/web.php`, `resources/js/Layouts/navigation.js`, `GatePassController::update`, `GatePass/Index.vue` (header button); Test `tests/Feature/HR/GatePassReturnPageTest.php`

**Interfaces — Produces routes** (all `permission:hr.gatepass.returns.manage`, declared before `/hr/gatepass/{id}` routes): `gatepass.returns.index` GET `/hr/gatepass/returns`; `.resolve` POST `/{id}/resolve` {resolution, reason}; `.unresolve` DELETE `/{id}/resolve`; `.settings` PUT `/settings`.

- [ ] Failing tests: 403 without permission; default range is last month; props carry `report`, `filters`, `settings`; `waived` without reason → 422; resolving own pass → 403; undo clears all four columns; holder of the new permission can record times via `gatepass.update` and not on their own pass; saving `block_enabled` true without `tracking_from` → 422.
- [ ] Run; expect failure. Implement controller, update() changes, page and components. Recording times reuses `gatepass.update` with `Accept: application/json`.
- [ ] Run tests; run `npm run build`; expect both clean.

### Task 4: Reminders and exports

**Files:** Create `app/Services/HR/GatePassReturnReminderService.php`, `app/Mail/GatePassReturnReminderMail.php`, `resources/views/emails/gatepass_return_reminder.blade.php`, `app/Console/Commands/SendGatePassReturnReminders.php`, `app/Exports/GatePassReturnsExport.php`, `app/Services/HR/GatePassReturnPdfService.php`, `resources/views/hr/gatepass_returns_pdf.blade.php`; Modify the controller, page, `routes/web.php`, `routes/console.php`; Test `tests/Feature/HR/GatePassReturnReminderTest.php`

**Interfaces — Produces:** `GatePassReturnReminderService::send(array $userIds, string $from, string $to, ?int $sentBy, string $kind): array{sent:int,skipped:int}`; routes `.remind` POST, `.export` GET `/export/{format}` (`xlsx`|`pdf`); command `gatepass:return-reminders` scheduled `dailyAt('07:15')->withoutOverlapping()`.

- [ ] Failing tests: one queued mail per employee listing every pass; second send same day → skipped 1; user without email still gets the bell; only overdue passes are included; command does nothing when `auto_reminders` is false or `tracking_from` null; sends again only when the last reminder is >= 3 days old; month-end summary goes on the 1st only, to role holders of the permission; export honours filters and returns the right content type.
- [ ] Run; expect failure. Implement (mail extends `emails.layouts.base`; bell via `NotificationService::notifyUser($user, 'Gate Pass', ...)`). Page: preview modal listing recipients and pass counts before sending; "Last reminded" column.
- [ ] Run; expect pass.

### Task 5: DTR print block and employee warnings

**Files:** Modify `app/Http/Controllers/HR/DtrRecordController.php` (`printCsc`, `printChecklist`, `printBatch`, `myDtrChecklist`, `myDtr`), `GatePassController::index`, `HR/DTR/PrintBatch.vue`, `HR/DTR/My.vue`, `GatePass/Index.vue`, `Returns.vue`; Create `resources/js/Pages/HR/DTR/PrintBlocked.vue`, `resources/js/Components/GatePass/UnreturnedBanner.vue`; Test `tests/Feature/HR/DtrPrintBlockTest.php`

**Interfaces — Consumes:** `blockingFor`, `outstanding`. **Produces:** route `gatepass.returns.release` POST `/release` {user_id, reason}; page prop `unreturned` (own overdue passes) on My DTR and Gate Pass; `PrintBatch` prop `held` = list of `['user_id','name','passes']`.

- [ ] Failing tests: each of the four print endpoints renders `HR/DTR/PrintBlocked` with no `records` prop when blocked, and the normal page when the switch is off; a pass in another month does not block; COS date range excluding the pass prints; batch omits held employees and lists them; all held → empty `employees`, filled `held`; Administrator is blocked too; release needs a reason, is refused on own DTR, and then prints; blocked attempt notifies the employee once per day.
- [ ] Run; expect failure. Implement one private helper in the controller that returns the blocked response or null; `PrintBatch.vue` skips `window.print()` when `employees` is empty and shows `held` in a `print:hidden` panel.
- [ ] Run tests, then `tests/Feature/HR` as a whole; compare any failure against a clean `main` worktree. `npm run build`.

### Task 6: Verification

- [ ] Screenshot Returns, DTR held and the banner at 1440px and 390px with fictional data (Vite preview + stub layout recipe). Fix what is broken.
- [ ] Review the whole diff against the spec.
- [ ] Report: what is verified, what is not, and the production steps still needing a separate go-ahead (deploy, permission check, recompute command dry run then apply, HR sets tracking date then turns the block on).
