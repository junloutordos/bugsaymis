# Payroll Loans & Deductions (Phase 2A) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Record every employee loan / recurring deduction (GSIS, Pag-IBIG, Landbank, Cooperative, other) with balances, feed them into the Payroll Workbench so loan cells stop being retyped, and post payments when a payroll is released.

**Architecture:** `payroll_loans` holds each loan (lender, loan type = a `payroll_components` row with `calc='loan'`, amortization, term, optional balance); `payroll_loan_entries` is the append-only payment ledger. `PayrollLoanService` computes the scheduled amount per (employee, component, month); `PayrollComputeService` uses it for loan cells with origin `ledger`. A release hook (`postPeriod`, called by Phase 2B) writes entries, lowers balances, and auto-completes loans. A Loans page, an import-from-last-payroll tool, and a "My loans" block on My Payslips complete the module.

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL 8, Vue 3 `<script setup>` JS + Inertia 2 + Tailwind 3, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-02-payroll-workbench-design.md` §6. Builds on `docs/superpowers/plans/2026-11-02-payroll-workbench-phase1.md` (done: schema, compute, period service, flags, workbench pages). Phase 2B (certification/signing/print/reports) is a separate plan and calls `PayrollLoanService::postPeriod`.

## Global Constraints

- All Phase 1 global constraints apply (additive migrations only with `down()`, bcmath is NOT installed — integer-centavo math, controllers thin, services in `app/Services/Payroll/Workbench/`, `AuditLogger::log` for every mutation with a phrase added to `AuditLogPresenter::PHRASES`, no native `confirm()`, `useSubmit`, `SearchInput`, `PerPage`/`PaginationControl`, guards `check:actions|pagination|confirms`, Atlas-blue UI with no gradient text/glass badges, stage by path, never push/deploy, tests in the php container against scratch DB `bugsaymis_scratch_payroll` via `.superpowers/t.sh "<filter>"`).
- HR and Accounting both manage loans: permission `payroll.loans.manage`, granted to roles `HR` and `Payroll Officer` (seeder `PayrollLoansPermissionSeeder`; prod seeding is manual). Employees only ever see their own loans.
- Lenders (fixed list): `GSIS`, `PAGIBIG`, `LANDBANK`, `COOP`, `OTHER`. Loan type = an active `payroll_components` row with `calc = 'loan'` (catalogue already seeded: `GSIS_POL, GSIS_EMERGENCY, GSIS_GFAL, GSIS_CONSO, GSIS_EBIKE, GSIS_MPL, GSIS_CPL, GSIS_MPL_LITE, HDMF_MP2, HDMF_MPL, HDMF_CALAMITY, HDMF_SAFE, HDMF_HLF, COOP, LANDBANK`).
- Loan status values: `active | paused | completed | cancelled`. A loan is *scheduled* for month M when `status = 'active'`, `start_period <= M` and (`end_period` is null or `end_period >= M`) and (`balance` is null or `balance > 0`).
- Scheduled amount = `min(monthly_amortization, balance)` when balance is known, else `monthly_amortization`.
- Loan cells in the workbench: origin `ledger`; a hand entry makes the cell `manual` (never overwritten by Refresh); the loan cell is restorable to the ledger value.
- Never retype a posted ledger: entries are append-only; corrections are new adjustment entries with a reason.
- Money decimal(12,2); half-up rounding to centavos; opening balance is optional ("unknown").

## Review Focus

1. **Two loans of the same type for one employee** (e.g. two GSIS MPL) → the cell shows their sum; posting splits per loan.
2. **Loan ends mid-balance** (`balance < amortization`) → the last scheduled amount is the remaining balance, never more; balance never goes negative.
3. **Hand-edited loan cell that differs from the schedule at release** → no ledger entry is written for that component, the skip is reported (no silent mis-posting).
4. **Posting the same period twice** → idempotent (unique `(loan_id, year, month)`), no double deduction of balances.
5. **Paused/cancelled/completed loans** and loans starting after the period month never feed the workbench.
6. **Import re-run** → no duplicate loans for the same (employee, component, amortization) already imported.

---

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/2026_11_03_100000_create_payroll_loans_tables.php` | `payroll_loans`, `payroll_loan_entries` |
| `app/Models/Payroll/PayrollLoan.php`, `PayrollLoanEntry.php` | Models |
| `app/Services/Payroll/Workbench/PayrollLoanService.php` | CRUD with audit, scheduling, posting, import |
| `app/Services/Payroll/Workbench/PayrollComputeService.php` (modify) | `ledger` cells for loan components |
| `app/Services/Payroll/Workbench/PayrollPeriodService.php` (modify) | restore a loan cell to the ledger value |
| `app/Services/Payroll/Workbench/PayrollFlagService.php` (modify) | `loan_ending`, `loan_not_applied` flags |
| `app/Http/Controllers/Payroll/PayrollLoanController.php` | Loans pages + actions |
| `app/Http/Controllers/Payroll/PayrollEmployeeController.php` (modify) | "My loans" prop |
| `database/seeders/PayrollLoansPermissionSeeder.php` | `payroll.loans.manage` |
| `resources/js/Pages/Payroll/Loans/{Index,Show,Import}.vue`, `Payroll/Employee/Index.vue` (modify), `Layouts/navigation.js` (modify) | UI |

