# AtlasGo — Class Admission Slip Requests (Design)

Date: 2026-10-02 · Branch: `feat/atlasgo-admission-slip-requests` (worktree off `origin/main`)
Repos: backend `bugsaymis`, app `/Users/junlou/bugsaymis-mobile` (AtlasGo, Flutter)

## 1. Intent

A student whose attendance is flagged Absent / Tardy / Cut Class must be told in AtlasGo that a
Class Admission Slip is required, and can request it from the app. The **Registrar reviews and
issues** the slip through the existing workflow. Excused/Unexcused remains the Registrar's decision
(CIM 7.0: the slip is the only place that status is set).

**Confirmed decisions:** Registrar reviews and issues; student may attach an image or PDF;
end-of-day digest + morning reminder (no per-save push); Flutter app changes in scope.

**Success:** student sees what needs a slip, submits a request with reason + optional document,
gets pushed on decision; Registrar approves into the existing `issue()` path; monthly report,
homeroom/class-record linkage and SCM attendance behave exactly as for a Registrar-initiated slip.

**Out of scope:** auto-issuing slips; changing detection rules; parent-side requests (students only);
changes to `class_admission_slips` or the attendance tables.

## 2. Data (additive, blue-green safe)

`admission_slip_requests`
- `id`, `student_id` (int, no FK — legacy `students`), `section_id`, `school_year_id`
- `items` JSON — `[{type: homeroom|subject_cutting, reference_id, date, infraction_type}]`
- `reason` varchar(255) NOT NULL, `attachment_type` enum(medical_certificate, parent_letter) NULL,
  `supporting_document_path` NULL (S3, private)
- `status` enum(pending, approved, rejected, cancelled) default pending
- `reviewed_by` NULL, `reviewed_at` NULL, `decision_note` varchar(255) NULL
- `admission_slip_ids` JSON NULL (a request spanning several dates/types yields several slips)
- timestamps; index (`student_id`,`status`), (`section_id`,`status`)

`student_infraction_notices` — dedupe for the digest
- `student_id`, `item_key` (`{type}:{reference_id}`), `notified_at`; unique (`student_id`,`item_key`)

Down() written for both. Migrations must be resumable.

## 3. Backend

**`AdmissionSlipService::pendingForStudent(int $studentId)`** — same three queries as `pending()`
(homeroom, asserted cut_class, suspected cutting) filtered by student, current SY. `pending()` is
refactored to share the query builders; no change to its output. Each item gets a stable
`item_key` and a `request_status` (`null|pending`) from open requests.

**`AdmissionSlipRequestService`**
- `submit(studentId, itemKeys, reason, attachmentType?, documentBase64?)`: items must come from
  `pendingForStudent` (so a student can only request own, unresolved items); reject if any item is
  already in a pending request (422); store document via the same finfo + pdf/png/jpg allowlist as
  `AdmissionSlipController::storeDocument` (extract to a shared helper, not copy).
- `cancel(request, studentId)`: pending only, owner only.
- `approve(request, reviewerId, decision{excused_status, offense_count?, dates?, note?})`:
  one transaction; groups items by (`infraction_type`, `date`) and calls the existing
  `AdmissionSlipService::issue()` per group (term via `RosterService`); stores slip ids; status →
  approved. If `issue()` aborts 422 (item resolved meanwhile by Registrar) the whole approve
  fails with a clear message.
- `reject(request, reviewerId, note)`: note required; items return to "Needs slip".
- Notifications: student FCM on approve/reject; Registrar users (permission
  `homeroom-attendance.admission-slip.issue`) via `NotificationService` on new request.

**Digest command** `admission-slips:notify-students {--morning}` — scheduled `dailyAt('16:30')`
and `dailyAt('07:30')`, weekdays, `withoutOverlapping`, skipped on non-school days
(`SchoolCalendarService::isSchoolDay`). Evening: for each current-SY section run
`pendingForStudent` per student with un-noticed items, push one FCM per student
("You have N attendance item(s) that need a Class Admission Slip"), record notices.
Morning: remind students with still-unresolved, un-requested items. Push goes through a new thin
`StudentPushService` over `FcmService::send()` using `StudentCredential->fcm_device_token`;
no token → skip silently, log count. Uses `notify_push`-style preference if one exists for students
(verify during planning; otherwise always on).

