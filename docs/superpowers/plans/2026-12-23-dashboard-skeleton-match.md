# Dashboard Skeleton Match Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** The placeholder shown while opening the main dashboard matches the dashboard that loads.

**Architecture:** A new `home` shape, used only by `/dashboard` and `/`, mirrors the grid classes of `Pages/Dashboard.vue` and `FacultyCidPanel.vue`. The browser remembers per user which variant (staff or faculty) the dashboard last showed. Front-end only.

**Tech Stack:** Vue 3 `<script setup>`, Tailwind 3, `node --test`.

**Spec:** approved in conversation, 2026-12-23 (approach 1 and four steps).

## Global Constraints

- Plain JavaScript. Theme utilities only, no hex colours. Day, night, desktop and 390 px.
- Other shapes unchanged. No server changes. No push, merge or deploy.

## Review Focus

1. Storage blocked (iOS private mode): navigation still works, staff variant shown.
2. Two people share one browser: one never gets the other's variant.
3. Dashboard layout edited later: the placeholder drifts; a test pins the shared grid classes.

### Task 1: Variant memory and shape

**Files:** Create `resources/js/Composables/homeVariant.js`; modify `resources/js/Composables/pageSkeleton.js`; test `tests/js/pageSkeleton.test.mjs`.

**Produces:** `rememberHomeVariant(userId, isFaculty, storage?)`, `recalledHomeVariant(userId, storage?) -> 'faculty'|'staff'`, `shapeFor('/dashboard' | '/') === 'home'`.

- [ ] Failing tests: shapes; remembered per user; throwing storage returns `'staff'`.
- [ ] Implement; `npm run test:js` passes.

### Task 2: Skeleton and width

**Files:** Create `resources/js/Components/HomeSkeleton.vue`; modify `PageSkeleton.vue`, `LoadingRegion.vue`, `Pages/Dashboard.vue`; test as above.

- [ ] Failing tests: `type === 'home'` branch; grid classes shared by page and skeleton; overlay holds `max-w-[1600px]`; Dashboard calls `rememberHomeVariant`.
- [ ] `HomeSkeleton.vue`: hero card, 5-cell strip (staff) or faculty rows, then the two columns. No "Dashboard" heading.
- [ ] `npm run test:js` and `npm run build` pass.

### Task 3: Visual check

- [ ] Throwaway `_preview/sk-*` harness: real dashboard beside the placeholder, staff and faculty, desktop and 390 px, day and night. Compare block positions, adjust, delete the harness.
- [ ] Commit by name on `devoct2026`.

### Task 4: Module and student dashboards (added 2026-12-23)

- [x] `Composables/dashboardLayouts.js` holds one layout per dashboard address; `Components/BlockSkeleton.vue` draws it; `shapeFor` returns `module` for those addresses.
- [x] Heights measured against the real pages at 1440 px with sample data.
