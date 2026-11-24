# PDS CS Form 212 Revised 2026 — Export, Print, Present-tick, Digital Signing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move the PDS and My PDS modules to the CSC CS Form 212 Revised 2026 (data, Excel export, in-browser print + PDF), add a "Present" tick, work-experience salary fields, and owner digital signing with a public verification QR.

**Architecture:** One `PdsFormMapper` service turns a `Pds` into per-sheet cell/value maps for the 2026 template; the Excel exporter and an HTML/Blade replica (rendered by mPDF and by an in-app print preview) both consume the same data. Signing reuses `DigitalSignatureService::sign()` over a canonical snapshot hash; the public `/verify/doc/pds/{id}` page exposes signer + validity only, never PDS content.

**Tech Stack:** Laravel 12 / PHP 8.4, PhpSpreadsheet, mPDF (tempDir = `sys_get_temp_dir()`), simple-qrcode, Vue 3 + Inertia, PHPUnit.

**Spec:** This plan's "Approved design" section (agreed with the user in conversation 2026-11-24: "approved"; picks: HTML+mPDF print, salary fields, one release, Present on work/voluntary/education, one signing action stamps all 4 pages). Template: `~/Downloads/CS Form No. 212 Revised 2026 Personal Data Sheet PDS.xlsx`.

## Approved design (decisions, verbatim)

- Civil status options stay **Single, Married, Widowed, Separated, Others** (no Solo Parent status). Q40c "solo parent" question already exists.
- 2026 section order: I Personal, II Family, III Education, IV Eligibility, V Work Experience, **VI L&D (item 29), VII Voluntary Work (item 30)**, VIII Other Info (31–33), then questions 34–40, references 41, declaration 42.
- Present tick (`to_present`) on **work experience, voluntary work, education**; prints `PRESENT` in the To column; either a To value or Present, never both; only the single most recent row per section may be Present.
- Work experience gains monthly salary, salary grade, step ("00-0" format).
- Signing: owner only (`Pds::canBeEditedBy`); PIN/passkey via `DigitalSignatureService`; one action stamps signature image + signed date + small QR on every page's signature box (same token). Editing after signing marks the signature "changed since signed" and requires re-signing. Public verify page shows signer name, position, signed date, validity, unchanged-flag — no PDS content. Page 4 notary/oath section stays blank.
- Excel: fill the 2026 template via PhpSpreadsheet; the template's 37 form-control checkboxes are not preserved by PhpSpreadsheet, so write `☑`/`☐` text into the linked cells (`D16,E16,D17…` etc.). Photo/signature/QR embedded as images.
- Print/PDF: HTML replica, per-page paper size: C1, C2 = A4; C3, C4 = Legal (paperSize 5 in the template). Continuation sheets (C5–C11) only when rows overflow.

## Global Constraints

- Migrations additive only (nullable columns, `->after()`), with `down()`; blue-green rule — never drop/rename.
- Files to S3 only (`Storage::disk('s3')`); never `disk('public')`; never multipart uploads.
- mPDF `tempDir` = `sys_get_temp_dir()`; `new DateTime()` on Eloquent date casts forbidden — use `Carbon::parse($v)->format('Y-m-d')`.
- Dates shown `dd/mm/yyyy` (en-PH); names as stored; no TypeScript; Inertia pages only; no new README/docs beyond this plan.
- Tailwind palette: minimal, indigo-dominant; no AI-template gradients/blobs. PDF/print look must follow the official form, no purple.
- New UI verified at 390px width.
- Stage files by path (never `git add .`); work in a worktree off `devoct2026`; do NOT push or deploy until the user says so.
- Run phpunit one at a time with the private/scratch test DB per `test_run_recipe` memory.

## Review Focus

- Employee with **zero rows** in every section → export/print/Excel still render all 4 pages with blank boxes, no exception.
- **Overflow**: 30 work rows, 20 trainings, 12 children, 10 education → continuation sheets/pages appear (C6/C5/C7/C8), nothing silently truncated.
- **Edit after signing** → verify page shows "Document changed since signing"; Sign button re-enabled; old token still resolves but flagged.
- **Impersonation / HR viewer** (not owner) tries to sign → 403; admin "rehearsal" does not create a persisted signature.
- **Present** with a To date supplied, or two Present rows in one section → validation error naming the field.
- Legacy 2025 record (no salary, `to_present` null, `form_version` null) exports without errors and prints "" for missing salary.
- Public verify page for unsigned / unknown PDS id → 404, never reveals that a PDS exists for a user.

