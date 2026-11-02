# Payroll Workbench — Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the accountant's monthly Excel payroll sheet with a live, rule-computing Payroll Workbench for Plantilla employees (periods, salary basis, component catalogue, computed grid, flags, overrides).

**Architecture:** New additive tables hold periods, per-employee lines and per-component amounts (each amount tagged with its origin: auto/feed/ledger/manual/override). Pure rule functions (`PayrollRules`) feed a `PayrollComputeService` that reads Salary Basis, the posted HR Lates & Undertime deduction for the previous month, and leave-without-pay days, and never overwrites manual/override cells. Inertia pages (home, grid with row drawer, Salary Basis admin) sit under the existing `payroll.*` routes; the old cashier-upload track and `payroll_items` are untouched.

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL 8, Vue 3 `<script setup>` (plain JS) + Inertia 2 + Tailwind 3, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-02-payroll-workbench-design.md` (Phases 2 and 3 — Loans ledger, certification/PIN signing/print, reports, history import, cutover — are separate later plans. In this phase loan/BIR/other deduction cells are `manual` entry.)

## Global Constraints

- Plantilla only: `users.emp_category` in (`Plantilla Teaching`, `Plantilla Non-Teaching`); STAFF = Non-Teaching, FACULTY = Teaching; status `<> 'inactive'` (no SoftDeletes trait).
- Rules (spec §4.1): GSIS RLIP EE = `9% × basic`; PHIC EE = `2.5% × clamp(basic, 10,000, 100,000)` rounded **half-down** to centavos (matches the sheet: 24,329 → 608.22); Pag-IBIG EE default ₱200; PERA ₱2,000; `pera_cut = lwop_days × PERA ÷ 22`; `net = gross − total_deductions`; `1st half = ROUND(net/2, 2)`, `2nd half = net − 1st half`. PHIC bounds, rates, PERA, Pag-IBIG, divisor 22, PERA live in `config/payroll.php` — never hard-coded.
- Lates/LWOP input for period month M comes from **posted** `leave_tardiness_deductions` of month M−1 (latest posted revision); month M−1 is also the DTR-lock gate month. Go-live period = `2026-11`; earlier periods cannot be created.
- Proration is **working-day** basis: `basic × working days employed ÷ working days in month`; working days = Mon–Fri, holidays count as paid working days; accountant can override the day count on a row.
- Money: decimal(12,2) columns, bcmath/integer-centavo math, never float equality.
- Migrations additive only (new tables / nullable columns); `down()` required; do not touch `payroll_items`; filename `2026_11_02_HHMMSS_*.php`. Production never auto-seeds: ship permission seeder + a `payroll:seed-salary-basis` command (dry-run default).
- Controllers thin, logic in `app/Services/Payroll/Workbench/`; `Inertia::render` only; `back()->with('success', …)` after mutation; named routes; new routes registered **before** `/{payrollRun}` wildcard in `routes/web.php` (~line 2655). Permissions: `payroll.workbench.view`, `payroll.workbench.edit`, `payroll.salary_basis.manage` (Administrator bypasses). Roles granted: `HR`, `Payroll Officer`.
- Frontend: JS only, no TypeScript; Atlas blue (indigo/blue scale), status colors only for real status; `en-PH` dates, ₱ via `toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})`; shared `PerPage`/`PaginationControl`, tiered confirm component (no native `confirm()`), `useSubmit` for non-Inertia posts; guards `check:actions`, `check:pagination`, `check:confirms` must pass. No gradient text, glass badges or blob glows.
- Audit every salary-basis change, cell edit/override, add/remove employee and compute via `AuditLogger::log([...])`; add plain-language phrases to `AuditLogPresenter`.
- Never `git add -A`; stage by path. Do not push/deploy.
- Run tests in the `php` container against a **scratch test DB** (dev DB is a prod snapshot): `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test -e OTEL_SDK_DISABLED=true -e DB_DATABASE=<scratch> --filter=<Name>"`; never run two PHPUnit runs on one scratch DB at once.

## Review Focus

1. **Employee with no salary source** → row is created, flagged `missing_salary`, basic/gross 0, compute does not throw; totals exclude nothing silently (row shows the flag).
2. **Refresh after hand edits** → recomputing never changes `manual`/`override` cells; an auto cell edited once becomes `override` and keeps `auto_value`.
3. **Roster boundaries** → employee hired after period end or separated before period start is absent; mid-month hire/separation is prorated by working days; inactive status excluded.
4. **Previous month's Lates & Undertime voided/unposted** → feed is 0 with flag `lates_not_posted` (never a stale voided amount); a posted revision after a void is used.
5. **Deductions exceeding gross** → `net` is negative and shown/flagged (`negative_net`), halves computed without crash or clamping.
6. Duplicate period for the same month rejected; period before go-live rejected.

