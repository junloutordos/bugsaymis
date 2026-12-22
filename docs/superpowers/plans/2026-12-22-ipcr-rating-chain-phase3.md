# IPCR Rating Chain, Phase 3 (Follow-through) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stalled ratings can be reassigned, chased, sent back to the employee, and seen at a glance.

**Architecture:** Builds on phase 2's stored row raters and applies to version 2 records only. Reminders reuse the scheduled IPCR reminder command and its sent-once log table; no new tables.

**Tech Stack:** Laravel 12, PHP 8.4, Inertia 2, Vue 3, Tailwind 3, MySQL 8.

**Spec:** `docs/superpowers/specs/2026-12-22-ipcr-rating-chain-design.md`

**Depends on:** `2026-12-22-ipcr-rating-chain-phase2.md`

## Global Constraints

- As phase 2. Version 1 records are untouched.
- The primary supervisor may reassign or send back, but never overwrite a rater's score.
- A reminder is sent at most once per rater, record and day.

## Review Focus

1. Reassigning to the ratee, an inactive account or the current rater: refused with a clear message.
2. Sending back, then resubmitting without changes: scores and raters are still there.
3. A rater who has left: the row shows in the progress view and can be reassigned.
4. A closed rating period: no reassigning, reminding or sending back.
5. A Division Chief's progress view: their own division only.

---

### Task 1: Reassign a row

**Files:** Modify `RowRatingService.php`, `RowRatingController.php`, `routes/ipcr-v2.php`, `RowRaterPanel.vue`, `AuditLogPresenter.php`; test `RowReassignTest.php`.

**Interfaces:** `RowRatingService::reassign($user, $item, User $newRater, string $reason)`; route `ipcr-v2.rating.reassign` POST `.../reassign`. Who: the primary supervisor or an Administrator. Unrated rows only.

- [ ] Failing tests: allowed for both actors; refused for anyone else, for the ratee or an inactive account as new rater, for a rated row, without a reason; the old rater loses access; the new one is notified; audited.
- [ ] Implement; run; commit `feat(ipcr): reassign a rating row`.

### Task 2: Reminders

**Files:** Modify `IpcrV2ReminderService.php`, `SendIpcrV2ProgressReminders.php`, `RowRatingController.php`, `RowRaterPanel.vue`; test `RatingReminderTest.php`.

**Interfaces:** `IpcrV2ReminderService::remindRaters(?Carbon $today, bool $dryRun): array`; log rows use `stage = 'rating_due'`, `cycle_key = 'R' . Ymd`. Automatic every `ipcr.rating_reminder_days` after submission (0 turns it off); a “Remind” button per rater for the supervisor and Administrator.

- [ ] Failing tests: reminded after the interval and not before; one notice per rater listing the row count; none for resolved rows or closed periods; a second button press the same day says it was already sent.
- [ ] Implement; run; commit `feat(ipcr): remind raters`.

### Task 3: Send back to the employee

**Files:** Modify `DivisionChiefIpcrV2Controller.php` (or a `sendBack` action on `RowRatingController`), `EmployeeIpcrV2Controller.php`, show pages; test `RatingSendBackTest.php`.

**Interfaces:** `ipcr-v2.rating.send-back` POST `/ipcr-v2/rating/{record}/send-back` (primary supervisor; reason required): `Submitted for Rating` → `Targets Approved`.

- [ ] Failing tests: scores and raters survive; editing a row's accomplishment, link or self-rating clears that row's score only; resubmitting keeps raters and notifies those with open rows; the employee sees the reason; others are refused.
- [ ] Implement; run; commit `feat(ipcr): send an IPCR back during rating`.

### Task 4: Progress view

**Files:** Create `app/Services/IPCRV2/Rating/RatingProgress.php`, `resources/js/Pages/IPCRV2/Rating/Progress.vue`; modify routes, `navigation.js`; test `RatingProgressTest.php`.

**Interfaces:** `RatingProgress::summary(?int $divisionId, int $periodId): array{divisions, raters, unassigned}`; route `ipcr-v2.rating.progress`. HR and Administrator see all; a Division Chief sees their division.

- [ ] Failing tests: counts by division and by waiting rater; unassigned rows listed; the access limits; query count does not grow with the number of records.
- [ ] Implement; `npm run test:js`, `npm run build`; screenshots at 1280px, 390px, night mode; commit `feat(ipcr): rating progress view`.

### Finish

One fresh reviewer over the whole phase, one fix pass, full PHP suite, then report.