## File Structure

Create:
- `database/migrations/2026_11_24_100000_add_2026_fields_to_pds_tables.php` — `to_present` (work, voluntary, education), salary fields on work, `form_version` on `pds`.
- `database/migrations/2026_11_24_100100_add_signature_fields_to_pds_table.php` — `signed_hash` (string 64 nullable), `signed_at` (timestamp nullable) on `pds` (cache for quick "changed since signed" check).
- `app/Services/Pds/PdsSnapshot.php` — canonical content array + hash.
- `app/Services/Pds/PdsFormMapper.php` — Pds → `array<sheet, array<cell, scalar>>` + overflow rows.
- `app/Services/Pds/PdsTemplateMap.php` — constants: cell addresses, row ranges, checkbox cells for the 2026 template.
- `app/Services/Pds/PdsExcelExporter.php` — template fill + images.
- `app/Services/Pds/PdsPdfService.php` — Blade → mPDF.
- `app/Services/Pds/PdsSigningService.php` — sign, status, invalidation.
- `resources/views/pds/form2026/` — `layout.blade.php`, `page1.blade.php`, `page2.blade.php`, `page3.blade.php`, `page4.blade.php`, `continuation.blade.php`, `signature-block.blade.php`.
- `resources/js/Pages/PDS/Sections/*.vue` — one per section (Personal, Family, Education, Eligibility, Work, Training, Voluntary, Other, Questions, Declaration/Sign).
- `resources/js/Pages/PDS/Print.vue` — in-app preview with Print button (iframe of the HTML view).
- `templates/pds_template2026.xlsx` — copy of the user's file (also uploaded to S3 `templates/pds_template2026.xlsx` at release).
- Tests: `tests/Unit/Pds/PdsSnapshotTest.php`, `PdsFormMapperTest.php`, `tests/Feature/Pds/PdsExcelExportTest.php`, `PdsPrintTest.php`, `PdsPresentTickTest.php`, `PdsSigningTest.php`, `PdsVerifyPageTest.php`.

Modify: `app/Models/PDSWorkExperience.php`, `PDSVoluntaryWork.php`, `PDSEducation.php`, `Pds.php`; `app/Http/Requests/SavePdsRequest.php`; `app/Http/Controllers/PDSController.php` (replace `exportPDS`/`exportPDSPdf`/`printPDS` bodies; delegate); `app/Http/Controllers/DocumentVerificationController.php` (`DOC_CONFIGS['pds']`); `routes/web.php`; `resources/js/Pages/PDS/Form.vue`; `resources/js/Pages/Pds/*` (the case-variant duplicate dir — verify which one Inertia resolves, tracked files are `PDS/`).

---

### Task 1: Worktree + template into repo + template inspection script

**Files:**
- Create: `templates/pds_template2026.xlsx` (copy from Downloads), `tests/Unit/Pds/PdsTemplateIntegrityTest.php`
- Create: `app/Services/Pds/PdsTemplateMap.php`

**Interfaces:**
- Produces: `PdsTemplateMap` constants used by Tasks 4–6:
  `SHEETS = ['C1','C2','C3','C4','C5_L&D cont.','C6_Work Exp cont.','C7_Family Background cont. ','C8_Educ. Background cont.','C9_Elig cont.','C10_Vol. Work cont.','C11_Other Info cont.']`;
  `C1_FIELDS` (label→input cell), `EDU_ROWS = [55..59]`, `ELIG_ROWS = range(5,11)`, `WORK_ROWS = range(18,41)`, `LD_ROWS = range(5,21)`, `VOL_ROWS = range(27,35)`, `OTHER_ROWS = range(39,45)`, `SIGN_CELLS = ['C1'=>['sig'=>'A61','date'=>'J61'], 'C2'=>[...row 43], 'C3'=>[...row 47], 'C4'=>['sig'=>'G63','date'=>'G65']]`, `PHOTO_CELL='L56'`, `THUMB_CELL='L65'`, `CHECKBOX_LINKS` (the 37 `fmlaLink` cells grouped by question).