Tests: `tests/Feature/Payroll/{PayrollLoanSchemaTest,PayrollLoanServiceTest,PayrollLoanComputeTest,PayrollLoanImportTest,PayrollLoanHttpTest}.php`.

---

### Task 1: Schema and models

**Files:**
- Create: `database/migrations/2026_11_03_100000_create_payroll_loans_tables.php`, `app/Models/Payroll/PayrollLoan.php`, `app/Models/Payroll/PayrollLoanEntry.php`
- Test: `tests/Feature/Payroll/PayrollLoanSchemaTest.php`

**Interfaces:**
- Produces:
  `payroll_loans(id, user_id FK, component_id FK→payroll_components, lender string(12), reference_no string(60) null, principal decimal(12,2) null, monthly_amortization decimal(12,2), term_months smallint null, start_period date, end_period date null, opening_balance decimal(12,2) null, balance decimal(12,2) null, status string(12) default 'active', notes text null, created_by FK null, updated_by FK null, timestamps)` with indexes `(user_id, status)`, `(component_id, status)`.
  `payroll_loan_entries(id, loan_id FK cascade, period_id FK→payroll_periods null, year smallint, month tinyint, amount decimal(12,2), balance_after decimal(12,2) null, source string(12) (period|adjustment|import), reason string null, created_by FK null, created_at)`; unique `(loan_id, year, month, source)`.
  `PayrollLoan::isScheduledFor(Carbon $month): bool`; relations `user()`, `component()`, `entries()`; `LENDERS` const array.

- [ ] **Step 1: Write failing test** `PayrollLoanSchemaTest`: both tables/columns exist; duplicate `(loan_id, year, month, source='period')` entry throws `QueryException`; `isScheduledFor` true inside the window and false before `start_period`, after `end_period`, when `paused`, and when `balance = 0`.
- [ ] **Step 2: Run** `.superpowers/t.sh PayrollLoanSchemaTest`; expected FAIL (class/table missing).
- [ ] **Step 3: Implement** migration (+ `down()`) and the two models.
- [ ] **Step 4: Run** the filter; expected PASS (4 tests).
- [ ] **Step 5: Commit** `git add database/migrations/2026_11_03_100000_create_payroll_loans_tables.php app/Models/Payroll/PayrollLoan.php app/Models/Payroll/PayrollLoanEntry.php tests/Feature/Payroll/PayrollLoanSchemaTest.php` → `feat(payroll): loans schema and models`.

### Task 2: PayrollLoanService — CRUD, scheduling, posting

**Files:**
- Create: `app/Services/Payroll/Workbench/PayrollLoanService.php`
- Modify: `app/Services/AuditLogPresenter.php` (phrases `payroll_loan_created|updated|paused|resumed|cancelled|adjusted|posted`)
- Test: `tests/Feature/Payroll/PayrollLoanServiceTest.php`

