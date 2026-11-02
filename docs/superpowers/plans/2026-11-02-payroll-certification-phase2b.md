# Payroll Certification, Signing, Print & Reports (Phase 2B) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Take a computed payroll through configurable position-based certification with PIN signing, print the exact COA payroll form (with e-signatures or blank for wet ink), file the wet-signed scan, produce statutory remittance schedules, and release the payroll (posting loan payments and feeding the existing payslip email flow).

**Architecture:** Signatory *slots* (A1, A2, B, C, D) are configured by position/role/user with acting overrides and resolved at submission into immutable snapshots. A `PayrollCertificationService` runs a status machine (`computed → in_certification → approved → paid → closed`) where each slot signs in order through `DigitalSignatureService` with the signer's own PIN; edits are blocked once certification starts and a logged reopen voids signatures. A Blade view rendered by mPDF (legal landscape) produces the form in two modes; an Excel export mirrors the sheet. Reports reuse the period lines. Release posts loan payments (Phase 2A) and bridges the period to a `PayrollBatch` + `payroll_items` so the existing payslip e-mail flow keeps working.

**Tech Stack:** Laravel 12 / PHP 8.4, mPDF 8, PhpSpreadsheet + Maatwebsite Excel, Vue 3 `<script setup>` JS + Inertia 2 + Tailwind 3, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-02-payroll-workbench-design.md` §7, §4 decisions 3 and 7 (Director cannot sign while Lates & Undertime rows are unposted; only Administrator and the Accountant slot holder may reopen a certified period, reason required, signatures voided). Builds on Phase 1 (done) and Phase 2A (`2026-11-02-payroll-loans-phase2a.md`; `PayrollLoanService::postPeriod`).

## Global Constraints

- All Phase 1 constraints apply (additive migrations with `down()`; no bcmath — integer-centavo math; thin controllers; services in `app/Services/Payroll/Workbench/`; `AuditLogger::log` + `AuditLogPresenter::PHRASES` for every mutation; no native `confirm()`; `useSubmit`; guards `check:actions|pagination|confirms`; Atlas blue UI; documents: **no purple/indigo, no AI-template look**; stage by path; never push/deploy; tests via `.superpowers/t.sh`).
- **Files:** base64-in-JSON uploads only (Cloudflare WAF blocks multipart); store with `Storage::disk('s3')` (never `public`); serve through an authenticated proxy route, never an S3 URL. mPDF `tempDir` = `sys_get_temp_dir()`.
- **Signing:** PIN signing is **required** for payroll (`DigitalSignatureService::assertSigningPin($user, $pin, true)` — the signer must have their own PIN); the signer must be the resolved holder of the slot at signing time (or the acting override). Records: `DigitalSignatureService::sign(signer, signableType, signableId, documentTitle, contentToHash, metadata)` with `signableType = PayrollPeriod::class`; `contentToHash` = a stable hash of the period's numbers (payroll no., headcount, gross, deductions, net, per-line nets) so a later change invalidates trust.
- **Slots (spec §2):** A1 *HRMO* and A2 *SAO* (both certify "Services duly rendered"), B *Accountant* (certifies supporting documents and cash available in the net total), C *Director* (approves for payment), D *Cashier* (certifies each employee paid; signed at payment). Box E (ORS/BURS No., JEV No., dates) is data entry, not a signature. Default order: A1, A2 (either order), then B, then C, then D. Starting holders, as **position strings only** (no user ids): `AO-V/HRMO Designate`, `SAO`, `Accountant II`, `Director III`, `Admin. Officer III/Cashier II`.
- **Statuses:** `draft` (not yet computed) · `computed` · `in_certification` · `approved` (C signed) · `paid` (D signed) · `closed`. `isEditable()` stays true only for `draft|computed` (Phase 1) — certification starts by an explicit *Submit for certification*.
- **Print modes:** `signed` (e-signature images + QR verification) and `blank` (empty signature lines for wet ink) — both available at any status; blank never shows signatures even when they exist.
- **Amount in words:** Philippine pesos, e.g. `Two Million Three Hundred Sixty Four Thousand and Six Hundred Forty Two Pesos and 34/100 only` (net total, ₱).
- **Permissions:** `payroll.signatories.manage` (configure slots), `payroll.certify` (see the certification panel; signing authority comes from being the slot holder), `payroll.reports.view` (reports, prints, scan download), `payroll.workbench.edit` (submit, record ORS/JEV, upload the scan, release). Roles: HR + Payroll Officer get view/edit/reports; `payroll.signatories.manage` → Administrator/HR. Seeder `PayrollCertificationPermissionSeeder` (prod seeding is manual).

## Review Focus

1. **Signing out of order / by the wrong person / without a PIN** → 422 with a plain reason; nothing is recorded.
2. **Editing after submission** → every Phase 1 edit endpoint refuses with "period is in certification".
3. **Reopen** → requires Administrator or the Accountant slot holder + reason; marks all signatures voided; status returns to `computed`; audit row; the voided signatures still print as history but never as valid.
4. **Director signing with unposted Lates & Undertime** → blocked with the gate message.
5. **Slot holder changed after submission** → the printed names come from the snapshot taken at submission, not the live user.
6. **Wet-signed scan** → only PDF/JPEG/PNG up to 10 MB accepted, stored on S3, only readable through the authenticated proxy; a second upload replaces the pointer but keeps the old file.
7. **Release twice / release before D signed** → refused; loan payments post once.

---

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/2026_11_03_200000_create_payroll_certification_tables.php` | slots, signatures, events + additive period columns |
| `app/Models/Payroll/{PayrollSignatorySlot,PayrollPeriodSignature,PayrollPeriodEvent}.php` | Models |
| `app/Services/Payroll/Workbench/PayrollSignatoryService.php` | Slot config, holder resolution, snapshots |
| `app/Services/Payroll/Workbench/PayrollCertificationService.php` | Status machine, signing, reopen, release |
| `app/Services/Payroll/Workbench/PayrollAmountInWords.php` | Pesos in words (pure) |
| `app/Services/Payroll/Workbench/PayrollFormPdfService.php`, `resources/views/payroll/workbench/form.blade.php` | COA form PDF, two modes |
| `app/Exports/PayrollFormExport.php` | Excel mirror of the form |
| `app/Services/Payroll/Workbench/PayrollRemittanceService.php`, `app/Exports/PayrollRemittanceExport.php` | Agency schedules |
| `app/Services/Payroll/Workbench/PayrollReleaseService.php` | Post loans + bridge to `PayrollBatch`/`payroll_items` |
| `app/Http/Controllers/Payroll/{PayrollCertificationController,PayrollSignatoryController,PayrollReportController}.php` | HTTP layer |
| `database/seeders/PayrollCertificationPermissionSeeder.php` | Permissions |
| `resources/js/Pages/Payroll/Workbench/Components/CertificationPanel.vue`, `Pages/Payroll/Signatories/Index.vue`, `Pages/Payroll/Reports/Index.vue`, `Period.vue` (modify), `Layouts/navigation.js` (modify) | UI |