- [ ] **Step 1:** Create the worktree (`superpowers:using-git-worktrees`) from `devoct2026`, branch `feat/pds-2026`. Symlink/handle vendor per `worktree_in_docker_mount_and_classifier` memory.
- [ ] **Step 2:** Copy the 2026 xlsx to `templates/pds_template2026.xlsx`. Write `PdsTemplateIntegrityTest::test_template_labels_sit_at_mapped_cells` — loads the template with PhpSpreadsheet and asserts, for every entry in `PdsTemplateMap`, that the label cell (e.g. `C1!B10 == 'SURNAME'`, `C1!A55..`, `C2!A15 == '28.'`, `C3!A2 == '29.'` L&D, `C3!A24 == '30.'` voluntary, `C4!A55 == '42.'`) holds the expected text. Also asserts the 11 sheet names and that no sheet is protected.
- [ ] **Step 3:** Run → FAIL (class missing). Implement `PdsTemplateMap`, deriving every input-cell address by reading the real template (merged ranges: input cell is the top-left of the merged range right of/under the label). Document in comments only the non-obvious ones (C4 detail column is H, refs/ID block G, photo L56).
- [ ] **Step 4:** Run `php artisan test --filter=PdsTemplateIntegrityTest` → PASS.
- [ ] **Step 5:** Commit `templates/pds_template2026.xlsx app/Services/Pds/PdsTemplateMap.php tests/Unit/Pds/PdsTemplateIntegrityTest.php`.

---

### Task 2: Migrations + models + validation (salary, Present, form_version)

**Files:**
- Create: the two migrations above.
- Modify: `app/Models/PDSWorkExperience.php`, `PDSVoluntaryWork.php`, `PDSEducation.php`, `Pds.php` (`$fillable`, `$casts`), `app/Http/Requests/SavePdsRequest.php`.
- Test: `tests/Feature/Pds/PdsPresentTickTest.php`

**Interfaces:**
- Produces columns: `pds_work_experience.{to_present bool default false, monthly_salary decimal(12,2) null, salary_grade string(10) null, salary_step string(10) null}`; `pds_voluntary_work.to_present`; `pds_education.to_present`; `pds.form_version string(8) null`.
- Request rules: `*.to_present` boolean; `work_experience.*.to_date` `exclude_if:work_experience.*.to_present,true` + nullable date; custom rule `PresentExclusive` (add via closure in `withValidator`): a row may not have both `to_present=true` and a non-empty `to_date`/`to`; at most one `to_present` row per section; `work_experience.*.salary_grade` regex `/^\d{1,2}$/`, `salary_step` regex `/^[1-8]$/` (CSC steps 1–8), `monthly_salary` numeric ≥0.

- [ ] **Step 1: Write failing tests** in `PdsPresentTickTest`: `test_present_row_with_to_date_is_rejected` (assert session error `work_experience.0.to_date`), `test_two_present_rows_in_work_are_rejected`, `test_present_row_saves_without_to_date_and_round_trips` (assert DB `to_present=1`, `to_date` null), `test_salary_fields_save_and_validate` (grade `"abc"` → error `work_experience.0.salary_grade`; `monthly_salary=-1` → error), `test_legacy_save_without_new_fields_still_valid`. Reuse `validPayload()` pattern from `PdsSaveValidationTest`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Write migrations (expand-only, `after()` placement, `down()` drops added columns), update `$fillable`/`$casts` (`to_present` bool, `monthly_salary` decimal:2), update `SavePdsRequest` rules + the cross-row validation in `withValidator`. Update `saveRelations` only if filtering needs it (the generic `syncMany` already passes new keys through; ensure `to_present=false` alone does not count as a non-empty row — treat `false`/`0` as empty in the `syncMany` filter for that key).
- [ ] **Step 4:** Run tests → PASS. Also run `PdsSaveValidationTest` and `PdsAddressPersistenceTest` → still PASS.
- [ ] **Step 5:** Run the migration in the private scratch DB; commit by path.

---

### Task 3: PdsSnapshot (canonical content + hash)

**Files:** Create `app/Services/Pds/PdsSnapshot.php`; Test `tests/Unit/Pds/PdsSnapshotTest.php`.

**Interfaces:**
- Produces: `PdsSnapshot::toArray(Pds $pds): array` (all loaded relations → plain arrays, rows sorted by `id`, excluding timestamps/ids/`pds_id`/`path_passport_photo` URL but including a hash of the photo path), `PdsSnapshot::hash(Pds $pds): string` = `hash('sha256', json_encode(toArray, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION))`.

- [ ] **Step 1:** Tests: `test_hash_is_stable_across_loads`, `test_hash_changes_when_a_work_row_changes`, `test_hash_ignores_updated_at`, `test_hash_changes_when_to_present_flips`.
- [ ] **Step 2–4:** Run FAIL → implement (`loadMissing` all relations used by `loadFullPds`) → PASS.
- [ ] **Step 5:** Commit.