## 4. Mobile API (`/api/mobile/student/portal/...`, auth:sanctum, throttled, student-scoped)

| Method | Path | Notes |
|---|---|---|
| GET | `admission-slips` | `{needs_slip:[item], requests:[...], slips:[...], badge:int}` |
| POST | `admission-slips/requests` | JSON `{item_keys[], reason, attachment_type?, document_base64?}` (base64 JSON only — Cloudflare WAF); `throttle:6,1` |
| DELETE | `admission-slips/requests/{id}` | cancel while pending |
| GET | `admission-slips/{slip}/pdf` | own slips only, route-bound |
| GET | `admission-slips/requests/{id}/document` | own request's document, key from DB never client |

`dashboard` gains `admission_slip_badge`. `cutting_suspected` is exposed as
"Cut Class — for verification". Responses never include other students' data or raw S3 keys.

## 5. Registrar web UI

`AdmissionSlips/Index.vue` gets a **Student Requests** tab (pending count badge) listing requests:
student, dates/types, reason, document link (proxy). Actions: **Approve** → existing issue form
pre-filled (Excused/Unexcused, offense count, inclusive dates), **Reject** → required note.
Routes under existing permission `homeroom-attendance.admission-slip.issue` (no new permission →
no post-deploy seeder step). Inertia pages, Tailwind conventions per CLAUDE.md.

## 6. AtlasGo (Flutter) — `features/admission_slips/`

- Provider + models for the endpoints above (follow `portal_provider.dart` pattern).
- Home: "Action needed" banner/badge when `badge > 0`; entry also in `services_screen.dart`.
- `admission_slips_screen.dart`: tabs **Needs Slip / My Requests / Issued**.
- `request_slip_screen.dart`: multi-select items, reason, optional image (camera/gallery) or PDF,
  base64-encoded in JSON, confirm + submit.
- Request detail with status timeline; cancel while pending; open issued slip PDF.
- Handle FCM tap → deep link to the screen (extend `fcm_service.dart`).
- Loud client failures (no silent catch) per past lesson; version bump in `pubspec.yaml`.

## 7. Safeguards

Student only sees/requests own current-SY items; no duplicate pending request on an item; resolved
items rejected; document type allowlist + forced download on serve (no stored XSS); route model
binding + ownership check on every file/PDF endpoint (no IDOR); mPDF unchanged.

## 8. Testing

Backend (Pest/PHPUnit, private scratch DB per memory): pendingForStudent parity with `pending()`;
submit/cancel/approve/reject incl. multi-date approve → multiple slips and linked rows;
already-resolved race; IDOR (other student's item/slip/document); document allowlist; digest dedupe,
non-school-day skip, no-token skip. Flutter: widget/provider tests for list, submit validation,
base64 encoding. Browser/device click-through of Registrar tab and the app flow before declaring done.

## 9. Phasing and release

- **P1** notices table + `pendingForStudent` + digest push + read-only list API + app "Needs Slip".
- **P2** requests table + submit/cancel/approve/reject + Registrar tab + app request flow.
- **P3** issued-slip PDF in app, Registrar/adviser push, polish.

Backend deploys via merge to `main` only when told. Migrations are additive (pre-deploy task).
Scheduled commands are registered in `routes/console.php`; a student push from the pre-deploy
migrate task is not used (no jobs enqueued at migrate time). App release (TestFlight/Android
direct download) is separate and owner-triggered; the API stays backward-compatible with app 1.3.0.

## 10. Open items to confirm during planning

- Whether students have a push-preference toggle (`notification-preferences` is parent-oriented).
- Whether `StudentCredential->fcm_device_token` is populated for current students in prod
  (query before relying on push reach).
