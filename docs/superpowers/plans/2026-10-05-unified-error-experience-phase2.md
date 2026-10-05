# Unified Error Experience — Phase 2 (Migration) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (user chose native/inline). Steps use checkbox (`- [ ]`) syntax.

**Goal:** Replace ad-hoc `Swal.fire('Error', …)` failure popups with the Phase 1 error panel, module by module, so every failure shows the same illustrated panel with fix steps and a reference ID.

**Architecture:** Extend `showError` with a `fallback` message, add a small codemod script that rewrites only the two mechanical patterns (axios `catch` and Inertia `onError`), then apply it one module batch at a time with a reviewed diff, build, and tests per batch. Intentional business-rule popups are left alone.

**Tech Stack:** Vue 3 (plain JS), Inertia 2, axios, `node --test`, a Node codemod (no new dependencies).

**Spec:** `docs/superpowers/specs/2026-10-05-unified-error-experience-design.md` (Rollout → Phase 2). Phase 1 plan: `docs/superpowers/plans/2026-10-05-unified-error-experience.md`.

## Scope (measured 2026-10-05)

- 103 `Swal.fire('Error', …)` sites in 98 files: **59** axios-catch style (`err.response?.data?.message ?? '…'`), **24** Inertia errors-bag style (`Object.values(e)[0]`), **20** other (manual review).
- 38 more error-icon Swals with custom titles (`Not approved`, `Declined`, `Could not save`, `Filing Not Allowed`): **out of scope** — these are deliberate business-rule messages, not failures. Left unchanged.
- 202 `onError` handlers: only those that call `Swal.fire('Error'…)` are touched.

## Global Constraints

- Plain JS only; imports use `@/Composables/useErrorHandler` and `@/Utils/errors/normalizeError`.
- Never change success popups, confirm dialogs, or titled business-rule popups.
- Keep each site's existing fallback wording: pass it as `showError(err, { fallback: '…' })` so the user still sees the same sentence when the server sends no message.
- Stage files by name; one commit per module batch; commits end with
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp`.
- Frontend build runs on the host: `npm run build`; JS tests: `npm run test:js`.
- No deploy or merge to `main` without the user saying so.

## Review Focus

- A migrated catch that previously also did cleanup (`loading = false`, `modal = false`) must keep that cleanup — the codemod replaces only the `Swal.fire(...)` expression, never surrounding statements.
- A site where `err` is not the axios error (e.g. a string or Inertia bag) must not be passed to the axios branch — codemod matches only `err|e|error`.`response?.data?.message` shapes and skips the rest for manual review.
- `Swal` import left unused after a file's last error popup is migrated must be removed only if no other `Swal.` use remains.
- 422 from axios (field errors) must now show the field list in the panel.

## File Structure

- Modify `resources/js/Utils/errors/normalizeError.js` — accept `{ fallback }`.
- Modify `resources/js/Composables/useErrorHandler.js` — `showError(input, opts)`.
- Create `scripts/migrate-error-popups.mjs` — codemod (dry-run by default, `--write` to apply, `--dir` to scope).
- Create `tests/js/migrateErrorPopups.test.mjs` — codemod unit tests.
- Modify the ~98 Vue/JS files, in batches (below).

---

### Task 1: `fallback` option in the handler

**Files:** Modify `resources/js/Utils/errors/normalizeError.js`, `resources/js/Composables/useErrorHandler.js`; Test `tests/js/normalizeError.test.mjs`

**Interfaces:**
- Produces: `normalizeError(input, opts = {})` and `showError(input, opts = {})` where `opts.fallback?: string` replaces the *catalog* message only when the server supplied no usable message (no `data.message`, not an Inertia/server payload).

- [ ] **Step 1: Write failing tests** (append to `tests/js/normalizeError.test.mjs`)

```js
test('fallback replaces the generic message when the server sent none', () => {
  const p = normalizeError({ response: { status: 500, data: '<html>x</html>' } }, { fallback: 'Failed to save attendance.' })
  assert.equal(p.message, 'Failed to save attendance.')
})

test('fallback never overrides a server-provided message', () => {
  const p = normalizeError({ response: { status: 422, data: { message: 'Only draft activities can be edited.' } } }, { fallback: 'Failed.' })
  assert.equal(p.message, 'Only draft activities can be edited.')
})