---

### Task 4: PdsFormMapper

**Files:** Create `app/Services/Pds/PdsFormMapper.php`; Test `tests/Unit/Pds/PdsFormMapperTest.php`.

**Interfaces:**
- Consumes: `PdsTemplateMap` (Task 1), models (Task 2).
- Produces: `PdsFormMapper::map(Pds $pds): PdsForm` where `PdsForm` is a readonly DTO with `array $cells` (`['C1'=>['B10'=>'…']]` incl. `☑/☐` text for each checkbox link), `array $overflow` (`['work'=>Collection,'training'=>…,'children'=>…,'education'=>…,'eligibility'=>…,'voluntary'=>…,'other'=>…]` = rows beyond main-sheet capacity), `?array $signature` (null or `['token','signer','position','signed_at','image_data_uri','qr_svg_base64']`, filled by Task 7).
- Rules: dates `d/m/Y`; `to_present` → `'PRESENT'` in the To cell; salary shown `number_format`; grade+step → `"{grade}-{step}"`; civil status four checkboxes + Others; Q34–40 Yes/No checkbox cells per `CHECKBOX_LINKS`, details printed only when Yes; blank/`null` relations → empty cells (never "0").

- [ ] **Step 1: Failing tests** (names + key assertions): `test_maps_surname_and_dob` (`C1.D10`, DOB `01/02/1990`), `test_civil_status_marks_single_only`, `test_present_work_row_prints_PRESENT`, `test_salary_grade_step_format_00_0` (`'11-1'`), `test_zero_rows_produce_blank_cells_and_no_overflow`, `test_overflow_rows_are_returned_not_dropped` (30 work rows → 24 in C2 rows 18–41, 6 in overflow), `test_question_details_only_when_yes`, `test_legacy_row_without_new_fields_has_blank_salary`.
- [ ] **Step 2–4:** FAIL → implement → PASS.
- [ ] **Step 5:** Commit.

---

### Task 5: Excel exporter (2026 template)

**Files:** Create `app/Services/Pds/PdsExcelExporter.php`; Test `tests/Feature/Pds/PdsExcelExportTest.php`; Modify `PDSController::exportPDS`.

**Interfaces:**
- Produces: `PdsExcelExporter::build(Pds $pds): string` returns temp file path (under `sys_get_temp_dir()`), loads `templates/pds_template2026.xlsx` from S3 key `templates/pds_template2026.xlsx` (fall back to the repo copy in tests), applies `PdsForm->cells`, removes continuation sheets with no overflow rows (`removeSheetByIndex`), fills used continuation sheets from `overflow` (start rows: C5 row 5, C6 row 6, C8 row 5, C9 row 5, C10 row 5, C11 row 5, C7 row 4), embeds passport photo at `PHOTO_CELL`, and when signed, the signature image + QR at each `SIGN_CELLS` entry via `Drawing` (max 120×36 px signature, 36×36 px QR; reuse `embedImage()` logic).
- `PDSController::exportPDS(Pds $pds)` becomes: `authorizeAccess`, `loadFullPds`, `response()->download(build(), "PDS_CSForm212_2026_{$pds->id}.xlsx")->deleteFileAfterSend(true)`; delete the old inline body.

- [ ] **Step 1: Failing test** `test_export_round_trips_every_mapped_cell`: build a fully populated Pds (factory/helper), call `build()`, reopen with PhpSpreadsheet, assert each `PdsForm->cells` entry equals the file's cell value; `test_export_removes_unused_continuation_sheets` (sheet count 4); `test_export_with_overflow_keeps_C6_and_fills_it`; `test_export_empty_pds_does_not_throw`; `test_signed_pds_embeds_two_drawings_per_signed_sheet`.
- [ ] **Step 2–4:** FAIL → implement → PASS (note: form controls are dropped by PhpSpreadsheet; test asserts the linked cells contain `☑`/`☐`, not 0/1).
- [ ] **Step 5:** Commit.

---

### Task 6: HTML replica + PDF + in-app print

**Files:** Create `resources/views/pds/form2026/*.blade.php`, `app/Services/Pds/PdsPdfService.php`, `resources/js/Pages/PDS/Print.vue`; Modify `PDSController::printPDS` and `exportPDSPdf`, `routes/web.php` (add `GET /pds/{pds}/print-preview` named `pds.print.preview`, keep `pds.print`, `pds.export.pdf` names); Test `tests/Feature/Pds/PdsPrintTest.php`.

