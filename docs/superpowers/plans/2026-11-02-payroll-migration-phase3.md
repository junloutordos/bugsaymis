# Payroll Migration & Cutover (Phase 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Bring Accounting's 2026 Excel payroll history into the MIS as read-only periods, let Accounting compare the MIS-computed payroll against their Excel for the November parallel run (variance report), and — only after the user declares cutover — retire the dead legacy payroll engine.

**Architecture:** One `PayrollSheetParser` reads an accounting workbook (any month sheet, tolerant of the column drift between months) into plain rows keyed by payroll component code. `PayrollHistoryImporter` turns parsed sheets into closed `payroll_periods` (`source = 'import'`) with lines and amounts, dry-run first, with an S3 backup of the source file. `PayrollVarianceService` compares a parsed Excel sheet with a MIS period and classifies every difference (rounding vs real); runs are stored for audit. Tasks 1–7 are additive; Task 8 (retire the legacy engine) is gated on the user's explicit cutover decision.

**Tech Stack:** Laravel 12 / PHP 8.4, PhpSpreadsheet (already installed), S3, Vue 3 + Inertia 2 + Tailwind 3, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-02-payroll-workbench-design.md` §8. Builds on Phases 1, 2A, 2B (done).

## Global Constraints

- All earlier constraints apply (additive migrations with `down()` — **no drops in this deploy**; no bcmath; thin controllers; services in `app/Services/Payroll/Workbench/`; `AuditLogger::log` + `AuditLogPresenter::PHRASES` for every mutation; JSON base64 for any upload — never multipart; `Storage::disk('s3')` only; Atlas blue UI; guards `check:actions|pagination|confirms`; stage by path; never push/deploy; tests via `.superpowers/t.sh`).
- **Dry-run by default** for every command that writes; `--apply` writes; the source workbook is copied to S3 (`backups/payroll-history/{YYYYMMDD-HHMMSS}/{filename}`) and its existence verified **before** any row is written.
- The workbook is a confidential payroll file: never commit it, never copy it into the repo; tests build their own small synthetic workbook with PhpSpreadsheet.
- Imported periods: `status = 'closed'`, `source = 'import'`, never editable, never submitted for certification, never bridged to payslips (`payroll_items` already hold what employees saw). They may be printed (blank) and used for remittance reports.
- Go-live stays `2026-11` for MIS-computed payroll; imported periods are for months **before** go-live and may not collide with an existing `(year, month)` period.
- Sheet reading: use PhpSpreadsheet's calculated values; a cell that errors (`#REF!`) counts as 0 and is reported in the import report as an error cell. Money to centavos, integer math for sums.
- Column mapping is **by header label** (never by column letter) using the table below; unknown labels are reported as `unmapped_columns`, not fatal.

| Header (row 8 group → row 9 label, case/space-insensitive) | Component code |
|---|---|
| Salaries and Wages-Regular | `BASIC` |
| PERA | `PERA` |
| Gross Amount Earned | (check only) |
| Tardiness/LAWOP | `TARDINESS_LAWOP` |
| BIR Withholding Tax | `BIR` |
| GSIS → RLIP EE | `GSIS_RLIP` |
| GSIS → Pol. Loan / Emergency/Cal. Loan / GFAL / CONSO LOAN / E-bike Loan / MPL / CPL / Multi-purpose Lite | `GSIS_POL` / `GSIS_EMERGENCY` / `GSIS_GFAL` / `GSIS_CONSO` / `GSIS_EBIKE` / `GSIS_MPL` / `GSIS_CPL` / `GSIS_MPL_LITE` |
| PAG-IBIG → EE Share / MP2 / MPL / CALAMITY LOAN / SAFE / HLF | `PAGIBIG_EE` / `HDMF_MP2` / `HDMF_MPL` / `HDMF_CALAMITY` / `HDMF_SAFE` / `HDMF_HLF` |
| Pisay Caraga Employees Consumers Cooperative (or Cooperative) | `COOP` |
| LANDBANK | `LANDBANK` |
| PHIC EE Share | `PHIC` |
| Total Deductions / Net Amount Due / 1-15 / 16-31 | totals (check only) |

## Review Focus