**Interfaces:**
- Produces (all in `PayrollLoanService`):
  `create(User $user, PayrollComponent $component, array $data, ?int $by): PayrollLoan` — `$data` keys `lender, reference_no?, principal?, monthly_amortization, term_months?, start_period (Y-m-d, normalised to first of month), end_period?, opening_balance?, notes?`; derives `end_period` from `term_months` when only the term is given; sets `balance = opening_balance`; rejects non-`loan` components and non-positive amortization with `PayrollLoanException`.
  `update(PayrollLoan $l, array $data, string $reason, ?int $by)` (reason required) · `pause|resume(PayrollLoan, string $reason, ?int $by)` · `cancel(PayrollLoan, string $reason, ?int $by)`.
  `scheduledAmount(PayrollLoan $l, Carbon $month): float` (rule in Global Constraints; 0 when not scheduled).
  `scheduledFor(int $userId, int $componentId, Carbon $month): array{amount: float, loans: array<int,array{loan_id:int,amount:float}>}`.
  `scheduledMap(Carbon $month, array $userIds): array<int,array<int,float>>` — `[userId][componentId] => summed amount` (one query, used by compute).
  `postPeriod(PayrollPeriod $period, ?int $by): array{posted: int, skipped: array<int,array{loan_id:int,user_id:int,component:string,reason:string}>}` — for every loan scheduled for the period month: if the period line's cell for that component equals the sum of its loans' scheduled amounts, write a `period` entry (`amount = scheduledAmount`, `balance_after`), decrease `balance` (never below 0), auto-complete when balance hits 0 or `end_period` is the posted month; otherwise add to `skipped` with reason `cell_differs`. Idempotent via the unique key.
  `adjust(PayrollLoan $l, float $amount, string $reason, ?int $by): PayrollLoanEntry` — append-only correction entry (`source='adjustment'`, positive reduces the balance), reason required.
  `class PayrollLoanException extends RuntimeException` in the same namespace.
- Consumes: `PayrollComponent` (calc `loan`), `PayrollPeriodLine`/`PayrollLineAmount` from Phase 1.