Tests: `tests/Unit/Payroll/PayrollAmountInWordsTest.php`; `tests/Feature/Payroll/{PayrollSignatoryTest,PayrollCertificationTest,PayrollFormPdfTest,PayrollRemittanceTest,PayrollReleaseTest,PayrollCertificationHttpTest}.php`.

---

### Task 1: Amount in words (pure)

**Files:** Create `app/Services/Payroll/Workbench/PayrollAmountInWords.php`; Test `tests/Unit/Payroll/PayrollAmountInWordsTest.php`

**Interfaces:** Produces `PayrollAmountInWords::pesos(float $amount): string` — `2364642.34 → "Two Million Three Hundred Sixty Four Thousand and Six Hundred Forty Two Pesos and 34/100 only"`.

- [ ] **Step 1: Write failing tests**: `2364642.34` (exact string above); `1.00 → "One Peso and 00/100 only"`; `100.50 → "One Hundred Pesos and 50/100 only"`; `0 → "Zero Pesos and 00/100 only"`; `1000000 → "One Million Pesos and 00/100 only"`; `21000.05`; `101.01`; negative amounts → prefix `Negative `. (Pick one "and" style and pin it with these exact strings: "…Thousand and Six Hundred…" only where the sheet shows it; otherwise standard — write the expected strings once and make them all agree.)
- [ ] **Step 2: Run** `.superpowers/t.sh PayrollAmountInWordsTest`; expected FAIL.
- [ ] **Step 3: Implement** with integer centavos (no floats for the split).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): amount in words`.

### Task 2: Schema, models, signatory slots

**Files:** Create migration `2026_11_03_200000_create_payroll_certification_tables.php`, the three models, `PayrollSignatoryService`; Modify `app/Services/AuditLogPresenter.php`; Test `PayrollSignatoryTest`

**Interfaces:**
- Tables: `payroll_signatory_slots(id, code string(4) unique [A1,A2,B,C,D], box string(2), label, designation, resolver string(10) [position|role|user], resolver_value string, acting_user_id FK null, acting_from date null, acting_to date null, sign_order tinyint, is_active bool)` — seeded in the migration with the five slots and the starting position strings (Global Constraints). `payroll_period_signatures(id, period_id FK, slot_code, user_id FK null, name_snapshot, position_snapshot, designation_snapshot, digital_signature_id FK null→digital_signatures, signed_at null, voided_at null, void_reason null, timestamps)` (rows created at submission; unique `(period_id, slot_code)` among non-voided via a nullable `voided_at` + composite index, not a DB unique). `payroll_period_events(id, period_id FK, event string, by_user_id FK null, reason null, meta json null, created_at)`. Period additive columns: `submitted_at, approved_at, paid_at, closed_at (timestamps null)`, `wet_scan_path string(500) null`, `wet_scan_uploaded_at null`, `ors_date date null`, `jev_date date null`.
- `PayrollSignatoryService::holder(PayrollSignatorySlot $slot, Carbon $on): ?User` — acting override (within its dates) wins; else `position` → active user whose `position` equals `resolver_value` (case-insensitive, trimmed, status ≠ inactive; if several, the one with `emp_category` Plantilla first, then lowest id); `role` → active user with that role; `user` → that id. `update(PayrollSignatorySlot, array, ?int $by)` audited. `snapshotFor(PayrollPeriod, Carbon $on): array` returns per-slot `[code, user, name, position, designation]` (name formatted via the project's formal-name helper if one exists, else `name`).
- [ ] **Step 1: Write failing tests**: migration seeds exactly five slots A1,A2,B,C,D with the starting strings and correct `sign_order`; holder by position (case/space-insensitive) finds the user; inactive user ignored; two matches prefer Plantilla then lowest id; acting override wins only inside its dates; role and user resolvers; `update` is audited; unresolved slot → `null`.
- [ ] **Step 2: Run** `--filter=PayrollSignatoryTest`; expected FAIL.
- [ ] **Step 3: Implement** migration (+`down()`), models, service, audit phrases (`payroll_signatory_updated`, `payroll_submitted`, `payroll_signed`, `payroll_reopened`, `payroll_released`, `payroll_scan_uploaded`, `payroll_closed`).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): signatory slots and certification schema`.