---

## File Structure

| File | Responsibility |
|---|---|
| `config/payroll.php` | Rule constants and go-live month |
| `app/Services/Payroll/Workbench/PayrollRules.php` | Pure static rule math (no DB) |
| `app/Services/Payroll/Workbench/SalaryBasisService.php` | Salary lookup chain + seeding from `payroll_items` |
| `app/Services/Payroll/Workbench/PayrollRosterService.php` | Who is on a period, section, working-day proration |
| `app/Services/Payroll/Workbench/PayrollFeedService.php` | Lates/LWOP feed for month M−1 |
| `app/Services/Payroll/Workbench/PayrollGateService.php` | DTR-locked / lates-posted gates |
| `app/Services/Payroll/Workbench/PayrollComputeService.php` | Build/refresh lines and amounts |
| `app/Services/Payroll/Workbench/PayrollFlagService.php` | Flags per line |
| `app/Services/Payroll/Workbench/PayrollPeriodService.php` | Create period, edit cell, add/remove employee, payroll no. |
| `app/Models/Payroll/{PayrollSalaryBasis,PayrollComponent,PayrollPeriod,PayrollPeriodLine,PayrollLineAmount}.php` | Eloquent models |
| `app/Console/Commands/PayrollSeedSalaryBasis.php` | `payroll:seed-salary-basis {--apply}` |
| `app/Http/Controllers/Payroll/PayrollWorkbenchController.php`, `SalaryBasisController.php` | Thin HTTP layer |
| `database/seeders/PayrollWorkbenchPermissionSeeder.php` | Permissions + role grants |
| `resources/js/Pages/Payroll/Workbench/{Index,Period}.vue`, `SalaryBasis/Index.vue`, `Components/{WorkbenchGrid,RowDrawer,FlagChip}.vue` | UI |

Tests: `tests/Unit/Payroll/PayrollRulesTest.php`, `tests/Feature/Payroll/{SalaryBasisTest,PayrollRosterTest,PayrollFeedTest,PayrollComputeTest,PayrollPeriodTest,PayrollWorkbenchHttpTest}.php`.

---

### Task 1: Config and pure rules

**Files:**
- Create: `config/payroll.php`, `app/Services/Payroll/Workbench/PayrollRules.php`
- Test: `tests/Unit/Payroll/PayrollRulesTest.php`

**Interfaces:**
- Produces (all static, in `PayrollRules`):
  `gsisRlip(float $basic): float` · `phicEmployee(float $basic): float` · `peraCut(float $lwopDays): float` · `prorate(float $monthly, int $daysEmployed, int $daysInMonth): float` · `halves(float $net): array{first: float, second: float}` · `workingDays(\Carbon\Carbon $from, \Carbon\Carbon $to): int` (Mon–Fri inclusive) · `birHint(float $gross, float $tardiness, float $gsis, float $phic, float $pagibig): float` (delegates to `DeductionComputerService::monthlyWithholdingTax` — read its signature first and adapt).
- `config('payroll')` keys: `go_live` (`'2026-11'`), `fund_cluster` (`'01101101'`), `pera` (2000), `divisor` (22), `gsis_rate` (0.09), `phic_rate` (0.025), `phic_floor` (10000), `phic_ceiling` (100000), `pagibig_ee` (200), `flag_change_threshold` (0.15).

- [ ] **Step 1: Write failing tests** in `PayrollRulesTest`: `gsisRlip(24329)==2189.61`; `gsisRlip(38764)==3488.76`; `phicEmployee(24329)==608.22` (half-down); `phicEmployee(38764)==969.10`; `phicEmployee(81796)==2044.90`; `phicEmployee(5000)==250.00` (floor 10,000); `phicEmployee(150000)==2500.00` (ceiling); `peraCut(0)==0`; `peraCut(1)==90.91`; `peraCut(22)==2000.00`; `halves(1000.01)==['first'=>500.01,'second'=>500.00]` and `halves(-101.01)` returns two values summing to −101.01 without error; `prorate(30000, 11, 22)==15000.00`; `workingDays(2026-11-01..2026-11-30)==21`; `workingDays` over a single Saturday == 0.
- [ ] **Step 2: Run** `--filter=PayrollRulesTest`; expected FAIL (class not found).
- [ ] **Step 3: Implement** `config/payroll.php` and `PayrollRules` per the interfaces; use `bcmath` (scale 4) then round — PHIC with `PHP_ROUND_HALF_DOWN`, everything else half-up.
- [ ] **Step 4: Run** the filter; expected all PASS.
- [ ] **Step 5: Commit** `git add config/payroll.php app/Services/Payroll/Workbench/PayrollRules.php tests/Unit/Payroll/PayrollRulesTest.php` → `feat(payroll): workbench rule math and config`.