- [ ] **Step 1: Write failing tests** covering every rule: create normalises `start_period` to the 1st and derives `end_period` from `term_months` (term 12 from 2026-11 → end 2027-10); non-loan component rejected; scheduled amount = amortization; = remaining balance when `balance < amortization`; 0 when paused/cancelled/before start/after end/balance 0; `scheduledMap` sums two same-type loans of one employee (Review Focus 1); `postPeriod` writes entries, lowers balances, completes a loan whose balance reaches 0 and one whose `end_period` is the posted month; calling it twice posts nothing the second time (Review Focus 4); a period line cell hand-edited to a different amount is skipped with `cell_differs` and nothing is written for that loan (Review Focus 3); `adjust` appends an entry and lowers the balance, rejects a blank reason; every mutation writes an audit row.
- [ ] **Step 2: Run** `--filter=PayrollLoanServiceTest`; expected FAIL.
- [ ] **Step 3: Implement** the service per the interfaces (integer-centavo math; DB transaction around `postPeriod`).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): loan service - scheduling, posting, adjustments`.

### Task 3: Workbench integration — ledger cells and flags

**Files:**
- Modify: `app/Services/Payroll/Workbench/PayrollComputeService.php`, `PayrollPeriodService.php`, `PayrollFlagService.php`
- Test: `tests/Feature/Payroll/PayrollLoanComputeTest.php`

**Interfaces:**
- Consumes: `PayrollLoanService::scheduledMap(Carbon $month, array $userIds)`.
- Produces: in `applyRow`, every component with `calc = 'loan'` gets `[scheduledAmount, 'ledger']` (cells created with origin `ledger`, not `manual`, even at 0); an existing cell with origin `manual`/`override` is untouched; an existing `ledger`/`auto` cell is refreshed (diff reported). `PayrollPeriodService::setAmount` on a loan component sets origin `manual`; new `PayrollPeriodService::restoreLedger(PayrollLineAmount $a, ?int $by): PayrollLineAmount` (origin `manual` on a loan component → back to `ledger`, value recomputed via `PayrollComputeService::refreshLine`, audited as `payroll_override_cleared`). Flags: `loan_not_applied` (warn: a loan cell's origin is `manual` and differs from the scheduled amount) and `loan_ending` (info: a loan's last scheduled month is this month, or `end_period` is in the past but status is still `active`).

- [ ] **Step 1: Write failing tests**: a scheduled loan appears as a `ledger` cell and in totals; two same-type loans sum (Review Focus 1); a paused loan feeds 0 (Review Focus 5); hand edit → `manual`, survives Refresh, flag `loan_not_applied`; `restoreLedger` returns the scheduled value and origin; a loan ending this month raises `loan_ending`; the Phase 1 compute/flag/period tests still pass (`--filter=Payroll`).
- [ ] **Step 2: Run** `--filter=PayrollLoanComputeTest`; expected FAIL.
- [ ] **Step 3: Implement** the changes in the three services (one `scheduledMap` call per compute, not per line).
- [ ] **Step 4: Run** `--filter=Payroll`; expected all PASS.
- [ ] **Step 5: Commit** → `feat(payroll): loans feed the workbench as ledger cells`.

### Task 4: Import from the last payroll

**Files:**
- Modify: `app/Services/Payroll/Workbench/PayrollLoanService.php` (add `importFromPayrollItems`)
- Create: `app/Console/Commands/PayrollImportLoans.php`
- Test: `tests/Feature/Payroll/PayrollLoanImportTest.php`

**Interfaces:**
- Produces: `PayrollLoanService::importFromPayrollItems(int $year, int $month, bool $apply, ?int $by): array{would_create: int, created: int, skipped: int, rows: array}` — for each matched `payroll_items` row of that month and each component with `maps_to_item_column` and `calc = 'loan'` whose column value > 0 and whose employee has no active loan of that component with the same amortization: create a loan (`lender` from the component group: GSIS loans→`GSIS`, Pag-IBIG→`PAGIBIG`, COOP→`COOP`, LANDBANK→`LANDBANK`; `monthly_amortization = value`; `start_period` = that month; balance unknown; `notes = 'Imported from payroll upload YYYY-MM'`). Command `payroll:import-loans {year} {month} {--apply}` — dry-run by default.

- [ ] **Step 1: Write failing tests**: dry-run creates nothing and reports counts; `--apply` creates one loan per nonzero loan column; second run creates none (Review Focus 6); zero columns and non-loan columns (`bir_tax`) are ignored; unmatched items (`matched_user_id` null) are skipped.
- [ ] **Step 2: Run** `--filter=PayrollLoanImportTest`; expected FAIL.
- [ ] **Step 3: Implement** service method and command.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): import loans from the last payroll upload`.

### Task 5: Permissions, controller, routes

**Files:**
- Create: `database/seeders/PayrollLoansPermissionSeeder.php`, `app/Http/Controllers/Payroll/PayrollLoanController.php`
- Modify: `routes/web.php` (inside the `payroll.` group, before `/{payrollRun}`), `app/Http/Controllers/Payroll/PayrollEmployeeController.php`
- Test: `tests/Feature/Payroll/PayrollLoanHttpTest.php`

**Interfaces:**
- Seeder: `payroll.loans.manage` granted to `HR`, `Payroll Officer`.
- Routes (names): `GET payroll/loans` `payroll.loans.index` (filters `q`, `lender`, `status`; `PerPage::resolve(20)`) · `GET payroll/loans/employee/{user}` `payroll.loans.employee` · `POST payroll/loans` `payroll.loans.store` · `PATCH payroll/loans/{loan}` `payroll.loans.update` · `POST payroll/loans/{loan}/pause|resume|cancel` · `POST payroll/loans/{loan}/adjust` · `GET payroll/loans/import` + `POST payroll/loans/import` (`dry_run` flag, `year`, `month`). All require `permission:payroll.loans.manage`; every write requires a `reason` where the service does.
- `PayrollEmployeeController::index` adds `myLoans` (active loans of the signed-in employee: type label, lender, amortization, balance or null, ends) — only their own.