### Task 3: Certification service — submit, sign, reopen

**Files:** Create `app/Services/Payroll/Workbench/PayrollCertificationService.php`; Modify `PayrollPeriodService`, `PayrollComputeService` (reject edits when not editable — already via `isEditable`, assert the message); Test `PayrollCertificationTest`

**Interfaces:**
- Consumes: `PayrollSignatoryService`, `DigitalSignatureService`, `PayrollGateService`, `SignatorySnapshot`.
- Produces:
  `submit(PayrollPeriod $p, ?int $by): PayrollPeriod` — only from `computed`; requires no `error`-severity flags (`missing_salary`, `negative_net`) and at least one line; takes the holder snapshot (one `payroll_period_signatures` row per active slot, plus immutable `SignatorySnapshot` rows keyed to the period) and fails if a slot has no holder (`PayrollCertificationException` naming the slot); sets `in_certification`, `submitted_at`, event + audit.
  `nextSlots(PayrollPeriod $p): array<int,string>` — slot codes allowed to sign now (A1/A2 together; B after both A; C after B; D after C).
  `sign(PayrollPeriod $p, string $slotCode, User $signer, ?string $pin): PayrollPeriodSignature` — enforces: status, order, signer = the snapshotted holder (or their acting override), PIN required and verified (Review Focus 1), Director slot C blocked while the gate reports `lates_unposted` (Review Focus 4); records a `DigitalSignature`; C signed → status `approved` + `approved_at`; D signed → `paid` + `paid_at`.
  `reopen(PayrollPeriod $p, User $by, string $reason): PayrollPeriod` — only Administrator (`isSuperAdmin()`) or the holder of slot B; reason ≥ 5 chars; voids every signature row (`voided_at`, `void_reason`), status `computed`, clears `submitted_at/approved_at/paid_at`, event + audit (Review Focus 3). Refused after `closed`.
  `contentHash(PayrollPeriod): string` (sha256 of payroll no., totals and each line's id+net).
  `class PayrollCertificationException extends RuntimeException`.

- [ ] **Step 1: Write failing tests**: `submit` happy path snapshots five holders; submit with an unresolved slot names it; submit with a `negative_net` line refused; edits (setAmount/compute) after submit throw the period-not-editable error (Review Focus 2); A1 and A2 may sign in either order but B before both A refused; wrong user refused; missing PIN, wrong PIN, and a user without a PIN set all refused with nothing recorded; correct PIN records a signature with the hash; C blocked while a line has unposted lates, allowed after posting; C → `approved`, D → `paid`; reopen by a random HR user refused, by Administrator or the Accountant holder allowed, voids all signatures and returns to `computed`; reopening a closed period refused; a holder changed after submit does not change who may sign.
- [ ] **Step 2: Run** `--filter=PayrollCertificationTest`; expected FAIL.
- [ ] **Step 3: Implement** the service (DB transaction per transition; use `AuditLogger` with the Task 2 phrases).
- [ ] **Step 4: Run** `--filter="Payroll"`; expected all PASS.
- [ ] **Step 5: Commit** → `feat(payroll): certification workflow with PIN signing and reopen`.

### Task 4: COA form PDF (two modes)

**Files:** Create `app/Services/Payroll/Workbench/PayrollFormPdfService.php`, `resources/views/payroll/workbench/form.blade.php`; Test `PayrollFormPdfTest`

**Interfaces:** Produces `PayrollFormPdfService::render(PayrollPeriod $p, string $mode): string` (PDF bytes; `$mode` ∈ `signed|blank`, otherwise `InvalidArgumentException`) and `html(PayrollPeriod $p, string $mode): string` (the Blade output, for tests). Layout (read the existing `resources/views/coa/pdf.blade.php` and `PayrollPdfService` first and follow their letterhead/mPDF pattern; mPDF `format => [216, 330]` legal landscape, `tempDir => sys_get_temp_dir()`): header (PAYROLL; "For the period {MONTH} 1–{last day}, {year}"; Entity Name; Fund Cluster; Payroll No.), serial/name/position and the catalogue columns grouped like the sheet (Compensations → Deductions → Net pay with 1–15 and 16–31), STAFF then FACULTY sections, GRAND TOTAL row, boxes A (two signers), B (with the net amount in figures and words via Task 1), C, D, and E (ORS/BURS No., JEV No., dates), and the note *"PERA and LAWOP computation shall be based on previous month's attendance."* Names/positions come from the signature snapshots when the period has been submitted, else from the live slot holders. `signed` mode shows each valid signature image (`DigitalSignatureService::getSignatureDataUri`) and a verification QR + footer from `documentFooter`; `blank` mode prints empty lines only (never a signature, even if signed); voided signatures never print as valid.

- [ ] **Step 1: Write failing tests** on `html()`: header strings; every active component label appears; STAFF before FACULTY with all employee names and a GRAND TOTAL matching the period totals (peso-formatted `en-PH`); the amount in words string for the net total; box labels A–E and the note; `blank` mode contains no `<img` signature and no QR even after all slots signed; `signed` mode contains the signer names and a signature `<img` when signed and a verification URL; voided signatures absent from `signed`; names come from snapshots after the holder changes (Review Focus 5); `render()` returns bytes starting with `%PDF`; invalid mode throws.
- [ ] **Step 2: Run** `--filter=PayrollFormPdfTest`; expected FAIL.
- [ ] **Step 3: Implement** view + service (a compact table with fixed column widths and `font-size:6.5pt`; no purple/indigo; plain black/grey rules).
- [ ] **Step 4: Run**; expected PASS. Then render a sample PDF to the scratchpad, convert with `pdftoppm -png`, and look at it (fits on one page width, nothing clipped).
- [ ] **Step 5: Commit** → `feat(payroll): COA payroll form PDF with signed and blank modes`.

### Task 5: Excel form and remittance schedules

**Files:** Create `app/Exports/PayrollFormExport.php`, `app/Services/Payroll/Workbench/PayrollRemittanceService.php`, `app/Exports/PayrollRemittanceExport.php`; Test `PayrollRemittanceTest`

**Interfaces:**
- `PayrollFormExport(PayrollPeriod)` — Maatwebsite export mirroring the sheet's layout (title rows, STAFF/FACULTY, catalogue columns, totals, certification text).
- `PayrollRemittanceService::schedule(PayrollPeriod $p, string $agency): array{agency:string, rows: array<int,array{name:string, ids:array, components:array<string,float>, total:float}>, total: float}` with `$agency ∈ gsis|pagibig|phic|bir|coop|landbank` — components: gsis = `GSIS_RLIP` + all `GSIS loans`; pagibig = `PAGIBIG_EE` + all `Pag-IBIG` loans; phic = `PHIC`; bir = `BIR`; coop = `COOP`; landbank = `LANDBANK`. `ids` = the employee's GSIS BP no. / Pag-IBIG MID / PhilHealth no. / TIN from `employee_profiles` (the matching one only). Rows with total 0 are omitted; ordered STAFF then FACULTY.
- `PayrollRemittanceExport(array $schedule)` — one-sheet Excel.

- [ ] **Step 1: Write failing tests**: each agency's total equals the sum of the right components across lines (fixture with GSIS RLIP + a GSIS loan + Pag-IBIG EE + MP2 + PHIC + BIR + COOP + LANDBANK); zero rows omitted; the right ID column shown; unknown agency throws; the Excel export has a header row and the same grand total; form export includes every employee row.
- [ ] **Step 2: Run** `--filter=PayrollRemittanceTest`; expected FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): Excel form export and agency remittance schedules`.

### Task 6: Release — loan posting and payslip bridge

**Files:** Create `app/Services/Payroll/Workbench/PayrollReleaseService.php`; Modify `PayrollCertificationService` (add `close`); Test `PayrollReleaseTest`

**Interfaces:**
- Produces: `PayrollReleaseService::release(PayrollPeriod $p, ?int $by): array{loans: array{posted:int, skipped:array}, batch_id:int, items:int}` — only when status `paid` (Review Focus 7), once: calls `PayrollLoanService::postPeriod($p, $by)`; creates one `PayrollBatch` (monthly salary, period dates, month/year, `payroll_no` = the period's, `uploaded_by` = `$by`) and one `PayrollItem` per line (`matched_user_id`, name, position, `basic_salary`, `pera`, `gross_earnings`, `lawop`, each component's `maps_to_item_column` amount, `total_deductions`, `net_pay`, `first_half_amount`, `second_half_amount`) so the existing `PayrollCashierController::send/sendSecondHalf` and My Payslips work unchanged; sets status `closed`, `closed_at`, event + audit. Stores the batch id in `payroll_periods.totals_json['batch_id']`.
  **Investigate first:** read `PayrollBatch`, `PayrollItem` (unique key is user+month+year), `PayrollCashierController::upsertItem/recalcTotals/send`, and `PayslipService` to fill exactly the columns the payslip reads; if an item already exists for the same user+month+year (e.g. from an earlier cashier upload) update it rather than duplicate, and record each such overwrite in the audit values.
  `PayrollCertificationService::close` is internal to release (no separate close endpoint).

- [ ] **Step 1: Write failing tests**: release refused unless `paid`; release posts loan entries once and sets `closed`; items created with the mapped columns and correct net/halves; an existing item for the same user+month+year is updated, not duplicated; second release call refused (idempotent); a period with a hand-edited loan cell reports `skipped` and still releases; `PayslipService` can build a payslip from a released item (smoke: no exception).
- [ ] **Step 2: Run** `--filter=PayrollReleaseTest`; expected FAIL.
- [ ] **Step 3: Implement** (single DB transaction).
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): release posts loan payments and feeds the payslip flow`.