test('fallback never overrides a full server payload', () => {
  const payload = { status: 500, code: 'server_error', title: 't', message: 'catalog', fixes: [], reference: 'ERR-9' }
  assert.equal(normalizeError({ response: { status: 500, data: payload } }, { fallback: 'x' }).message, 'catalog')
})
```

- [ ] **Step 2: Run** `npm run test:js` — Expected: 3 new FAIL.
- [ ] **Step 3: Implement.** In `normalizeError`, after building `base` in the generic-response branch and in the no-response branch, apply `if (opts.fallback && !serverMessage) base.message = opts.fallback` where `serverMessage` is true only if `data.message` was used. `showError = (input, opts) => { const next = normalizeError(input, opts) … }`.
- [ ] **Step 4: Run** `npm run test:js` — Expected: all pass.
- [ ] **Step 5: Commit** `feat(errors): fallback message option for showError`.

---

### Task 2: Codemod

**Files:** Create `scripts/migrate-error-popups.mjs`; Test `tests/js/migrateErrorPopups.test.mjs`

**Interfaces:**
- Produces: `export function migrateSource(source: string): { output: string, changes: number, manual: string[] }` (pure, no I/O); CLI `node scripts/migrate-error-popups.mjs [--write] [--dir <path>]` printing per-file change counts and a `manual:` list of skipped sites with line numbers.

Rewrites (exact patterns only):
1. `Swal.fire('Error', X.response?.data?.message ?? 'FALLBACK', 'error')` → `showError(X, { fallback: 'FALLBACK' })` where `X` ∈ `err|e|error`.
2. `Swal.fire('Error', X.response?.data?.message || 'FALLBACK', 'error')` → same.
3. `Swal.fire('Error', Object.values(X)[0], 'error')` where `X` ∈ `e|errors|err` inside an `onError` → `showError({ errors: X })`.
4. After a rewrite, ensure `import { useErrorHandler } from '@/Composables/useErrorHandler'` and `const { showError } = useErrorHandler()` exist in `<script setup>` (insert after the last top-level import / before first `const`); remove the `Swal` import only if no `Swal.` remains.
Anything else containing `Swal.fire('Error'` is reported under `manual:` with its line number and left untouched.

- [ ] **Step 1: Write failing tests** covering: pattern 1 with `??`, pattern 1 with `||`, pattern 3, an unmatched site reported as manual and unchanged, the import/composable injected once, `Swal` import kept when other `Swal.` uses remain, and removed when none remain, and a file with no matches returned byte-identical.
- [ ] **Step 2: Run** `node --test tests/js/migrateErrorPopups.test.mjs` — Expected: FAIL (module missing).
- [ ] **Step 3: Implement** `migrateSource` with anchored regexes (no AST dependency) and the CLI wrapper (walk `resources/js` for `.vue`/`.js`, skip `Components/Errors`, `Pages/Errors`, `Composables/useErrorHandler.js`).
- [ ] **Step 4: Run** the test — Expected: all pass. Also run the CLI in dry-run on the whole tree and save the summary: expect roughly 59 + 24 changes and ~20 manual.
- [ ] **Step 5: Commit** `chore(errors): codemod for migrating error popups`.

---

### Task 3: Migrate in module batches

One batch per top-level module directory, in this order (largest first): `HumanResource`, `Recruitment`, `LnD`, `ClassRecord`, `FacultyLoading`, `HR`, `HomeroomAttendance`, `VehicleRequests`, `FacilityRequests`, `DataManagement`, `Composables`, `ServiceRequests`, `Library`, `ITJobRequests`, `Guidance`, then all remaining directories together.

For each batch:

- [ ] **Step 1:** `node scripts/migrate-error-popups.mjs --dir resources/js/Pages/<Module>` (dry-run); read the printed changes and `manual:` list.
- [ ] **Step 2:** `--write`; `git diff --stat` and read the full diff for the batch (it is small: a few lines per file).
- [ ] **Step 3:** Hand-fix the `manual:` sites in that batch where the intent is clearly a failure popup (use `showError(err, { fallback })` or `showError({ errors })`); leave any that are deliberate business messages and note them.
- [ ] **Step 4:** `npm run build` — Expected: success. `npm run test:js` — Expected: all pass.
- [ ] **Step 5:** Commit by file name: `refactor(errors): <Module> failures use the unified error panel`.

After the last batch:

- [ ] **Step 6:** `grep -rn "Swal.fire('Error'" resources/js` — Expected: only deliberate leftovers, each listed in the final report with its reason.

---

### Task 4: Verification

- [ ] **Step 1:** `npm run build`, `npm run test:js`, and PHP `tests/Feature/Errors tests/Unit/Errors tests/Feature/ALP` — all green.
- [ ] **Step 2:** In the dev browser (unauthenticated pages only, since dev login is Google-only): confirm the panel still appears for an offline POST and does not duplicate. Report that logged-in page flows could not be click-tested and list the highest-traffic migrated pages for the user to spot-check.
- [ ] **Step 3:** Final report with counts migrated / left manual / left deliberate. Do not merge or deploy.

## Self-Review

- Coverage: both mechanical patterns (59 + 24), the manual remainder (20), explicit exclusion of 38 titled business popups, fallback wording preserved, unused-import cleanup, per-batch build and tests.
- Risk: the codemod changes behavior from a blocking Swal to a non-blocking panel; call sites that relied on Swal's promise (`await Swal.fire(...)` then continue) are caught by the "replace only the expression" rule and reviewed in each batch diff.
- Known limit: no logged-in click-through is possible in this environment; user spot-check list is part of Task 4.
