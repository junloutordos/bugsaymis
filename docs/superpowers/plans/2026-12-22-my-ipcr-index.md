# My IPCR Index Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** `/employee-ipcr-v2` shows where the employee's IPCR stands, what to do next, and by when.

**Architecture:** the controller adds data to the existing Inertia page; a pure JS util and a new card component sit above the existing table; `journeyFor` supplies stage and headline.

**Tech Stack:** Laravel 12, Vue 3 + Inertia, Tailwind, PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-22-my-ipcr-index-design.md`

## Global Constraints
- No migrations or workflow changes; submit and sign stay on the detail page.
- Title "My IPCR". Navy primary text, sentence case, no gradients. Works at 390px and in night mode.
- No commits, pushes or deploys until asked. Leave the existing uncommitted leave-module files alone.

## Review Focus
1. Record on a closed period: read-only card, no delete.
2. No open period but past records: notice plus history.
3. Current period is not the newest open one (or none is current).
4. Record with no rows: "No rows yet", not "0 of 0".
5. Core weights within 0.5 of 100 are not blocked; out-of-term functions are not counted.

---

### Task 1: Page data
**Files:** `app/Services/IPCRV2/IpcrV2GenerationService.php`, `app/Http/Controllers/IPCRV2/EmployeeIpcrV2Controller.php`, test `tests/Feature/IPCRV2/EmployeeIpcrV2IndexTest.php` (new)

**Produces:**
- `IpcrV2GenerationService::readiness(User $user, IPCRRatingPeriod $period): array` → `['core' => int, 'support' => int, 'blocker' => ?string]`; same rules and messages as `generateTargets` (shared, not copied).
- `records[]`: existing fields + `period`, `core_items`, `support_items`, `status_logs.actor{id,name}`, `pending_requests_count`
- `openPeriods[]`: `id,label,year,semester,is_current,start_date,end_date,hr_deadline`
- `readiness`: map of period id → readiness, only for open periods without a record
- `supervisorName`: ?string, resolved by one private helper shared with `show`

- [ ] Write failing tests: `test_index_sends_progress_data_for_own_records_only`, `test_readiness_blocks_when_there_are_no_functions`, `test_readiness_blocks_core_weights_that_miss_100`, `test_readiness_allows_weights_within_tolerance`, `test_readiness_ignores_functions_from_another_term`
- [ ] Run, expect FAIL; implement; run the new file and `EmployeeIpcrV2ControllerTest`, `IpcrV2GenerationServiceTest`, expect PASS

### Task 2: Current-period card
**Files:** `resources/js/Utils/ipcrIndex.js` (new), `resources/js/Components/IPCRV2/IpcrV2CurrentPeriodCard.vue` (new), `EmployeeIpcrV2Index.vue`, test `tests/js/ipcrIndex.test.mjs` (new)

**Produces:**
- `pickPeriodId(openPeriods): number|null` — the `is_current` one, else the first
- `progressCounts(record): {total, targets, accomplishments}` — blank strings don't count
- `canDelete(record): boolean` — status New Target / Returned for Revision and `period.status !== 'closed'`
- `lastUpdate(record): string|null` — newest status log, else `updated_at`
- Card props: `period, record, readiness, supervisorName, busy`; emits `generate`, `open`

- [ ] Write failing tests for the four functions, including Review Focus 1, 3, 4; run `node --test tests/js/ipcrIndex.test.mjs`, expect FAIL
- [ ] Implement util, card (states: record / ready to generate / blocked / no open period) and mount it with the period picker
- [ ] `npm run test:js` passes; `npm run build` succeeds
- [ ] **Gate:** screenshot the card (desktop, 390px, night) and get the user's reaction before Task 3

### Task 3: History table, fixes, wording
**Files:** `EmployeeIpcrV2Index.vue`, `tests/js/ipcrIndex.test.mjs`

- [ ] Add failing compile-and-source test: title "My IPCR", `ipcrStatusClass`, `canDelete`, `final_adjectival_rating`, no local `statusBadgeColor`
- [ ] Implement: adjective and last-update columns; shared status colours; search only above 10 records and resets to page 1; full remarks (wrapped, not truncated); labelled rating on phones; delete via `canDelete` + `confirmAction`
- [ ] `npm run test:js`, `npm run build`, the three PHP test files pass; screenshot the whole page at desktop and 390px