### Task 7: Permissions, controllers, routes, wet-scan proxy

**Files:** Create `database/seeders/PayrollCertificationPermissionSeeder.php`, `PayrollCertificationController.php`, `PayrollSignatoryController.php`, `PayrollReportController.php`; Modify `routes/web.php` (inside the `payroll.` group before `/{payrollRun}`); Test `PayrollCertificationHttpTest`

**Interfaces (route names, all under `payroll.`):**
`POST workbench/{period}/submit` `workbench.submit` · `POST workbench/{period}/sign` `workbench.sign` (body `slot`, `pin`) · `POST workbench/{period}/reopen` `workbench.reopen` (`reason`) · `POST workbench/{period}/release` `workbench.release` · `PATCH workbench/{period}` (existing; also accepts `ors_date`, `jev_date` while editable) · `GET workbench/{period}/form.pdf?mode=signed|blank` `workbench.form.pdf` · `GET workbench/{period}/form.xlsx` `workbench.form.xlsx` · `POST workbench/{period}/scan` `workbench.scan.store` (JSON `{file_base64, filename}`; PDF/JPEG/PNG ≤ 10 MB; previous file kept) · `GET workbench/{period}/scan` `workbench.scan.show` (streams from S3) · `GET payroll/reports` `reports.index` (period + agency pickers) · `GET payroll/reports/{period}/remittance/{agency}.xlsx` `reports.remittance` · `GET payroll/signatories` `signatories.index` · `PATCH payroll/signatories/{slot}` `signatories.update`. Show props for the period page gain `certification` (`status`, `slots` with holder name/position/signed state, `nextSlots`, `canSign` for the viewer, `hasPin`, `events`, `scan` presence, `canReopen`, `canRelease`). Middleware: view/edit/reports/certify/signatories as in Global Constraints; signing authority is enforced in the service, not the route.