### Task 2: Migrations and models

**Files:**
- Create migrations (all additive, with `down()`):
  `2026_11_02_200000_create_payroll_salary_bases_table.php`, `…200100_create_payroll_components_table.php` (also inserts the 24 catalogue rows below with `insertOrIgnore` keyed on `code`), `…200200_create_payroll_periods_tables.php` (periods, period_lines, line_amounts).
- Create models in `app/Models/Payroll/`: `PayrollSalaryBasis`, `PayrollComponent`, `PayrollPeriod`, `PayrollPeriodLine`, `PayrollLineAmount`.
- Test: `tests/Feature/Payroll/PayrollSchemaTest.php`

**Interfaces:**
- `payroll_salary_bases`: `id, user_id (FK), monthly_rate decimal(12,2), salary_grade tinyint null, salary_step tinyint null, effective_from date, source string(30) (payroll_upload|profile|manual), note text null, created_by FK null, timestamps`; index `(user_id, effective_from)`.
- `payroll_components`: `id, code unique, label, kind (earning|deduction), group string, calc (salary|fixed|percent|lates_feed|loan|manual), sort_order, maps_to_item_column null, is_active bool`. Seed codes (group → codes): Compensation → `BASIC, PERA`; Lates → `TARDINESS_LAWOP`; Statutory → `BIR, GSIS_RLIP, PHIC, PAGIBIG_EE`; GSIS loans → `GSIS_POL, GSIS_EMERGENCY, GSIS_GFAL, GSIS_CONSO, GSIS_EBIKE, GSIS_MPL, GSIS_CPL, GSIS_MPL_LITE`; Pag-IBIG loans → `HDMF_MP2, HDMF_MPL, HDMF_CALAMITY, HDMF_SAFE, HDMF_HLF`; Others → `COOP, LANDBANK, OTHER`. (Sheet order; `maps_to_item_column` set to the matching `payroll_items` column where one exists, e.g. `GSIS_RLIP→gsis_contribution`, `GSIS_GFAL→gsis_gfal`, `GSIS_EBIKE→gsis_ebike_loan`, `HDMF_SAFE→hdmf_safe`, `LANDBANK→landbank_loan`, `COOP→credit_union`.) Fewer than 24 is fine — match what the October sheet lists.
- `payroll_periods`: `id, year, month, payroll_no unique, fund_cluster, ors_burs_no null, jev_no null, status string(20) default 'draft', attendance_year, attendance_month, totals_json null, computed_at null, created_by FK null, timestamps`; unique `(year, month)`.
- `payroll_period_lines`: `id, period_id FK cascade, user_id FK, serial int, section (STAFF|FACULTY), name, position, basic decimal, pera decimal, gross decimal, total_deductions decimal, net decimal, first_half decimal, second_half decimal, is_manual_add bool default false, salary_source string null, salary_ref string null, days_employed int null, days_in_month int null, flags_json null, timestamps`; unique `(period_id, user_id)`.
- `payroll_line_amounts`: `id, line_id FK cascade, component_id FK, amount decimal(12,2) default 0, origin (auto|feed|ledger|manual|override), auto_value decimal null, note string null, updated_by FK null, timestamps`; unique `(line_id, component_id)`.
- Models: fillable/casts per columns; relations `PayrollPeriod::lines()`, `PayrollPeriodLine::{period,user,amounts}()`, `PayrollLineAmount::{line,component}()`; `PayrollPeriod::isEditable(): bool` (status in `draft|computed`).

- [ ] **Step 1: Write failing test** `PayrollSchemaTest`: tables/columns exist; component catalogue contains `BASIC`, `PERA`, `GSIS_RLIP`, `PHIC`, `TARDINESS_LAWOP`, `COOP`; duplicate `(year, month)` period throws `QueryException`; duplicate `(period_id, user_id)` line throws.
- [ ] **Step 2: Run** `--filter=PayrollSchemaTest`; expected FAIL.
- [ ] **Step 3: Write migrations and models** per interfaces.
- [ ] **Step 4: Migrate scratch DB** (`php artisan migrate -e DB_DATABASE=<scratch>`) and run the test; expected PASS. Also run each `down()` once on scratch then re-up.
- [ ] **Step 5: Commit** migrations + models + test → `feat(payroll): workbench schema and models`.

