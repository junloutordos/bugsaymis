# Payroll Workbench — Design

Date: 2026-11-02 · Status: APPROVED 2026-11-02 · Module: Payroll (`/payroll/*`)
Source analysis: accounting workbook `NEW ACU-SALARIES & PERA PAYROLL 2026 (5).xlsx` (11 monthly sheets, 79 Plantilla employees in Oct 2026), the existing Payroll module, and the HR modules that feed it.

## 1. Intent

Today HR and Accounting prepare the monthly Plantilla payroll in an Excel workbook. About 80% of the inputs are typed by hand every month (BIR, PHIC, Pag-IBIG, every loan, the PERA cut), the columns shift from sheet to sheet, formulas break (`#REF!`), and nothing links the payroll to the DTR/leave data HR already holds. The MIS "Payroll" module does not help: it only ingests the accountant's finished file and emails payslips; its own compute engine (`PayrollRun`/`PayrollRecord`) is dead code (0 rows on prod).

**Goal:** the MIS becomes the place where Plantilla payroll is *prepared, verified, certified, signed/printed and released*, with Accounting keeping final authority over every number. It must look and feel premium and be faster and safer than the spreadsheet, while still producing the exact COA payroll form that gets wet-signed.

### Goals
- A live **Payroll Workbench** replacing the monthly Excel sheet, computing everything that is rule-based and surfacing everything that is not.
- A **Loans & Deductions** module recording every employee loan/recurring deduction with balances, so deductions stop being retyped.
- Configurable **signatories** (by position), **PIN signing**, and a **print mode without digital signature** for COA wet signatures.
- One source of truth for lates/undertime/LWOP shared with HR.
- Remittance schedules per agency; restyled payslips.
- A trial period that proves the MIS matches Accounting's Excel before cutover.