1. **Column drift** — the same workbook with CONSO/E-bike/SAFE/Cooperative columns inserted at different places still maps every amount to the right component.
2. **Duplicate month sheets** (`OCTOBER` and `OCTOBER (2)`) — only the chosen sheet imports; the other is reported, never silently merged.
3. **Unmatched names** — reported with the raw name; the row is skipped (never attached to a wrong employee); a re-run after adding a `payroll_name_aliases` row imports it.
4. **Re-running the import** — creates nothing twice (idempotent per `(year, month)`); a month that already has a MIS-computed period is refused.
5. **Variance classification** — a ≤ ₱0.05 difference is `rounding`, larger is `real`; an employee only in one side is `missing_in_mis` / `missing_in_excel`; totals differences are reported too.
6. **`#REF!` and blank cells** — import and variance treat them as 0 without crashing, and say so.

---

## File Structure

| File | Responsibility |
|---|---|
| `app/Services/Payroll/Workbench/PayrollSheetParser.php` | Read one sheet → meta + rows by component code |
| `database/migrations/2026_11_04_100000_add_source_and_variance_runs.php` | `payroll_periods.source`; `payroll_variance_runs` |
| `app/Models/Payroll/PayrollVarianceRun.php` | Model |
| `app/Services/Payroll/Workbench/PayrollHistoryImporter.php`, `app/Console/Commands/PayrollImportHistory.php` | History import |
| `app/Services/Payroll/Workbench/PayrollVarianceService.php` | Compare Excel vs MIS |
| `app/Http/Controllers/Payroll/PayrollVarianceController.php` | Upload + results |
| `resources/js/Pages/Payroll/Variance/Index.vue`, `Workbench/Index.vue` + `Period.vue` (modify), `Layouts/navigation.js` (modify) | UI |

Tests: `tests/Feature/Payroll/{PayrollSheetParserTest,PayrollHistoryImportTest,PayrollVarianceTest,PayrollVarianceHttpTest}.php` plus a shared helper `tests/Support/PayrollWorkbookFactory.php` that builds a synthetic accountant-style workbook.

---

### Task 1: Sheet parser

**Files:** Create `app/Services/Payroll/Workbench/PayrollSheetParser.php`, `tests/Support/PayrollWorkbookFactory.php`; Test `tests/Feature/Payroll/PayrollSheetParserTest.php`

**Interfaces:**
- Produces: `PayrollSheetParser::sheetNames(string $path): array<int,string>`; `parse(string $path, string $sheetName): array{meta: array{payroll_no:?string, year:?int, month:?int, period_label:?string, fund_cluster:?string}, rows: array<int,array{serial:int, name:string, position:?string, section:string, amounts: array<string,float>, gross:float, total_deductions:float, net:float, first_half:float, second_half:float, error_cells:array<int,string>}>, totals: array{gross:float, total_deductions:float, net:float}, unmapped_columns: array<int,string>}`; `monthOf(string $sheetName): ?int` (English month names, ignores a trailing `(2)`).
- `PayrollWorkbookFactory::make(string $path, array $sheets): void` — `$sheets` = `[['title'=>'OCTOBER','payroll_no'=>'2026-10-010','period'=>'OCTOBER 1-31, 2026','layout'=>'oct'|'jan','rows'=>[['name','position','section','basic','pera','lates'=>?, 'bir','gsis'=>?, 'loans'=>['GFAL'=>9634.44,…], 'phic','pagibig'=>200,'coop'=>?, 'landbank'=>?]]]]` — writes the header rows 7–9 (`Serial No.`, `Name`, `Position`, group row 8 with `GSIS`/`PAG-IBIG`, sub-labels in row 9), STAFF/FACULTY section rows, formulas like the real sheet (`=SUM(D11:E11)`, `=D11*0.09`, `=SUM(G11:Z11)`, `=SUM(F11-AA11)`, `=ROUND(AB11/2,2)`), a `GRAND TOTAL` row, and two column layouts (`oct` has CONSO/E-bike/SAFE/Cooperative columns; `jan` does not and puts Pag-IBIG earlier) to exercise column drift.