### Task 3: SalaryBasisService, seed command, resolver repoint

**Files:**
- Create: `app/Services/Payroll/Workbench/SalaryBasisService.php`, `app/Console/Commands/PayrollSeedSalaryBasis.php`
- Modify: `app/Services/HR/EmployeeMonthlySalaryResolver.php` (resolve via `SalaryBasisService`, keep return shape `{amount, source, ref}`)
- Test: `tests/Feature/Payroll/SalaryBasisTest.php`

**Interfaces:**
- Produces: `SalaryBasisService::resolve(User $user, \Carbon\Carbon $on): ?array{amount: float, source: string, ref: string}` — order: latest `payroll_salary_bases` with `effective_from <= $on` → `employee_profiles.monthly_rate` (>0) → latest `payroll_items.basic_salary` (>0, matched user, month ≤ `$on`) → null. `source` values: `salary_basis|profile|payroll_upload`.
- `SalaryBasisService::set(User $user, float $rate, \Carbon\Carbon $effectiveFrom, string $reason, ?int $by, ?int $grade = null, ?int $step = null): PayrollSalaryBasis` (audited; reason required, non-empty).
- `SalaryBasisService::seedFromPayrollItems(bool $apply): array{would_create: int, created: int, skipped: int, rows: array}` — one basis per active Plantilla user from their latest uploaded `payroll_items.basic_salary`, `effective_from` = first of that item's month, `source=payroll_upload`; idempotent (skip users who already have a basis).
- Command `payroll:seed-salary-basis {--apply}` prints the summary; dry-run by default.
- Existing callers of `EmployeeMonthlySalaryResolver::resolve($user, $year, $month)` keep working; its old `salary_grade`/`SalaryGrade` fallback is preserved as the last tier.

- [ ] **Step 1: Write failing tests**: resolve prefers salary basis over profile over payroll item; effective date respected (basis dated next month is ignored); returns null with nothing; `set()` without reason throws `InvalidArgumentException`; `set()` writes an audit log row; seed dry-run creates 0 rows and reports N; `--apply` creates and a second run creates 0; existing `LeaveTardiness` salary tests still pass (`--filter=LeaveTardiness`).
- [ ] **Step 2: Run** the filter; expected FAIL.
- [ ] **Step 3: Implement** the service, command and resolver delegation (resolver builds `Carbon::create($year,$month,1)->endOfMonth()`).
- [ ] **Step 4: Run** `--filter=SalaryBasisTest` and `--filter=LeaveTardiness`; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): salary basis lookup, seeding command, HR resolver repoint`.

### Task 4: Roster service

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollRosterService.php`
- Test: `tests/Feature/Payroll/PayrollRosterTest.php`

**Interfaces:**
- Produces: `PayrollRosterService::forMonth(int $year, int $month): Collection` of DTO arrays `['user' => User, 'section' => 'STAFF'|'FACULTY', 'days_employed' => int, 'days_in_month' => int, 'start' => Carbon, 'end' => Carbon]`, ordered STAFF then FACULTY, each by `last_name, first_name` (use the User name columns the sheet's "SURNAME, First M." ordering maps to — check `User` accessors).
- Rule: include Plantilla users with `status <> 'inactive'` whose employment start (`employee_profiles.appointment_date`, fallback `users.date_hired`-equivalent if present, else treated as already employed) is on/before month end and whose separation date (`service_record_entries.separation_date` or profile end) is not before month start; `days_employed` = `PayrollRules::workingDays(max(start, monthStart), min(end, monthEnd))`, `days_in_month` = working days of the month.

- [ ] **Step 1: Write failing tests**: active Non-Teaching → STAFF, Teaching → FACULTY, order STAFF before FACULTY; COS and no-category excluded; inactive excluded; hired after month end excluded; hired on the 17th gets proportional `days_employed` (assert exact integers for Nov 2026: 21 working days); separated before month start excluded; separated mid-month prorated.
- [ ] **Step 2: Run**; expected FAIL.
- [ ] **Step 3: Implement** (pick the real appointment/separation columns by reading `employee_profiles`, `users` and `service_record_entries`; document the choice in the class docblock).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): workbench roster with working-day proration`.

### Task 5: Feed service (Lates/LWOP for month M−1)

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollFeedService.php`
- Test: `tests/Feature/Payroll/PayrollFeedTest.php`