### Non-goals
- COS/JO payroll, bonuses (year-end, mid-year, CNA, cash gift, PEI), hazard pay and other benefits — **later phases** (user decision).
- Automating BIR withholding tax: the accountant's figure is authoritative (a computed *hint* is shown).
- Replacing GSIS/Pag-IBIG/PhilHealth remittance filing (we produce schedules, not file them).
- Real salary-grade/step tranche management (Salary Basis stores the employee's current rate; tranches stay out of scope).

### Anti-goals (failure even if it "works")
- Accounting cannot override a number, or an override is not visible and logged.
- A closed/certified payroll can change silently.
- The printed form differs from the form COA is used to.
- A deploy breaks the running payroll (blue-green: additive migrations only).
- Generic "AI template" look; the module must follow the existing Atlas blue design (minimal, indigo/blue dominant, status colors only for real status; PDF documents: no purple/indigo).

## 2. What the workbook does (verified)

One sheet per month. Header: entity (PSHS Caraga Region Campus), Fund Cluster `01101101`, Payroll No. (`2026-10-010`), period. Sections STAFF then FACULTY, serial numbers continuous, GRAND TOTAL row.

| Column | Rule in the sheet | Workbench rule |
|---|---|---|
| Basic (Salaries & Wages-Regular) | typed | from Salary Basis |
| PERA | `=2000` or `=2000-x` (x typed) | ₱2,000 minus PERA cut (§4.3) |
| Gross | `SUM(Basic:PERA)` | same |
| Tardiness/LAWOP | `ROUND(basic/22/8/60*minutes,2)`, sometimes `+ manual`, or `basic/22*days` | posted HR Lates & Undertime deduction + LWOP leave days (§4.2) |
| BIR withholding | typed | manual, with computed hint |
| GSIS RLIP EE | `basic*0.09` | `basic × 9%` |
| GSIS loans | typed: Pol., Emergency/Cal., GFAL, Conso, E-bike, MPL, CPL, MPL Lite | Loans ledger |
| Pag-IBIG | EE share typed (₱200); loans typed: MP2, MPL, Calamity, SAFE, HLF | EE share rule + Loans ledger |
| Cooperative, Landbank | typed | Loans ledger |
| PHIC EE share | Jan–Feb `basic*5%/2`, later typed (≈2.5%, capped ₱2,500) | `2.5% × clamp(basic, 10,000, 100,000)`, overridable |
| Total deductions / Net | `SUM(G:Z)` / `F − AA` | same |
| 1st half / 2nd half | `ROUND(net/2,2)` / `net − 1st` | same |

Bottom of sheet (box letters as printed on the form): **A** *Certified: services duly rendered* — two signers side by side, the HRMO (Flora Mae O. Tormento, AO-V/HRMO Designate) and the Supervising Administrative Officer (Charity S. Romano, SAO); **B** *Certified: supporting documents complete and proper, and cash available* in the amount of the net total — Accountant (Celona Jane T. Cuenca, Accountant II); **C** *Approved for payment* — Director (Melba C. Patacsil, PhD, Director III); **D** *Certified: each employee whose name appears on the payroll has been paid* — Admin. Officer III/Cashier II (Nelly B. Rusiana); **E** accounting entries: ORS/BURS No., JEV No. and dates. Also printed: amount in words, and the note *"PERA and LAWOP computation shall be based on previous month's attendance."* The names are starting values only; slots are configurable (§7). Default signing order: A (both signers) → B → C → D (at payment); E is data entry, not a signature.

Observed drift: columns CONSO LOAN, E-bike, SAFE and Cooperative were inserted at different times; helper columns `Gross/2…PHIC/2` are empty with `#REF!` cells; `OCTOBER (2)` is a manual save-as without one employee. Employees join/leave mid-year (Oct: two additions).

## 3. Current system and feeders

### 3.1 Existing Payroll module (to be restructured)
- **Cashier upload track (real):** `PayrollCashierController` + `PayrollParserService` ingest CSV/Excel → `payroll_batches`/`payroll_items` (fixed columns per deduction), match names to users, per-employee payslip email, 2-pass (1st/2nd half) sending, resend, audit CSV. Payslip PDFs via `PayslipService`/`PayrollPdfService`; employees see `My Payslips`.
- **Old engine (dead):** `PayrollRun`, `PayrollRecord`, `PayrollService`, `DeductionComputerService` (11% GSIS, ₱100 Pag-IBIG, TRAIN tax table), `AllowanceType`, `EmployeeDeductionConfig`. 0 rows on prod; no salary source.

### 3.2 HR modules
- **Lates & Undertime** (`LeaveTardinessService`, `/hr/leave-credits/tardiness`): monthly per-employee deductions from DTR minutes; totals minutes then converts once via **CSC Table IV**. Track A (Plantilla Non-Teaching, SSD/CID chiefs): VL first, shortfall → LWOP. Track B (all other Plantilla Teaching, no VL): all minutes LWOP, in pesos. `salary_deduction_amount = lwop_days × round(monthly_salary / 22, 2)`; statuses draft/posted/voided with revisions. Its salary resolver currently reads `payroll_items` (loop to break). Spec states it is "deliberately not fed" to payroll — this design reverses that on purpose, one-way (payroll reads posted rows).
- **DTR** (`dtr_records`): `late_minutes`, `undertime_minutes` (gate-pass undertime already included), `attendance_status`, `is_locked`, `is_posted`, travel flag, `leave_application_id`.
- **Leave** (`leave_applications.is_without_pay`, synced into DTR) → LWOP days.
- **Gate pass** (`GatePass`): already folded into DTR minutes; no separate feed.
- **Employees** (`users`, `employee_profiles`): `emp_category`, `position`, `status`, division/office; profile has `monthly_rate`, SG/step, TIN, GSIS BP no., PhilHealth no., Pag-IBIG MID, bank/ATM numbers, `step_increment_date`, `appointment_date`, `is_on_plantilla`.
- **Service Records** (Aug 2026): effective-dated salary/SG/step, appointment/separation, LWOP periods — **empty on prod** (user, 2026-11-02), so not used in Phase 1.
- **Hazard report**, **Travel**: out of scope now (hazard pay is a later phase).

## 4. Decisions (made with the user, 2026-11-02)

1. **Hybrid source of truth.** MIS computes and flags; Accounting verifies/overrides; Excel import stays during transition.
2. **Who edits.** Both HR and Accounting can enter/edit. A Loans & Deductions module records all employee loans.
3. **Signatories** are configurable by position; **PIN signing** is used; the form can be **printed without digital signature** for COA wet signatures.
4. **Tardiness rule:** HR Lates & Undertime (CSC Table IV) figures are the single source for the salary deduction *and* the PERA cut. Centavo differences vs the old sheet are labelled "rounding" in the variance report.
5. **Scope:** Plantilla monthly salary + PERA now. Bonuses, hazard pay, COS/JO later.
6. **Phase order:** Workbench → Certification/print/loans → Migration/cutover.
7. **PERA (DBM rules):** PERA is reduced only for LWOP. Track A (VL covers late minutes) → cut only on the LWOP shortfall. Track B teaching staff (no VL) → all late/undertime minutes are LWOP, so all are cut.
8. **Service Records empty →** Salary Basis record per employee seeded from latest `payroll_items` salary.

### 4.1 Computation rules
- `basic` = Salary Basis monthly rate, prorated for mid-month hire/separation/rate change by effective dates on a **working-day basis** (user decision 2026-11-02): `basic × working days employed ÷ working days in the month`, working days = Monday–Friday of that month, holidays counted as paid working days (my call; the accountant may override the day count on a row).
- `gross = basic + PERA`; `PERA = 2000 − pera_cut` (PERA amount configurable, default ₱2,000).
- `pera_cut = lwop_days × PERA ÷ 22`, using the same `lwop_days` as the salary deduction (so Track A VL-covered minutes never cut PERA).
- GSIS RLIP EE = `9% × basic` (the sheet's `D*0.09`; the full-basic rule, not net of LWOP). The old engine's extra GSIS Life 2% is not part of the sheet and is not reproduced.
- PHIC EE = `2.5% × clamp(basic, 10,000, 100,000)`, rounded to centavos; overridable (the sheet has manual deviations).
- Pag-IBIG EE share default ₱200 (configurable).
- BIR: manual; hint from the TRAIN monthly table on `taxable = gross − tardiness − GSIS − PHIC − Pag-IBIG` (existing `DeductionComputerService::withholdingTax`). The hint never auto-fills silently; one click applies it.
- Loans/recurring: from the Loans ledger (§6).
- `total_deductions = tardiness/LAWOP + BIR + GSIS + all loans + Pag-IBIG + PHIC` (no PERA cut here; the cut is already in gross).
- `net = gross − total_deductions`; `1st half = ROUND(net/2, 2)`; `2nd half = net − 1st half`.
- All money is stored as decimal(12,2); computation uses integer centavos or bcmath, never floats.

### 4.2 Lates/LWOP input rule
For period month M (e.g. Oct payroll), the *previous month's* attendance (M−1, e.g. Sep) is used, as the sheet's note states: payroll reads the **posted** `leave_tardiness_deductions` row for (user, M−1) and takes `salary_deduction_amount` and `lwop_days`. Plus LWOP days from approved `is_without_pay` leave in M−1 if not already counted by the DTR (builder to verify de-duplication; see §10). Unposted/draft/voided-without-replacement → the row shows "Lates & Undertime not posted" and the workbench cannot be certified until HR posts or the accountant overrides with a reason. A configurable **go-live period** exists (the first period computed by the MIS) so earlier months are never recomputed.

### 4.3 Salary Basis
New per-employee effective-dated record (`monthly_rate`, `salary_grade`, `salary_step`, `effective_from`, `source`, `note`, edited_by). Seeded once from each Plantilla employee's latest `payroll_items.basic_salary` (monthly-salary upload) — idempotent, dry-run first. Lookup order per row: Salary Basis effective on the period → `employee_profiles.monthly_rate` → latest `payroll_items` → manual entry on the row; the source is shown on every row. HR/Accounting edit Salary Basis with a required reason; every change is logged. `EmployeeMonthlySalaryResolver` (used by Lates & Undertime) is repointed to the same lookup so HR and Payroll can never disagree on the rate.

## 5. Phase 1 — Payroll Workbench

### 5.1 Concepts
- **Payroll Period** (`payroll_periods`): year, month, `payroll_no` (format `YYYY-MM-NNN`, sequence configurable, editable), `fund_cluster` (default `01101101`), `ors_burs_no`, `jev_no`, `status`, `attendance_month` (M−1), totals snapshot, locked_at. One *active* period per month (a "revision" mechanism replaces `OCTOBER (2)` save-as: a certified period is reopened only through a logged reopen with reason, or superseded by a new revision).
- **Component catalogue** (`payroll_components`): `code`, `label`, `kind` (earning/deduction), `group` (Compensation, Statutory, GSIS loans, Pag-IBIG loans, Others), `calc` (`salary`, `fixed`, `percent`, `lates_feed`, `loan`, `manual`), sort order, `printable_column` order, `active`, `maps_to_item_column` (nullable link to the existing `payroll_items` column for payslip/back-compat). New loan types are rows, not migrations or column shifts. Seeded with the 24 columns of the October sheet.
- **Period lines** (`payroll_period_lines`): one per (period, employee), snapshotting identity (name, position, section STAFF/FACULTY, serial), `basic`, `pera`, `gross`, totals, `net`, half amounts, salary source, attendance references, flags.
- **Line amounts** (`payroll_line_amounts`): (line, component) → amount, `origin` (`auto`, `feed`, `ledger`, `manual`, `override`), `auto_value` retained when overridden, `note`.
- **Roster rule:** users with `emp_category` in (Plantilla Teaching, Plantilla Non-Teaching) and status not inactive, plus users with an effective separation inside the period; STAFF = Non-Teaching, FACULTY = Teaching; name ordering as in the sheet. Add/remove an employee manually with reason. Mid-period hires/separations are flagged and prorated.

### 5.2 Workbench screen
- **Payroll home:** period cards for the year (status stepper, headcount, gross/deductions/net), "Start October payroll" action, KPI strip, flag count, quick links (Loans, Signatories, Reports).
- **Grid:** sticky Serial/Name/Position, column groups (Compensation · Statutory · GSIS loans · Pag-IBIG loans · Others · Net) collapsible, STAFF/FACULTY sections with subtotals, pinned grand-total bar, inline edit with keyboard navigation (Enter/Tab/arrows), origin dots on cells (auto/feed/ledger/manual/override), search + section/flag filters.
- **Row drawer ("why this number"):** formula, inputs and sources per component; DTR minutes with day-by-day lines, linked Lates & Undertime row, leave without pay, Salary Basis source, loan entries, change history, override with reason.
- **Flags:** new hire/separation, missing salary, Lates & Undertime not posted, DTR month not locked, negative/very low net, month-over-month gross or net change over a configurable threshold, loan ending/ended, loan ledger deduction not applied, manual override present, name not matched.
- **Compute:** "Compute/Refresh" recomputes only `auto`/`feed`/`ledger` cells and never touches `manual`/`override` cells; refresh shows a diff before applying.
- **Mobile:** read-only summary + payslip view (the grid is desktop; phone shows employee cards).

### 5.3 Period gates
Compute requires the previous month's DTR locked and that month's Lates & Undertime batch posted; otherwise a warning with an HR-permission override (reason logged), mirroring the Lates & Undertime posting guard.

## 6. Phase 2 — Loans & Deductions module

- **Loan** (`payroll_loans`): employee, `lender` (GSIS, Pag-IBIG, Landbank, Cooperative, Other), `component_id` (loan type from the catalogue), `reference_no`, `principal`, `monthly_amortization`, `term_months`, `start_period`, `end_period`, `opening_balance` (nullable = unknown), `balance`, `status` (active/paused/completed/cancelled), notes, created_by/updated_by.
- **Ledger** (`payroll_loan_entries`): per period actual deduction, posted when a payroll period is *released*, decreasing `balance`; unposted entries visible as "scheduled". Loans auto-complete at balance 0 or past `end_period`, with a flag the month before.
- **Screens:** employee ledger (all loans, balances, history), lender-wise list, "ending soon", add/edit/pause/stop, bulk import from an existing payroll sheet (October amortizations become opening entries with unknown balance), audit trail. HR and Accounting both can edit; every change is logged with actor and before/after.
- **Employee view:** each employee sees their own loans on My Payslips.
- `employee_deduction_configs` is superseded by this module.

## 7. Phase 2 — Certification, signing, print, reports

- **Signatory slots** (`payroll_signatory_slots`): slot code (A1, A2, B, C, D — box A has two signers), label (e.g. "Certified: Services duly rendered"), signing order, `resolver` (`position` | `role` | `user`), designation text printed under the name, optional OIC/acting override with dates; configurable by Admin/HR (`payroll.signatories.manage`). Starting values per §2. Names print from a **snapshot** taken at certification (reuse `SignatorySnapshot`), so later changes never rewrite past payrolls.
- **Workflow:** `draft → computed → in certification → approved → paid/released → closed`. Each slot signs in order with **PIN** through `DigitalSignatureService` (signature image + QR verification); "Box D (cashier: each employee paid) is signed at payment; box E (ORS/BURS, JEV) is data entry by Accounting. Edits are blocked once the first slot signs; a reopen invalidates signatures (logged, reason required).
- **Print without digital signature:** every printout offers *with e-signatures* or *blank signature lines* (wet-ink for COA), selectable at any status. An uploaded scan of the wet-signed form is stored on the period (base64 JSON upload → S3, never multipart) as the filed copy.
- **Exact COA form:** PDF (mPDF, `sys_get_temp_dir()` tempDir) and Excel of the payroll in the sheet's layout (header, STAFF/FACULTY, 24 columns from the catalogue, grand total, certification boxes A–E, amount in words, ORS/BURS, JEV, note line). Letterhead follows the existing print letterhead trick; document design rule: no purple/indigo.
- **Reports:** payroll register, deductions register, remittance schedules per agency (GSIS RLIP/loans, Pag-IBIG EE/MP2/loans, PHIC, BIR, Cooperative, Landbank), variance report (§8).
- **Payslips:** existing payslip email/PDF and My Payslips are kept, fed from period lines; sending uses the existing 1st-half/2nd-half flow. Visual restyle only.

## 8. Phase 3 — Migration and cutover

- **History import:** import the 2026 monthly sheets (Jan–Oct) as read-only historical periods (idempotent, dry-run first, S3 backup of the source workbook).
- **Parallel run:** for at least one cycle the MIS computes the period while Accounting keeps its Excel; a **variance report** (MIS vs uploaded Excel) lists every difference per employee/component, labelling pure rounding vs real differences. Cutover happens only when the user says so.
- **Retire** the dead `PayrollRun/Record/PayrollService/DeductionComputerService` engine and its routes/views after cutover (separate, user-approved step). Cashier upload stays as the import path during transition.

## 9. Constraints and conventions
- Laravel 12 / Vue 3 `<script setup>` JS / Inertia 2 / Tailwind; controllers thin, logic in `app/Services/Payroll/*`; routes named under `payroll.*`; permissions `module.submodule.action` (e.g. `payroll.workbench.view|edit`, `payroll.loans.manage`, `payroll.signatories.manage`, `payroll.certify`, `payroll.reports.view`); Administrator bypass; seeder for new permissions run on prod.
- **Blue-green migrations:** additive only (new tables, nullable columns). `payroll_items` columns stay; nothing is dropped or renamed in these deploys.
- Files: base64 JSON, `Storage::disk('s3')`, proxy route to serve; no multipart.
- Dates `Carbon::parse()`; `en-PH` formatting; ₱ currency; all lists use PerPage/PaginationControl; confirm dialogs use the tiered confirm component (no native `confirm()`); `useSubmit` composable for non-Inertia submissions; `SearchInput` for server-side search; guards `check:actions`, `check:pagination`, `check:confirms` must pass.
- UI polish, not redesign by gimmick: Atlas blue, no gradient text, no glassmorphism badges, no generic microcopy.
- Audit: every manual change, override, reopen, certification, post and loan edit goes through `AuditLogger` with a plain-language `AuditLogPresenter` phrase.
- Sensitive-data handling: payroll data is confidential; employees see only their own payslips and loans; workbench/loans visible only to permitted roles; no payroll file stays in the repo working tree.
- Tests (TDD): rule unit tests (GSIS, PHIC clamp, PERA cut Track A vs B, proration, half-split rounding), feature tests for gates, overrides surviving refresh, certification order/PIN, wet-sign print, loan balance posting/auto-stop, roster, permissions; a golden-file test that recomputes the October 2026 sheet and expects equality within rounding.

## 10. Left to the builder / open items (builder may decide unless marked)
- Exact table/column names, indexes, and the shape of the grid component (virtualization if 80 rows × 25 columns is slow).
- De-duplication of LWOP-leave days versus DTR minutes (verify how `is_without_pay` leave appears in `dtr_records.attendance_status` and in the Lates & Undertime workbench before counting twice) and treatment of unexcused full-day absences (today Accounting adds these by hand: `basic/22*days + manual`).
- Payroll No. sequence format and reset rule.
- Production seeding command for Salary Basis (dry-run default, S3 backup, ECS-exec recipe) and for the signatory slots.
- The PERA cut / Table IV rounding is fixed by decision; PHIC clamp bounds and Pag-IBIG share default are configurable settings (no hard-coding).
- Decided 2026-11-02: the Director cannot sign while Lates & Undertime rows are unposted; only the Administrator and the Accountant slot holder can reopen a certified period (reason required, signatures voided). The first parallel-run (go-live) month is **November 2026**; October stays in Accounting's Excel and is imported as history.