**Interfaces:**
- Consumes: `PdsForm` (Task 4) — views use the same data as Excel, never re-derive.
- Produces: `PdsPdfService::render(Pds $pds): string` (PDF binary): mPDF with `tempDir => sys_get_temp_dir()`, per-page `format` A4 for pages 1–2 and Legal for 3–4, continuation pages A4, footer `CS FORM 212 (Revised 2026), Page n of 4`. Blade partial `signature-block` takes `$signature` (nullable) and renders signature image, signed date, 14mm QR.
- `pds.print.preview` renders the Blade HTML (same views, `@media print` styled) inside `Print.vue` iframe with a Print button calling `iframe.contentWindow.print()`.

- [ ] **Step 1: Failing tests:** `test_pdf_response_is_pdf_for_owner` (`%PDF` prefix, content-type), `test_pdf_forbidden_for_unrelated_user`, `test_hr_with_view_all_can_print_but_no_sign_block`, `test_print_html_contains_2026_headings` (assert `Revised 2026`, `29.` before `30.`, VI before VII), `test_print_html_shows_PRESENT`, `test_zero_row_pds_prints_four_pages`.
- [ ] **Step 2–4:** FAIL → implement. Mirror the official layout: bordered tables, grey section bars, the exact printed labels from the template dump; CSS `@page` per page size; no purple/indigo.
- [ ] **Step 5:** Visual check: render a sample PDF to PNG, compare each page against the template exported to PDF by eye; fix spacing. Commit.

---

### Task 7: Signing service + routes + verify page

**Files:** Create `app/Services/Pds/PdsSigningService.php`; Modify `DocumentVerificationController` (`DOC_CONFIGS['pds']`, resolve model `\App\Models\Pds`, label `Personal Data Sheet (CS Form 212)`), `routes/web.php`, `Pds.php` (`signatures()` morphMany, `signatureStatus()`); Test `tests/Feature/Pds/PdsSigningTest.php`, `PdsVerifyPageTest.php`; view `resources/views/documents/verify.blade.php` reused (extend only if `unchanged` flag needs display).

**Interfaces:**
- Produces: `PdsSigningService::sign(User $owner, Pds $pds, ?string $pin): DigitalSignature` — asserts `$pds->canBeEditedBy($owner)` and `$owner->id === $pds->user_id` (admin cannot sign for others), calls `DigitalSignatureService::assertSigningPin($owner,$pin,true)`, then `sign($owner, Pds::class, $pds->id, 'Personal Data Sheet — CS Form 212 (Rev. 2026)', PdsSnapshot::hash($pds), ['stage'=>'employee_signed','form_version'=>'2026'])`, stores `pds.signed_hash/signed_at`.
- `PdsSigningService::status(Pds $pds): array{state:'unsigned'|'valid'|'changed', signature:?DigitalSignature}` — `changed` when latest signature's `document_hash !== PdsSnapshot::hash($pds)`; `valid` also requires `DigitalSignatureService::verify($token)` non-null.
- `PdsSigningService::signaturePayload(Pds $pds): ?array` for the mapper (only when state `valid`; a `changed` PDS prints with empty signature boxes).
- Routes: `POST /pds/{pds}/sign` name `pds.sign` (JSON body `{pin}`; passkey sentinel string `passkey` allowed), middleware `auth`, throttle 10/min.
- Verify: `GET /verify/doc/pds/{id}` existing route; for type `pds` the entry list shows signer, position, signed_at, `valid`, and `metadata.unchanged` computed as `status.state==='valid'`. Never output PDS fields. Unsigned PDS id → 404.

- [ ] **Step 1: Failing tests:** `test_owner_signs_with_pin_and_status_is_valid`; `test_signing_requires_pin_when_set_and_wrong_pin_422`; `test_hr_viewer_cannot_sign_403`; `test_superadmin_cannot_sign_someone_elses_pds` (403); `test_locked_signature_blocks_signing`; `test_edit_after_sign_flips_status_to_changed_and_blanks_print_signature`; `test_resign_after_change_returns_valid`; `test_verify_page_shows_signer_validity_and_no_pds_content` (assert response lacks TIN/surname-of-spouse fixtures); `test_verify_page_404_for_unsigned_pds`.
- [ ] **Step 2–4:** FAIL → implement → PASS. Hook mapper (Task 4) `signature` field to `signaturePayload`; generate QR with `QrCode::format('svg')->size(120)->margin(1)->generate(route('document.verify.doc',['type'=>'pds','id'=>$pds->id]))` base64 (small; printed at ≈14mm).
- [ ] **Step 5:** Commit. Add audit log entry (`AuditLogger`, action `pds.signed`) and a PHRASES entry per `audit_log_readable` memory.