**Interfaces:**
- Produces: `PayrollFeedService::forUser(User $user, int $year, int $month): array{tardiness_amount: float, lwop_days: float, leave_lwop_days: float, leave_lwop_amount: float, posted: bool, ltd_id: ?int}` where year/month is the **payroll** month (feed reads M−1 internally via `PayrollPeriod`-style helper `attendanceMonth(int $year, int $month): array{0:int,1:int}`).
- Rules: use the latest `leave_tardiness_deductions` row for (user, M−1) with `status='posted'` → `tardiness_amount = salary_deduction_amount`, `lwop_days = lwop_days`, `posted=true`; none posted (absent, draft, or voided with no later posted revision) → zeros and `posted=false`. Approved `leave_applications` with `is_without_pay` overlapping M−1 contribute `leave_lwop_days` (Mon–Fri days inside M−1, not on holidays/excluded days) and `leave_lwop_amount = days × round(monthly/22,2)` using the line's salary; add to `lwop_days` for the PERA cut.
- **Investigation step (do first):** confirm in `DTRService`/`LeaveApplicationController` how an approved without-pay leave day appears in `dtr_records` (attendance_status, late/undertime minutes) and whether the Lates & Undertime workbench already excludes such days. Record the conclusion in the class docblock; implement so a day is never counted by both the minutes deduction and the leave-days feed. Unexcused full-day absences with no leave are **not** auto-fed in Phase 1 (Accounting enters them via a manual adjustment to `TARDINESS_LAWOP`); note this in the docblock.

- [ ] **Step 1: Write failing tests**: posted row → amount and lwop_days; only a draft → zeros, `posted=false`; voided then re-posted revision 2 → revision 2 values; voided with no replacement → zeros; unrelated month ignored; approved without-pay leave (3 Mon–Fri days) adds 3 to `lwop_days` and 3×daily to `leave_lwop_amount`; weekend/holiday days in the leave range excluded; pending/rejected leave ignored.
- [ ] **Step 2: Run**; expected FAIL.
- [ ] **Step 3: Implement** per the rules and investigation.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): lates and LWOP feed from HR for the previous month`.

### Task 6: Gate service

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollGateService.php`
- Test: `tests/Feature/Payroll/PayrollGateTest.php`

**Interfaces:**
- Produces: `PayrollGateService::check(int $year, int $month): array{ok: bool, issues: array<int,array{code: string, message: string, count: int}>}` with codes `dtr_unlocked` (any Plantilla `dtr_records` in M−1 with `is_locked=false`) and `lates_unposted` (any eligible employee with late/undertime minutes in M−1 and no posted deduction). `ok` = no issues. Computing is allowed even when `ok=false`; the controller requires an explicit `override_reason` then (Task 10) and audits it.

- [ ] **Step 1: Write failing tests**: all locked + all posted → ok; one unlocked day → `dtr_unlocked` count 1; employee with minutes but only draft deduction → `lates_unposted`; employee with no minutes → no issue.
- [ ] **Step 2: Run**; expected FAIL.
- [ ] **Step 3: Implement** with set-based queries (no per-user queries).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): attendance gate checks`.

### Task 7: Compute service (core)

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollComputeService.php`
- Test: `tests/Feature/Payroll/PayrollComputeTest.php`

**Interfaces:**
- Consumes: `PayrollRosterService::forMonth`, `SalaryBasisService::resolve`, `PayrollFeedService::forUser`, `PayrollRules::*`, `config('payroll')`.
- Produces: `PayrollComputeService::compute(PayrollPeriod $period, ?int $by = null): array{created: int, updated: int, removed: int, diffs: array}` — creates lines/amounts for the roster; recalculates every `auto|feed|ledger` amount; **never** touches `manual|override`; recomputes `gross`, `total_deductions`, `net`, halves from the final amounts; sets `period.status='computed'`, `computed_at`, `totals_json` (headcount, gross, deductions, net by section). `previewDiff(PayrollPeriod $period): array` returns what `compute` would change without writing (used by the refresh dialog).
- Per-line rules: `BASIC = prorate(salary, days_employed, days_in_month)` (origin `auto`; `line.salary_source/ref` set); `PERA = config pera prorated the same way − peraCut(lwop_days)` (floor at 0); `TARDINESS_LAWOP` from feed (`tardiness_amount + leave_lwop_amount`, origin `feed`); `GSIS_RLIP = gsisRlip(basic)`; `PHIC = phicEmployee(basic)`; `PAGIBIG_EE = config pagibig_ee`; loan/BIR/other components are left as existing amounts (default 0, origin `manual`) — Phase 2 replaces with ledger. `total_deductions` sums every deduction component; **no** PERA cut inside deductions.
- A line with no salary source gets `basic=0` and flag data for Task 8; compute must not throw.