- [ ] **Step 1: Write failing tests** against factory-built workbooks: `sheetNames` lists the tabs; `monthOf('OCTOBER (2)') == 10` and `monthOf('Notes') === null`; meta parsed from the header (`Payroll No. : 2026-10-010`, period label → month 10 / year 2026); rows carry serial, name, position and the correct STAFF/FACULTY section; amounts map to the right codes in **both** layouts (Review Focus 1: GFAL, MPL under GSIS vs MPL under PAG-IBIG are different codes `GSIS_MPL` / `HDMF_MPL`; Cooperative; SAFE); formula cells are calculated (`=D11*0.09` → 3,488.76; `=ROUND(AB/2,2)` halves); GRAND TOTAL row excluded from `rows` but returned in `totals`; a `#REF!` cell yields 0 and is listed in `error_cells` (Review Focus 6); an unknown header (e.g. `Mystery Fund`) is listed in `unmapped_columns` and does not break the others.
- [ ] **Step 2: Run** `.superpowers/t.sh PayrollSheetParserTest`; expected FAIL.
- [ ] **Step 3: Implement** the parser (load with `IOFactory::createReaderForFile`, `setReadDataOnly(false)`; find the header row by the cell `Serial No.` in column A; build the column map from rows 8–9 per the mapping table, carrying the row-8 group forward; stop at `GRAND TOTAL`; section rows are those with text in B and no serial) and the test factory.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): accountant workbook sheet parser`.

### Task 2: Schema — imported periods and variance runs

**Files:** Create `database/migrations/2026_11_04_100000_add_source_and_variance_runs.php`, `app/Models/Payroll/PayrollVarianceRun.php`; Modify `app/Models/Payroll/PayrollPeriod.php`; Test `tests/Feature/Payroll/PayrollSchemaTest.php` (extend)

**Interfaces:** `payroll_periods.source string(10) default 'mis'` (after `status`; values `mis|import`); `payroll_variance_runs(id, period_id FK cascade, filename string, s3_key string null, sheet_name string, summary json, details json, created_by FK null, created_at)`; `PayrollPeriod::isImported(): bool`; `PayrollPeriod::variance_runs()` relation.

- [ ] **Step 1: Write failing tests**: column and table exist; default `source` is `mis`; `isImported()` true only for `import`.
- [ ] **Step 2: Run** `--filter=PayrollSchemaTest`; expected FAIL.
- [ ] **Step 3: Implement** migration (+`down()`), model, relation, fillable/casts.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): imported-period source and variance run tables`.

### Task 3: History importer and command

**Files:** Create `app/Services/Payroll/Workbench/PayrollHistoryImporter.php`, `app/Console/Commands/PayrollImportHistory.php`; Modify `app/Services/AuditLogPresenter.php` (`payroll_history_imported`); Test `tests/Feature/Payroll/PayrollHistoryImportTest.php`

**Interfaces:**
- Produces: `PayrollHistoryImporter::run(string $path, array $sheetByMonth, bool $apply, ?int $by, ?string $originalName = null): array{months: array<int,array{month:int, sheet:string, payroll_no:?string, rows:int, matched:int, unmatched:array<int,string>, error_cells:int, unmapped_columns:array, skipped_reason:?string, period_id:?int}>, backup: ?string}` — `$sheetByMonth` maps month number → sheet name (default: for each month the **last** sheet whose name maps to it; other duplicates listed in `skipped_reason = 'duplicate sheet X'` — Review Focus 2). For each month: refuse (skip) when a `(year, month)` period already exists (Review Focus 4); match each row with `PayrollMatchService::matchItems` (rows with `unmatched` are skipped and listed — Review Focus 3; `probable` matches import but are listed for review); with `$apply`: copy the workbook to S3 and verify it exists **first**, then in one transaction per month create the period (`source import`, `status closed`, `payroll_no` from the sheet or `HIST-{YYYY}-{MM}`; collisions get a `-H` suffix), lines (serial, section, name, position, user_id, basic, pera, gross, total_deductions, net, first_half, second_half, `salary_source = 'import'`) and amounts (origin `manual`, only non-zero amounts plus every catalogue component present in the sheet), `totals_json`, audit row.
- Command: `payroll:import-history {file : local path or s3:key} {--year=2026} {--month=* } {--sheet=* : MONTH=Sheet name overrides} {--apply}`; prints a per-month table (rows, matched, unmatched names, error cells, unmapped columns); dry-run unless `--apply`.

