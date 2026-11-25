# ALP Notices (SWR-2026-0060) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans (chosen: native). Steps use checkbox syntax.

**Goal:** An ALP-scoped notice board (memos, class suspensions, schedule changes, advisories) posted by the ALP Coordinator, read by club members in the Student Portal "My ALP", with email + push, and (phase 2) flagged on the ALP attendance grid/PDFs with an audit register.

**Architecture:** New `alp_notices` (school-year level, audience = all active ALP clubs or selected clubs via `alp_notice_cycles`), `alp_notice_files` (S3 via existing `AlpFileService`), `alp_notice_reads` (student read marks). `AlpNoticeService` holds the logic; `AlpNoticeController` the staff endpoints; a queued `NotifyAlpNoticeJob` mirrors `NotifyScmGradesReleasedJob` (FCM push + `student_email`, claim-once). Published notices are archived, never deleted; changes are written to `AlpActivityLog`.

**Tech Stack:** Laravel 12, Inertia/Vue 3, existing App* components, mPDF (phase 2), PHPUnit.

**Spec:** SWR-2026-0060 (`~/Downloads/SWR-2026-0060.md`) + decisions agreed in conversation 2026-11-25: dedicated ALP board; audience all-or-selected clubs; coordinator posts; members read in My ALP; email + push to members; parents not included; attendance dates flagged only (recorded statuses untouched); premium, consistent, mobile-ready UI.

## Global Constraints
- Files as base64 JSON only (Cloudflare); S3 private, served through proxy routes; PDF/JPG/PNG ≤ 10 MB (AlpFileService).
- Additive migrations with `down()`; no destructive change. Branch `feat/alp-notices` (worktree). No push, no deploy.
- Tests never send real mail/push: `Mail::fake()`, fake FCM. Use scratch DB `bugsaymis_alp_notices`; one phpunit at a time.
- UI: existing App* components only, indigo-led, no gradient text/glass/blobs; verify at 390px; `AppTabs` tab content wrapped in `space-y-5`; `en-PH` dates.
- Stage files by path; never `git add -A`.

## Review Focus
- A coordinator of club A cannot post to/see club B; "all clubs" needs `alp.coordinate`/`alp.manage`.
- Published notice cannot be deleted; archive keeps files and log.
- Record-only / backdated sends nothing; publish never notifies twice.
- A student who is not an active member (or left the club) cannot open the notice or its files.
- Closed cycles are excluded from "all active clubs".

## Tasks
1. **Data + service** — migrations (`alp_notices`, `alp_notice_cycles`, `alp_notice_files`, `alp_notice_reads`), models, `AlpNoticeService` (`create`, `publish`, `update`, `archive`, `visibleToStudent`, authorization), activity log. Tests: `tests/Feature/ALP/AlpNoticeServiceTest.php`.
2. **Staff endpoints + files** — `AlpNoticeController` (index register data, store, update, archive, file proxy), routes in `routes/alp.php`. Tests: access matrix, upload validation, archive-not-delete, private files.
3. **Cycle "Notices" tab UI** — `CID/ALP/components/AlpNotices.vue` + composer modal, wired into `Show.vue` tabs; premium list/cards, empty state, mobile composer sheet.
4. **Notifications** — `NotifyAlpNoticeJob` + `AlpNoticeMail` (+ blade), dispatched on publish unless record-only. Tests: one push + one email per member, claim-once, record-only, bad address doesn't stop others.
5. **Student Portal** — "Notices" section in `StudentPortal/Alp.vue`, student file proxy, read marks. Tests: member vs non-member, files.
6. **Phase 2: attendance flags** — grid + attendance PDFs flag dates covered by suspension/schedule-change notices of the cycle.
7. **Phase 2: register** — `/cid/alp/notices` page + PDF on letterhead; filters; `alp.audit` read-only.
8. **Verification** — full ALP test dir, vite build, 390px/desktop screenshots, ledger rulings, final summary.