- [ ] **Step 1: Write failing tests** (fixtures built with factories/inline creates, Nov 2026 month, no real names):
  (a) *Golden sheet rules*: Non-Teaching, basic 24,329, no lates → GSIS 2,189.61, PHIC 608.22, Pag-IBIG 200, PERA 2,000, gross 26,329, deductions 2,997.83, net 23,331.17, halves 11,665.59 + 11,665.58.
  (b) Track B teaching, basic 81,796, posted deduction with `lwop_days=0.083`, `salary_deduction_amount=…` → PERA = 2000 − peraCut(0.083), tardiness amount equals the posted amount.
  (c) Track A with all minutes charged to VL (`lwop_days=0`) → no PERA cut, tardiness 0.
  (d) Refresh keeps a `manual` BIR of 3,060.73 and an `override` GSIS value (with `auto_value` retained) while changing the auto PHIC after the salary basis changes.
  (e) Employee with no salary source → line exists, basic 0, no exception.
  (f) Deductions exceeding gross → negative net, halves sum to net.
  (g) Mid-month hire: 11 of 21 working days → basic prorated.
  (h) Employee removed from roster after first compute and not manually added → reported in `removed`, line deleted only if it has no manual/override amounts, otherwise kept and flagged (assert behavior).
- [ ] **Step 2: Run** `--filter=PayrollComputeTest`; expected FAIL.
- [ ] **Step 3: Implement** inside a DB transaction; bulk-load salary, feed, existing amounts to avoid N+1; use `PayrollRules` only for math.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): workbench compute engine`.

### Task 8: Flag service

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollFlagService.php`
- Test: `tests/Feature/Payroll/PayrollFlagTest.php`

**Interfaces:**
- Produces: `PayrollFlagService::forLine(PayrollPeriodLine $line, ?PayrollPeriodLine $previous): array<int,array{code: string, severity: 'info'|'warn'|'error', message: string}>`; `applyToPeriod(PayrollPeriod $period): void` stores `flags_json` per line (called by compute at the end).
- Codes: `missing_salary` (error), `lates_not_posted` (warn, when feed `posted=false` and the employee has attendance minutes in M−1), `negative_net` (error), `low_net` (warn, net < 25% of gross), `new_hire` / `separation` (info), `net_change` (warn, |net − previous net| / previous net > `config('payroll.flag_change_threshold')` where a previous-month line exists), `has_override` (info).

- [ ] **Step 1: Write failing tests** for each code including the `net_change` threshold boundary (exactly 15% → no flag; above → flag) and absence of `net_change` without a previous line.
- [ ] **Step 2: Run**; expected FAIL.
- [ ] **Step 3: Implement**; wire `applyToPeriod` at the end of `PayrollComputeService::compute`.
- [ ] **Step 4: Run** flag and compute tests; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): workbench flags`.

### Task 9: Period service (create, edit cell, roster changes)

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollPeriodService.php`
- Test: `tests/Feature/Payroll/PayrollPeriodTest.php`

**Interfaces:**
- Produces:
  `create(int $year, int $month, int $by): PayrollPeriod` — rejects (domain exception `PayrollPeriodException`) a month before `config('payroll.go_live')` and a duplicate month; `payroll_no` = `"{$year}-{$month:02}-{$seq:03}"` with `$seq` = count of periods in that year + 1 (editable via `updateMeta`); sets `attendance_year/month` to M−1; `fund_cluster` from config.
  `updateMeta(PayrollPeriod $p, array $data{payroll_no?, fund_cluster?, ors_burs_no?, jev_no?}): PayrollPeriod`.
  `setAmount(PayrollPeriodLine $line, PayrollComponent $component, float $amount, string $note, int $by): PayrollLineAmount` — period must be editable; origin becomes `manual` for manual-calc components, otherwise `override` (store `auto_value`, require non-empty `$note` for override); recomputes line totals/halves/flags; audited.
  `clearOverride(PayrollLineAmount $a, int $by)` — restores `auto_value`, origin back to `auto`.
  `setDaysEmployed(PayrollPeriodLine $line, int $days, string $note, int $by)` — recomputes basic/PERA proration.
  `addEmployee(PayrollPeriod $p, User $u, string $reason, int $by)` / `removeEmployee(PayrollPeriodLine $line, string $reason, int $by)` — manual roster changes survive refresh (store as line meta `manual_roster` in `flags_json`-adjacent column or via a boolean `is_manual_add` column added in Task 2 if needed — add it to the Task 2 migration).