- [ ] **Step 1: Write failing tests**: guests/forbidden; submit → status `in_certification`; sign with wrong user 422, correct user + PIN 200 and the show props reflect it; reopen by non-authorised 403/422, by Administrator ok; form.pdf returns `application/pdf` in both modes and `blank` works at `computed`; scan upload rejects `.exe`/oversize/bad base64, accepts a small PDF, stores under `payroll/scans/` on a faked S3 disk, replaces the pointer and keeps the old object; scan show denied without permission; remittance download returns an xlsx; signatory update requires `payroll.signatories.manage`; release before `paid` refused; ORS/JEV dates saved only while editable.
- [ ] **Step 2: Run** `--filter=PayrollCertificationHttpTest`; expected FAIL.
- [ ] **Step 3: Implement** seeder, controllers (use `Storage::fake('s3')` friendly code: `Storage::disk('s3')->put`), routes.
- [ ] **Step 4: Run**; expected PASS.
- [ ] **Step 5: Commit** → `feat(payroll): certification, print, scan, report and signatory endpoints`.

### Task 8: UI — certification panel, signatories, reports

**Files:** Create `resources/js/Pages/Payroll/Workbench/Components/CertificationPanel.vue`, `resources/js/Pages/Payroll/Signatories/Index.vue`, `resources/js/Pages/Payroll/Reports/Index.vue`; Modify `Period.vue`, `Layouts/navigation.js` ("Signatories" → `payroll.signatories.index`, "Payroll Reports" → `payroll.reports.index`)