- [ ] **Step 1: Write failing tests**: guest 302; no permission 403; HR creates a loan (redirect + flash) and it appears in the index; pause without a reason → validation error; import dry-run returns counts and writes nothing; an employee's My Payslips page includes only their own loans.
- [ ] **Step 2: Run** `--filter=PayrollLoanHttpTest`; expected FAIL.
- [ ] **Step 3: Implement** seeder, controller (validation inline, delegate to the service, map `PayrollLoanException` to `back()->with('error', …)`), routes, employee prop.
- [ ] **Step 4: Run** the filter; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): loans permissions, controller and routes`.

### Task 6: Loans pages

**Files:**
- Create: `resources/js/Pages/Payroll/Loans/Index.vue`, `Show.vue`, `Import.vue`
- Modify: `resources/js/Pages/Payroll/Employee/Index.vue` (My loans block), `resources/js/Layouts/navigation.js` ("Loans & Deductions" → `payroll.loans.index`, permission `payroll.loans.manage`)

- [ ] **Step 1: Index page**: lender tabs (All, GSIS, Pag-IBIG, Landbank, Cooperative, Other) + status filter + `SearchInput`; table of loans (employee, loan type, reference no., amortization, balance or "unknown", ends, status chip) with `PaginationControl`; "Ending soon" chip filter; "Add loan" modal (employee picker via search input against a small `users` lookup prop or server-side search param, loan type select, lender, reference no., amortization, term, start month, opening balance, notes) posting through `useSubmit`; mobile cards.
- [ ] **Step 2: Show page** (`payroll.loans.employee`): all of one employee's loans with balances and an entries timeline; per-loan actions (edit, pause/resume, cancel, adjust balance) each with a required-reason modal (tiered confirm for cancel).
- [ ] **Step 3: Import page**: month picker, "Preview" (dry run) listing what would be created, "Apply" behind a confirm; explains balances start unknown.
- [ ] **Step 4: My Payslips**: a compact "My loans" card listing own active loans (type, lender, monthly deduction, balance or "not recorded", ends).
- [ ] **Step 5: Verify**: `npm run build` clean; `check:actions`, `check:pagination`, `check:confirms` pass; browser-preview (project's throwaway-harness recipe) desktop + 390 px with fixture props; no console errors; remove the harness fixture afterwards.
- [ ] **Step 6: Commit** → `feat(payroll): loans pages, import tool and My loans`.

### Task 7: Whole-phase verification

- [ ] **Step 1: Run** `.superpowers/t.sh "Payroll|SalaryBasis|LeaveTardiness"` (all PASS; report any unrelated pre-existing failure by name) and `php -l` on every new PHP file.
- [ ] **Step 2: Deploy note** for the final report: run `PayrollLoansPermissionSeeder` on prod; `payroll:import-loans 2026 10` dry-run first (reads the October upload), then `--apply` after review; balances start unknown and Accounting fills them in on the Loans page.
- [ ] **Step 3: Commit** any verification fixes; do not push or deploy.

---

## Self-review

- **Spec coverage (§6):** loan record fields → T1; ledger entries → T1/T2; auto-post on release → T2 (`postPeriod`, invoked by 2B); auto-complete + "ending" flag → T2/T3; screens (employee ledger, lender list, ending soon, add/edit/pause/stop, bulk import, audit) → T5/T6; employee view on My Payslips → T5/T6; HR + Accounting both edit → permission seeding; `employee_deduction_configs` superseded (left unused; removal belongs to Phase 3 cleanup).
- **Interfaces:** `PayrollLoanService` method names/signatures are identical in T2/T3/T4/T5; component codes match Phase 1's catalogue.
- **Proportion:** interfaces, test lists and pinned rules only; bodies left to the implementer.
