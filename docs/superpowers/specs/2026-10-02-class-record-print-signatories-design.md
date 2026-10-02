# Class Record — Print, Template Footer & Digital Signatures

Date: 2026-10-02 · Branch: `devoct2026` · Status: design approved in chat (Workflow B, per-record scope); awaiting written-spec review.

## 1. Goal

1. Add a **Print** action to the class record, alongside the existing Excel and PDF exports.
2. Add the template's **lower part** — signatories, certifications, legend — beneath the grid in both PDF and Excel, matching `~/Downloads/Class Record Template/*.xlsx`.
3. Wire the existing **digital-signature infrastructure** so the signatory block is backed by real signatures: Teacher → Academic Unit Head → CID Chief.

Success: a quarter's printed/PDF/Excel class record carries the template footer; signatures shown on it are genuine `DigitalSignature` records, verifiable by QR; the record only reaches `checked` after the CID Chief signs.

## 2. Template footer (source of truth)

Identical across the 7 workbooks except the legend abbreviations:

- **Signatories:** `Prepared by:` Subject Teacher · `Checked by:` Academic Unit Head and Curriculum and Instruction Division Chief. Each carries date lines: Date submitted (teacher); Date received + Date checked (AUH, CID Chief).
- **Certifications** (verbatim):
  - a. "I certify that the grade breakdown used in this class record is based from the BOT approved Curriculum Guide."
  - b. "I certify that this class record has been checked to ascertain the correctness of the sequence of names of students, the grade breakdown, and the formula in order to generate the correct grades of students."
- **Legend:** abbreviation → meaning (e.g. SE Summative Exam, AA1,2,3 Alternative Assessments, FA1…7 Formative Assessments, T Total, % Percent, W% Weighted Percentage, TW% Total Weighted Percentage, GE General Equivalent, AE Adjectival Equivalent), then an **Activity / Title / Date** list of every assessment in two columns.

## 3. Current state (verified)

- PDF (`ClassRecordPdfService`, A3 landscape mPDF): no signatories; only the stanine legend.
- Excel (`ClassRecordExcelService`): rough `Prepared/Checked/Approved` block + plain "Assessment Log" — does not match the template.
- No print action. UI has "Excel Q#" / "PDF Q#" links (`Show.vue` ~1333) and "Export All".
- Workflow is record-level: `draft → submitted` (teacher, `submit()`), `submitted → checked` (admin only, `check()`); columns `submitted_at`, `checked_at`, `checked_by_id`. AUH and CID Chief are read-only monitors (`ClassRecordMonitorScopeService`; AUH scoped via `Office.unit_head → users.office_id`).
- Signature infra to reuse: `DigitalSignatureService` (PIN, KMS/HMAC, QR, signature images), `SignsDocuments` trait (`canSign` pre-flight, `performSign`, `loadSigsForPrint`), `SignatorySnapshot`, public `/verify/doc/{type}/{id}` (`DocumentVerificationController::DOC_CONFIGS`), `has_signature_pin` shared prop.

## 4. Design

### 4.1 Workflow (Workflow B, per record)

Status values are unchanged (`draft`, `submitted`, `checked`). Sequence adds an intermediate AUH stage recorded without a new status:

| Stage (signature `metadata.stage`) | Who | Precondition | Effect |
|---|---|---|---|
| `teacher_submission` | record's teacher / co-teacher / admin (existing `canEdit`) | `status = draft`, current SY | `status = submitted`, `submitted_at` |
| `auh_check` | Academic Unit Head whose unit covers a teacher on the record (`ClassRecordMonitorScopeService::canView` + `isUnitHead`); never the record's own teacher | `status = submitted`, `auh_checked_at IS NULL` | sets `auh_checked_at`, `auh_checked_by_id` |
| `cid_chief_check` | user with role `CID Chief`; **admin may act as override** | `status = submitted` AND `auh_checked_at` set (admin override: no AUH precondition) | `status = checked`, `checked_at`, `checked_by_id` (existing behavior) |