- [ ] **Step 1: CertificationPanel** (in `Period.vue`, below the header): a stepper (Computed → Submitted → A → B → C approved → D paid → Released); the current step's primary action ("Submit for certification", "Sign as {slot label}", "Release payroll") shown only to the person it applies to; signing opens a modal using the existing `DigitalSignaturePin` component (6-digit PIN, "Set up your signature PIN in Profile" hint when `hasPin` is false); ORS/BURS + JEV + their dates (editable while editable); print menu: "Print for e-signature" / "Print blank (wet ink)", Excel download; wet-scan upload (base64 via `FileReader.readAsDataURL`, JSON `axios.post`, never FormData) with the current file link; events timeline; "Reopen" (reason modal, only when `canReopen`). All destructive/irreversible actions use the tiered confirm (`confirmAction`) — submit and release explain what becomes locked.
- [ ] **Step 2: Lock UI when not editable** — `Period.vue` already receives `canEdit`; ensure inline editing, compute, add/remove and meta forms are hidden/disabled for any status other than `draft|computed`, with a banner "In certification — reopen to edit".
- [ ] **Step 3: Signatories page**: five slot cards (label, box, designation text, resolver type + value, current holder preview, acting override with dates) with an edit modal; position/role/user pickers.
- [ ] **Step 4: Reports page**: period picker; buttons for Payroll register (PDF/Excel), Deductions register, and one remittance schedule per agency (downloads).
- [ ] **Step 5: Verify**: `npm run build` clean; the three `check:*` guards pass; browser-preview (project's throwaway harness) of the panel in each status and the signatories page at desktop + 390 px; screenshot the printed PDF in both modes via `pdftoppm`; remove the harness fixture.
- [ ] **Step 6: Commit** → `feat(payroll): certification panel, signatories and reports pages`.

### Task 9: Whole-phase verification

- [ ] **Step 1: Run** `.superpowers/t.sh "Payroll|SalaryBasis|LeaveTardiness"` (all PASS; list any unrelated failure by name), `php -l` on new PHP, `npm run build` + guards.
- [ ] **Step 2: Deploy note** for the final report: run `PayrollCertificationPermissionSeeder`; each of the five signatories must set a signature PIN in Profile → Digital Signature before signing; confirm the five slot positions match `users.position` on prod (`Signatories` page shows the resolved holder or "no holder"); first real period is November 2026; the S3 prefix `payroll/scans/` needs no new IAM (same bucket).
- [ ] **Step 3: Commit** any verification fixes; do not push or deploy.

---

## Self-review

- **Spec coverage (§7):** configurable slots by position + acting override → T2; PIN signing, order, Director rule, reopen rules → T3; snapshot names → T2/T3/T4; exact COA form PDF + Excel, signed and blank modes → T4/T5; wet scan on S3 via base64 → T7/T8; remittance schedules → T5; payslip e-mail/My Payslips kept via the bridge → T6; release posts loans (2A) → T6; Loans plan dependency noted. Variance report and history import belong to Phase 3.
- **Interfaces:** `PayrollCertificationService::{submit,sign,reopen}`, `PayrollSignatoryService::{holder,snapshotFor}`, `PayrollFormPdfService::{render,html}`, `PayrollReleaseService::release` names are identical wherever used.
- **Proportion:** interfaces, pinned rules and test lists only.