- [ ] **Step 1: Write failing tests**: create ok; before go-live rejected; duplicate rejected; payroll_no format; override without note rejected; override keeps `auto_value` and shows `has_override`; `clearOverride` restores; editing a non-editable (status `closed`) period throws; `setDaysEmployed` changes basic; add/remove employee audited and survive `compute`.
- [ ] **Step 2: Run**; expected FAIL.
- [ ] **Step 3: Implement**; every mutation calls `AuditLogger::log(['action' => 'payroll_…', 'description' => …])`; add matching phrases in `AuditLogPresenter` and a presenter test row if one exists for new action codes.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): period service with overrides and audit`.

### Task 10: Permissions, controllers, routes

**Files:**
- Create: `database/seeders/PayrollWorkbenchPermissionSeeder.php`, `app/Http/Controllers/Payroll/PayrollWorkbenchController.php`, `app/Http/Controllers/Payroll/SalaryBasisController.php`
- Modify: `routes/web.php` (inside `payroll.` group before `/{payrollRun}`)
- Test: `tests/Feature/Payroll/PayrollWorkbenchHttpTest.php`

**Interfaces:**
- Seeder: permissions `payroll.workbench.view|edit`, `payroll.salary_basis.manage` (module `Payroll`), granted to roles `HR` and `Payroll Officer` (pattern of `EmployeeFunctionsPermissionSeeder`; docblock gives the prod `db:seed` ECS command).
- Routes (names): `GET /payroll/workbench` `payroll.workbench.index` · `POST /payroll/workbench` `payroll.workbench.store` (create period) · `GET /payroll/workbench/{period}` `payroll.workbench.show` · `POST /payroll/workbench/{period}/compute` `payroll.workbench.compute` (body: `override_reason` required when the gate fails; returns diff when `preview=1`) · `PATCH /payroll/workbench/{period}` `payroll.workbench.update` (meta) · `PATCH /payroll/workbench/lines/{line}/amounts/{component}` `payroll.workbench.amount` · `DELETE …/amounts/{amount}/override` `payroll.workbench.override.clear` · `PATCH /payroll/workbench/lines/{line}/days` `payroll.workbench.days` · `POST /payroll/workbench/{period}/employees` / `DELETE /payroll/workbench/lines/{line}` · `GET/POST /payroll/salary-basis` (`payroll.salary-basis.index|store`). Middleware `permission:payroll.workbench.view` (read), `…edit` (write), `payroll.salary_basis.manage`.
- Show props: `period`, `lines` (grouped by section with `amounts` keyed by component code and `flags`), `components` (active catalogue grouped), `gate` (from `PayrollGateService`), `totals`, `canEdit`. Lines are loaded in one query with amounts (no N+1); response stays under ~1 MB for 100 lines (no per-cell history in props — drawer loads detail lazily via `GET /payroll/workbench/lines/{line}` `payroll.workbench.line`).

- [ ] **Step 1: Write failing tests**: guest 302; user without permission 403; `HR` creates a period (redirect + flash); creating before go-live → validation error; `compute` with failing gate and no `override_reason` → 422; with reason → 200 and audit row; amount edit without note on an auto cell → 422; show page returns Inertia component `Payroll/Workbench/Period` with the expected props shape; routes do not shadow `/payroll/{payrollRun}`.
- [ ] **Step 2: Run**; expected FAIL.
- [ ] **Step 3: Implement** controllers (validation via inline rules, delegate to services) and routes.
- [ ] **Step 4: Run** `--filter=PayrollWorkbenchHttpTest`; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): workbench permissions, controllers and routes`.

### Task 11: Salary Basis admin page

**Files:**
- Create: `resources/js/Pages/Payroll/SalaryBasis/Index.vue`
- Modify: `SalaryBasisController` index/store (Task 10) if props need adjusting

