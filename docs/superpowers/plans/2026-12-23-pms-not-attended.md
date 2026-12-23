# PMS Not Attended Implementation Plan

> Executed natively (superpowers:executing-plans) in worktree `.claude/worktrees/pms`. No commits unless asked.

**Goal / Spec:** docs/superpowers/specs/2026-12-23-pms-not-attended-design.md
**Stack:** Laravel 12, Inertia/Vue 3, Tailwind.

## Global Constraints
- Additive migration only, with `down()`. Permission `it.equipment.manage` for every write.
- `indigo-*` / success / warning / danger tokens only. Verify at 390px and desktop, day and night.

## Review Focus
- Removed item re-added by Add Equipment or `SeedPmsSchedule`: restored or skipped, never a duplicate pivot row.
- Marking a cell twice: one live record per equipment per scheduled date.
- Equipment or history id from another schedule: rejected.
- Removed item with earlier marks still prints.
- Old history rows without `scheduled_date` still show under their `pms_date` month.

## Tasks
1. Migration + models: pivot `removed_at, removed_by, removal_reason, removal_remarks`; history `scheduled_date, reason`.
   `PMS::equipments()` = active only; `PMS::allEquipments()` = all.
2. `App\Services\PmsAttendanceService` + `PmsAttendanceController`; tests `tests/Feature/PmsAttendanceTest.php` first.
   Routes: `ict-pms.marks.store|destroy`, `ict-pms.equipment.remove|restore`.
3. Fixes in `PMSController` (show props, assign restores, update keeps dates) and `SeedPmsSchedule`.
4. `resources/js/Composables/pmsSheet.js` (cell and count logic) with `tests/js/pmsSheet.test.mjs` first.
5. UI: `PMSEquipments.vue` + `resources/js/Components/PMS/{TrackerTable,TrackerCards,MarkModal,RemoveModal,PrintSheet}.vue`.
6. Verify: PHP + JS tests, build, screenshots desktop/phone day/night, horizontal scroll measured.