- A user with a signature PIN must supply it (`canSign()` pre-flight **before** any state change; wrong/missing PIN → 422, nothing mutated). No PIN → signature recorded automatically, as elsewhere.
- Signature `signable` = `ClassRecord` (record-level — one set of signatures for all four quarters, matching today's submit/check).
- Content hash = sha256 of a canonical JSON of: record id, and per quarter its assessments (id, max score) and each active student's scores. Stored by `DigitalSignatureService::sign()`.
- Notifications (existing `NotificationService`): submit → notify the unit's AUH; AUH check → notify CID Chief holders; final check → existing teacher notification + mail (unchanged).
- Admin retains the existing "Mark as Checked" button. When an admin checks without CID Chief, the signature is recorded as stage `cid_chief_check` with `metadata.acting_as = 'admin'`; the printed block shows the actual signer.
- **Non-goals:** return-to-teacher/rejection path; backfilling signatures on already submitted/checked records; per-quarter signatures; re-signing after later edits (hash is stored for the verification page only).

### 4.2 Data (additive migration — blue-green safe)

`class_records`: `auh_checked_at` (timestamp, nullable, after `submitted_at`), `auh_checked_by_id` (unsigned bigint, nullable, after `auh_checked_at`). `down()` drops both. No other schema change. `DocumentVerificationController::DOC_CONFIGS` gains `'class-record'` (label "Class Record", title field `subject_name`).

### 4.3 Shared footer data

New `App\Services\ClassRecord\ClassRecordFooterBuilder::build(ClassRecord, ClassRecordQuarter): array` consumed by **both** PDF and Excel so they cannot drift:

- `signatories`: for each of prepared / auh / cid — `name` (formal, via `PersonNameFormatter`), `position` (template wording: "Subject Teacher", "Academic Unit Head", "Curriculum and Instruction Division Chief"), `signed` flag, `signature_uri` (image), `signed_at`, and the three date lines (submitted = `submitted_at`; AUH received = `submitted_at`, checked = `auh_checked_at`; CID received = `auh_checked_at`, checked = `checked_at`). Unsigned stages: name resolved from the current holder (teacher; `Office.unit_head` of the teacher's office; current `CID Chief` role holder), blank signature line and dates.
- `certifications`: the two verbatim strings.
- `legend`: abbreviation rows derived from the quarter's grading option leaf categories (code range + name — Option 1 yields LT, Option 2 yields SE/AA/FA) plus the fixed T, %, W%, TW%, GE, AE; and the Activity / Title / Date list from the quarter's assessments (`CODE+number`, `title`, `activityDateStrings()`).
- `verifyQrSvgBase64` / URL: one QR to `document.verify.doc` (`type=class-record`).

### 4.4 PDF / Print

- `ClassRecordPdfService`: after the grid, render signatories → certifications → legend (Blade partial or builder method), wrapped so the block does not split across pages (mPDF `page-break-inside: avoid`). The existing stanine legend moves after it. Compliance-mode PDF gets the same footer.
- Signature images + "✓ Digitally Signed" markers + verification QR, following the ALP pattern; no purple/indigo, no template-look decoration (house rule for documents).
- **Print:** client-side. A "Print Q#" button loads the existing quarter PDF URL into a hidden same-origin iframe and calls `contentWindow.print()` (fallback: open the PDF in a new tab). No server change; print output is identical to the PDF. (PDF-embedded JS via mPDF `SetJS` was rejected as unreliable in browser PDF viewers.)

### 4.5 Excel

`ClassRecordExcelService::addQuarterSheet` and `addComplianceQuarterSheet`: replace the existing footer + "Assessment Log" with the template layout (signatories with date lines, certifications as merged rows, legend + Activity/Title/Date in two columns). "Export All" gets it on every quarter sheet. Excel carries text only — names, dates, "Digitally signed <date>" and the verification URL; no signature images or QR (YAGNI).

### 4.6 UI (`Show.vue`)

- "Print Q#" button next to Excel/PDF.
- Submit: if `has_signature_pin`, prompt for the PIN (existing pattern, SweetAlert) and send `pin` with the request.
- New "Check as Academic Unit Head" button (shown when the page's `signoff.canAuhCheck`), PIN-prompted.
- "Mark as Checked" visible to admin, or to CID Chief once `auh_checked_at` is set (`signoff.canFinalCheck`), PIN-prompted.
- Status area shows the stage reached ("Awaiting AUH", "Awaiting CID Chief") from the new props. Tailwind/Heroicons per project conventions; plain JS.

### 4.7 Routes / controllers

- `POST /class-records/{classRecord}/check-auh` → `ClassRecordController::checkAsUnitHead` (new).
- `submit()` and `check()` gain the PIN pre-flight + signing and the authorization above; `ClassRecordController` uses the `SignsDocuments` trait with `DigitalSignatureService` injected.
- Show-page props `signoff: { canAuhCheck, canFinalCheck, stage }` computed server-side.

## 5. Testing

- Feature: each stage's authorization (right/wrong role, own-teacher AUH block, out-of-unit AUH, admin override), sequencing (CID Chief blocked before AUH), PIN gate (no state change on wrong PIN; no-PIN user signs automatically), status/timestamps, notifications, `DigitalSignature` rows per stage.
- Footer builder: names/positions/dates for signed and unsigned stages; legend per grading option (Option 1 vs 2); activity list ordering and multi-date assessments.
- PDF: footer text present, keep-together, `?print=1` adds the JS; Excel: footer cells/merges present on single-quarter and Export All sheets; compliance-mode variants.
- Verification page renders the `class-record` type.
- Dev signing runs on the HMAC path (dev has a KMS ARN but no AWS credentials, so `sign()` is caught and creates no row there); tests configure the HMAC fallback.
- Visual check of the printed page (A3 landscape) before calling it done.

## 6. Risks / notes

- Changes who may click check actions — touches the status flow; sequence rules and admin override are explicit above.
- Signing records from before this change are not backfilled; their signatory block prints names with blank signature lines.
- Hash is point-in-time; later score edits do not invalidate it (explicit non-goal).
- Migration is additive; safe for blue-green. No `migrate --force` on boot.
- Out of scope: unrelated class-record exports, ILA/WAT print forms.