- [ ] **Step 1: Write failing tests** with factory workbooks (Jan layout + Oct layout + an `OCTOBER (2)` sheet): dry-run writes nothing and reports counts and unmatched names; `--apply` creates closed imported periods with correct per-employee amounts and totals equal to the sheet's GRAND TOTAL; only the chosen October sheet imports (Review Focus 2); an unmatched name is skipped and listed, then after inserting a `PayrollNameAlias` a re-run imports it (Review Focus 3); a second apply creates nothing (Review Focus 4); a month with an existing MIS period is skipped with a reason; the S3 backup object exists before the first period is written (assert with `Storage::fake('s3')` and by forcing a failure after backup); imported lines can't be edited (`PayrollPeriodService::setAmount` throws) and the period reports `isImported()`.
- [ ] **Step 2: Run** `--filter=PayrollHistoryImportTest`; expected FAIL.
- [ ] **Step 3: Implement** importer + command (path argument accepts a local path or `s3:<key>`; for `s3:` stream the object to a temp file under `sys_get_temp_dir()`).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): import 2026 accountant history as read-only periods`.

### Task 4: Variance service

**Files:** Create `app/Services/Payroll/Workbench/PayrollVarianceService.php`; Test `tests/Feature/Payroll/PayrollVarianceTest.php`

**Interfaces:**
- Produces: `PayrollVarianceService::compare(PayrollPeriod $p, array $parsed): array{summary: array{employees_excel:int, employees_mis:int, matched:int, missing_in_mis:int, missing_in_excel:int, rounding:int, real:int, totals: array{excel: array{gross:float,total_deductions:float,net:float}, mis: array{gross:float,total_deductions:float,net:float}, diff: array{gross:float,total_deductions:float,net:float}}}, details: array<int,array{name:string, kind:'rounding'|'real'|'missing_in_mis'|'missing_in_excel', component:?string, label:?string, excel:?float, mis:?float, diff:?float}>}` where `$parsed` is `PayrollSheetParser::parse` output. Employees are matched through `PayrollMatchService` (Excel names → users → the period's lines). `|diff| ≤ 0.05` is `rounding`, otherwise `real`; compared per component and for gross, total deductions and net; a row with no differences produces no details.
- `PayrollVarianceService::record(PayrollPeriod $p, array $result, string $filename, string $sheet, ?string $s3Key, ?int $by): PayrollVarianceRun`.

- [ ] **Step 1: Write failing tests**: identical numbers → zero details; ₱0.01 and ₱0.05 differences are `rounding`, ₱0.06 is `real` (Review Focus 5); an employee only in Excel → `missing_in_mis`, only in MIS → `missing_in_excel`; a differing component yields one detail naming the component code and label; totals diff reported; `#REF!` cells in the Excel counted as 0 (Review Focus 6); `record` stores summary and details and returns the run; names matched through an alias.
- [ ] **Step 2: Run** `--filter=PayrollVarianceTest`; expected FAIL.
- [ ] **Step 3: Implement** (round to centavos with integer arithmetic; component labels from the catalogue).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): MIS vs Excel variance comparison`.

### Task 5: Variance endpoints

**Files:** Create `app/Http/Controllers/Payroll/PayrollVarianceController.php`; Modify `routes/web.php` (inside `payroll.`, before `/{payrollRun}`); Test `tests/Feature/Payroll/PayrollVarianceHttpTest.php`

**Interfaces (routes, all `payroll.variance.*`):** `GET payroll/variance` `index` (period picker + past runs; permission `payroll.reports.view`) · `POST payroll/variance/{period}/compare` `compare` (JSON `{file_base64, filename, sheet?}`; permission `payroll.workbench.edit`; xlsx only ≤ 10 MB, validated by the ZIP/`PK` signature; stores the workbook at `payroll/variance/{payroll_no}-{timestamp}.xlsx` on S3; picks the sheet whose month matches the period when `sheet` is omitted, else returns the sheet names for the user to choose; returns JSON `{run_id, summary}`) · `GET payroll/variance/runs/{run}` `show` (JSON details; `payroll.reports.view`) · `GET payroll/variance/runs/{run}/export.xlsx` `export`.

- [ ] **Step 1: Write failing tests**: guests/forbidden; upload of a factory workbook returns a summary and stores a run and an S3 object; a non-xlsx/oversize/bad-base64 body → 422; a workbook with no sheet for the month returns `choose_sheet` with the names; `show` returns details; `export` returns an xlsx; the Inertia index lists runs.
- [ ] **Step 2: Run** `--filter=PayrollVarianceHttpTest`; expected FAIL.
- [ ] **Step 3: Implement** controller and routes.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): variance upload, results and export endpoints`.

### Task 6: UI — variance page, imported periods

**Files:** Create `resources/js/Pages/Payroll/Variance/Index.vue`; Modify `resources/js/Pages/Payroll/Workbench/Index.vue`, `Period.vue`, `Layouts/navigation.js` ("MIS vs Excel" → `payroll.variance.index`, permission `payroll.reports.view`); Modify `PayrollWorkbenchPresenter::period` (add `source`) and `PayrollWorkbenchController::index` (periods already listed; pass `source`)