- [ ] **Step 1: Build page** using `AdminLayout`: searchable table (`SearchInput`, `PerPage`, `PaginationControl`) of Plantilla employees with current rate, source badge (`salary_basis|profile|payroll_upload|none`), effective date; "Set rate" modal (rate, SG, step, effective from, required reason) posting through `useSubmit`; empty-state with the "Seed from last payroll upload" explanation (the command is run on the server, not from the UI).
- [ ] **Step 2: Verify**: `npm run build` passes and `npm run check:actions && npm run check:pagination && npm run check:confirms` pass (use the project's actual script names; list `package.json` scripts first).
- [ ] **Step 3: Browser check** with the project's preview-without-login recipe (Vite preview + stub layout): table renders at desktop and 390 px wide; modal validates reason.
- [ ] **Step 4: Commit** → `feat(payroll): salary basis admin page`.

### Task 12: Payroll home page

**Files:**
- Create: `resources/js/Pages/Payroll/Workbench/Index.vue`

- [ ] **Step 1: Build page**: year selector; period cards (month, payroll no., status chip, headcount, gross / deductions / net in ₱, flag count); "Start {Month} payroll" action opening a confirm (payroll no. and fund cluster prefilled, editable) → `payroll.workbench.store`; KPI strip for the latest period; quick links (Salary Basis, Cashier upload). Empty state before the first period explains the go-live month (November 2026).
- [ ] **Step 2: Verify** build + guards pass; screenshot at desktop and 390 px; text has no generic filler microcopy.
- [ ] **Step 3: Commit** → `feat(payroll): payroll home page`.

### Task 13: Workbench grid and row drawer

**Files:**
- Create: `resources/js/Pages/Payroll/Workbench/Period.vue`, `resources/js/Pages/Payroll/Workbench/Components/{WorkbenchGrid,RowDrawer,FlagChip}.vue`

- [ ] **Step 1: Build grid**: sticky Serial/Name/Position columns, collapsible column groups from `components.group` (Compensation · Lates · Statutory · GSIS loans · Pag-IBIG loans · Others · Net), STAFF/FACULTY sections with subtotals, pinned grand-total bar, search + section + flag filters, origin dot per cell (auto/feed/ledger/manual/override with legend), keyboard navigation (Enter/Tab/arrows) and inline edit calling `payroll.workbench.amount` (note prompt only for overrides of non-manual cells), money formatted `en-PH`.
- [ ] **Step 2: Build header/actions**: status chip, gate banner (lists `gate.issues`, explains the HR override), "Compute/Refresh" button → preview diff dialog → apply (with `override_reason` field when gate fails), meta editing (Payroll No., Fund Cluster, ORS/BURS, JEV), disabled controls when `!canEdit`.
- [ ] **Step 3: Build RowDrawer**: opens per employee via lazy `payroll.workbench.line`; "why this number" per component (formula text, inputs, source: salary basis/profile/upload, Lates & Undertime month link, leave-without-pay days), clear-override button, days-employed edit, remove employee, change history from audit log.
- [ ] **Step 4: Mobile (390 px)**: grid replaced by employee cards (name, position, gross/deductions/net, flag chips) opening the drawer read-only.
- [ ] **Step 5: Verify**: build + guards pass; with seeded dev data on the scratch DB, browser-check (preview recipe): a Teaching row with posted lates shows PERA cut and amount, a manual BIR survives Refresh, a negative-net row shows its error chip, keyboard editing works, console has no errors. Capture screenshots for the user.
- [ ] **Step 6: Commit** → `feat(payroll): workbench grid, drawer and mobile cards`.

### Task 14: Navigation, full verification, handoff notes

**Files:**
- Modify: `resources/js/Layouts/navigation.js` (Payroll group: add "Payroll Workbench" → `payroll.workbench.index` with `payroll.workbench.view`; "Salary Basis" → `payroll.salary-basis.index` with `payroll.salary_basis.manage`; keep sidebar auto-sort conventions), `resources/js/ziggy.js` only if the project regenerates it (memory: do not regenerate — leave unchanged).

- [ ] **Step 1: Add nav entries**; confirm roles list already includes `HR` and `Payroll Officer`.
- [ ] **Step 2: Run full affected suites**: `--filter=Payroll`, `--filter=LeaveTardiness`, `--filter=SalaryBasis`; expected all PASS; run `php -l` on new PHP files.
- [ ] **Step 3: Run** `npm run build` and the three `check:*` guards; expected clean.
- [ ] **Step 4: Write the deploy note** in the final report (not a new doc file): run `PayrollWorkbenchPermissionSeeder` on prod via ECS exec; run `payroll:seed-salary-basis` dry-run then `--apply` after user review (prod reads need the user's `!` commands); first period creatable only from November 2026; Phase 2 follows.
- [ ] **Step 5: Commit** nav → `feat(payroll): workbench navigation`. Do not push or deploy.

---

## Self-review

- **Spec coverage:** §4.1 rules → T1/T7; §4.2 feed → T5; §4.3 Salary Basis + resolver repoint → T3/T11; §5.1 concepts/roster → T2/T4/T9; §5.2 grid/drawer/flags/mobile → T8/T12/T13; §5.3 gates → T6/T10; audit/permissions/nav → T9/T10/T14. Deliberately out of this plan (later plans): §6 Loans ledger, §7 signatories/PIN/print/reports/payslip restyle, §8 history import/variance/cutover.
- **Consistency:** component codes, `origin` values, `PayrollRules` signatures and service method names are used identically across tasks; `is_manual_add` column is added in Task 2's migration for Task 9.
- **Proportion:** plan states interfaces, tests and pinned values; bodies are left to the implementer.