---

### Task 8: Form.vue split into section components (+ My PDS)

**Files:** Create `resources/js/Pages/PDS/Sections/*.vue`; Modify `Form.vue`, `Index.vue` (unchanged logic), controller `show/myPds/edit` to also pass `signatureStatus`, `formVersion`.

**Interfaces:**
- Each section component takes `v-model` of its slice of `useForm` data plus `errors` and `editMode`; emits nothing else. Section order matches the 2026 form (Personal, Family+Children, Education, Eligibility, Work, L&D, Voluntary, Other Info, Questions, Declaration/Sign). Existing tab structure kept (4 tabs mirroring the form pages) so behavior stays familiar.
- New fields: Present checkbox on Work/Voluntary/Education rows (disables and clears the To field); Work rows add monthly salary, pay grade, step (placeholder `00-0` hint); Declaration tab shows "Sign PDS" with PIN/passkey modal (reuse the existing signing-PIN component used by ALP/SCM — grep `SigningPin`/`passkey` in `resources/js` and reuse), status chip (Unsigned / Signed ✓ / Changed since signed), and a "Print preview" + "Download Excel" + "Download PDF" button group.
- Review panel `ReviewBeforeExport`: lists blank required items (surname, first name, DOB, citizenship, residential/permanent address, mobile, at least one education row, declaration ID) — informational, never blocks export.

- [ ] **Step 1:** Extract sections one at a time, building (`npm run build`) after each extraction in the dev container (`/build` skill); verify `PdsSaveValidationTest` still passes against unchanged payload shape.
- [ ] **Step 2:** Add new fields + Present behavior + sign panel. Frontend unit-free; verify via the dev preview recipe (`ui_preview_without_login` memory) at 1280px and **390px**.
- [ ] **Step 3:** Commit per extracted group (small commits).

---

### Task 9: Cleanup, routes, and old code removal

**Files:** Modify `PDSController.php` (delete the two ~450-line methods' bodies and the unused helpers `setCheck`, `markYesNo`, `embedImage` if no longer referenced), `routes/web.php`, `app/Exports/PDS*` (confirm unused via grep; remove only if unreferenced), `PdsTrainingContinuationService` (keep; wire its overflow into mapper `overflow['training']` or replace and delete if redundant — decide by grep, one test run).

- [ ] **Step 1:** `grep -rn "PDSExport\|C1Sheet\|pds_template2025\|exportPDSPdf\|printPDS" app routes resources tests` → list references.
- [ ] **Step 2:** Remove dead code; run all `tests/Feature/Pds*`, `tests/Unit/Pds*`, `PdsTrainingContinuationServiceTest` → PASS.
- [ ] **Step 3:** Commit.

---

### Task 10: Release prep (no push)

- [ ] Run full PDS suites one at a time; `npm run build` in a tracked-only worktree to catch case-sensitivity (`ci_case_sensitivity_untracked` memory — note the `Pages/Pds` vs `Pages/PDS` duplicate dir).
- [ ] Upload `pds_template2026.xlsx` to S3 `templates/` is a **release-time** step performed only on the user's go-ahead (prod write); document the command in the final report, do not run.
- [ ] Prepare version bump + What's New text only when the user asks to release (version-bump emails staff — see `release_session_gotchas`).
- [ ] Click-test checklist for the user: fill PDS with Present rows → Excel/PDF/print → sign → scan QR → edit → re-sign.

---

## Self-Review

- Spec coverage: data (T2), 2026 order/labels (T1, T4, T6), Present (T2, T4, T8), salary (T2, T4, T8), mapper (T4), Excel + checkbox text + images (T5), HTML/mPDF print + in-browser preview + per-page paper (T6), signing + QR + verify + invalidation (T7), form refactor + 390px (T8), cleanup (T9), tests per task.
- Type consistency: `PdsForm` (T4) consumed by T5/T6; `signaturePayload` (T7) feeds `PdsForm->signature`; `PdsSnapshot::hash` (T3) used by T7.
- Known risks noted: form controls dropped (handled), template must exist on S3 at release, `Pages/Pds` vs `Pages/PDS` case duplicate.