- [ ] **Step 1: Variance page**: period select; file picker (xlsx) read with `FileReader.readAsDataURL`, posted as JSON via `axios`; sheet chooser when the server asks; result summary tiles (matched, rounding, real, missing both ways, net total Excel vs MIS vs difference); a details table filterable by kind (real differences first) with the component, Excel value, MIS value and difference; "Download as Excel"; history of earlier runs; mobile cards.
- [ ] **Step 2: Imported periods**: Workbench home cards show an "Imported" chip and a read-only note; `Period.vue` hides the certification panel and compute for `source === 'import'` and shows "Imported from Accounting's Excel — read-only"; the print buttons (blank form, Excel) stay.
- [ ] **Step 3: Verify**: `npm run build` clean; guards pass; browser-preview (project's throwaway harness) of the variance page with a fixture result at desktop and 390 px; remove the fixture afterwards.
- [ ] **Step 4: Commit** → `feat(payroll): variance page and imported-period display`.

### Task 7: Verification and deploy notes

- [ ] **Step 1: Run** `.superpowers/t.sh "Payroll|SalaryBasis|LeaveTardiness"` (all PASS; name any unrelated pre-existing failure), `php -l` on new PHP files, `npm run build` and the guards.
- [ ] **Step 2: Dry-run the real workbook locally** (read-only, never committed): copy `~/Downloads/NEW ACU-SALARIES & PERA PAYROLL 2026 (5).xlsx` into the php container's `/tmp`, run `payroll:import-history /tmp/acu.xlsx` **without** `--apply` against a scratch DB seeded with the users matching the roster if available (otherwise the unmatched list is the deliverable), and report per-month row counts, unmatched names, error cells and unmapped columns to the user; delete the temp copy.
- [ ] **Step 3: Deploy note** for the final report: upload the workbook to S3 by hand (`aws s3 cp … s3://crcmis-mis-storage/imports/payroll/…`), then on prod `payroll:import-history s3:imports/payroll/<file>` dry-run, review unmatched names (add `payroll_name_aliases`), then `--apply`; the November parallel run = compute the November period, then upload Accounting's November sheet on the "MIS vs Excel" page.
- [ ] **Step 5: Commit** any verification fixes; do not push or deploy.

### Task 8 (GATED — do not start until the user says cutover is done): Retire the legacy payroll engine

**Gate:** the user confirms Accounting now runs payroll in the MIS (parallel run accepted). Nothing in this task is started otherwise.

**Files (inventory first):** `app/Http/Controllers/Payroll/PayrollRunController.php`, `PayslipController.php` (run payslips/reports), `app/Services/Payroll/{PayrollService,ReportService}.php`, `app/Models/Payroll/{PayrollRun,PayrollRecord,PayrollAllowance,PayrollDeduction,EmployeeDeductionConfig,AllowanceType}.php` (only those with no live use), their routes (`payroll.index|create|store|show|process|approve|release|cancel|payslip.*|reports.*`), pages `resources/js/Pages/Payroll/{Index,Create,Show}.vue`, nav entries "Payroll Runs" / "Allowance Types", their tests. **Keep:** the cashier upload track, My Payslips, `DeductionComputerService::withholdingTax` (move the TRAIN table into `PayrollRules` and repoint `birHint`), and every database table (expand/contract: tables are dropped in a *later* deploy).

- [ ] **Step 1: Inventory** with `grep -rn` for every class/route name above across `app`, `routes`, `resources`, `tests`, `database/seeders`; list live references (other modules, reports permission `reports.payroll`, HR reports) in the ledger; anything referenced outside the engine stays.
- [ ] **Step 2: Write/adjust tests first**: BIR hint test keeps passing after the tax table moves; a route test asserts the retired URLs 404 and the workbench/cashier/my-payslips routes still resolve.
- [ ] **Step 3: Remove** the dead code, routes, pages and nav entries; move the TRAIN table; keep tables.
- [ ] **Step 4: Run** the whole payroll suites + `npm run build` + guards; expected PASS.
- [ ] **Step 5: Commit** → `chore(payroll): retire the legacy payroll run engine (tables kept)`; ledger the follow-up: "drop legacy tables in a later deploy".

---

## Self-review

- **Spec coverage (§8):** history import (dry-run, idempotent, S3 backup) → T1–T3; parallel run variance report labelling rounding → T4–T6; retire engine after cutover as a separate, user-approved step → T8 (gated); Cashier upload stays as the import path during transition (untouched).
- **Interfaces:** parser output shape is consumed identically by the importer (T3) and variance service (T4); component codes match the Phase 1 catalogue; route names `payroll.variance.*` consistent in T5/T6.
- **Proportion:** interfaces, test lists and pinned rules only.
