# Page-Shaped Skeleton Loading Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Skeletons that look like the page being opened, and no blanking while filtering the current page.

**Architecture:** One module-level navigation state, installed once in `app.js`, outlives the per-page layouts. Pure functions decide the kind of load and the page shape. Layouts draw the skeleton as an **overlay on top of the slot**, which stays mounted.

**Tech Stack:** Vue 3 `<script setup>`, Inertia 2 router events, Tailwind 3 theme variables, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-22-skeleton-loading-design.md`

## Global Constraints

- Show delay 150 ms; minimum visible 300 ms.
- Full skeleton only for a non-async GET to a different path. Same path: keep content, slight dim, thin progress line.
- Colours from theme variables or utilities only, never fixed hex. Must work in night mode and on iOS Safari; static under `prefers-reduced-motion`.
- No gradient text, glass effects or blobs. Indigo-dominant.
- Plain JavaScript, no TypeScript. Verify at desktop and 390 px, day and night.
- Never `git add -A`; stage by name. No push, merge to `main` or deploy.
- Commit messages end with the session's attribution lines.

## Review Focus

1. A page that needs its DOM in `onMounted` (charts, FullCalendar) opens during the 300 ms hold: it must render normally, so the slot is never `v-if`'d or `display:none`'d (Task 3).
2. A second link is clicked while the skeleton is up: no flash, no stuck skeleton (Task 2).
3. A visit errors, is cancelled or the session expired: loading state clears (Task 2).
4. Typing in a search box on a slow connection: focus and typed text survive (Tasks 2, 3).
5. Printing while something loads: no skeleton or veil on paper (Task 3).

---

## File Structure

| File | Responsibility |
|---|---|
| `resources/js/Composables/pageSkeleton.js` | Pure decisions: kind of visit, shape, title |
| `resources/js/Composables/navigationLoading.js` | New. Timing controller and shared reactive state |
| `resources/js/Components/PageSkeleton.vue` | The seven shapes |
| `resources/js/Components/LoadingRegion.vue` | New. Wraps a layout's slot: overlay, veil, progress line |
| `resources/js/Components/SkeletonRows.vue` | New. In-panel placeholders (phase 3) |
| `resources/css/app.css` | `.skeleton` and `.skeleton-group` |

## Phase 1: foundation

### Task 1: Decisions

**Files:** Modify `resources/js/Composables/pageSkeleton.js`; test `tests/js/pageSkeleton.test.mjs`

**Interfaces — Produces:**
- `isPageChange(visit)` (unchanged)
- `navigationKind(visit, currentPath) -> 'page' | 'refresh' | null`
- `shapeFor(pathname) -> 'dashboard'|'list'|'detail'|'form'|'cards'|'calendar'|'chat'`
- `titleFor(pathname, menuItems) -> string | null`

`visit.url` is a `URL`. Trailing slashes are ignored when comparing paths.

- [ ] **Step 1: Add failing tests**

```js
const get = (path, extra = {}) => ({ method: 'get', async: false, url: new URL(path, 'http://x.test'), ...extra })

test('a different path is a page load, the same path is a refresh', () => {
  assert.equal(navigationKind(get('/users'), '/dashboard'), 'page')
  assert.equal(navigationKind(get('/document-tracking?search=a'), '/document-tracking'), 'refresh')
  assert.equal(navigationKind(get('/users/'), '/users'), 'refresh')
  assert.equal(navigationKind(get('/users', { async: true }), '/dashboard'), null)
  assert.equal(navigationKind(get('/users', { method: 'post' }), '/dashboard'), null)
})

test('the shape follows the address', () => {
  const cases = {
    '/dashboard': 'dashboard', '/library/dashboard': 'dashboard', '/atlas-sentinel/health-dashboard': 'dashboard',
    '/users/create': 'form', '/users/5/edit': 'form', '/profile': 'form',
    '/calendar': 'calendar', '/class-records/4/section-calendar': 'calendar', '/chat': 'chat',
    '/users/5': 'detail', '/cycles/9f1c2b7a-1d2e-4c3b-9a8f-0123456789ab': 'detail',
    '/student-portal/learn': 'cards', '/users': 'list', '/': 'dashboard',
  }
  for (const [path, shape] of Object.entries(cases)) assert.equal(shapeFor(path), shape, path)
})

test('the title comes from the sidebar menu, including child items', () => {
  const menu = [{ type: 'section', label: 'Admin' }, { label: 'HR', children: [{ label: 'Employees', href: 'http://x.test/users' }] }]
  assert.equal(titleFor('/users', menu), 'Employees')
  assert.equal(titleFor('/nowhere', menu), null)
})
```

- [ ] **Step 2:** `npm run test:js` → the new tests FAIL (not exported).
- [ ] **Step 3:** Implement. `shapeFor` order: `SHAPE_OVERRIDES` (`'/'`: dashboard, `'/profile'` and `'/student-portal/profile'`: form, `'/student-portal/learn'`: cards); last segment `dashboard` or `*-dashboard`; `create`/`edit`; `calendar` or `*-calendar`; first segment `chat`; last segment all digits or UUID → detail; else list. `titleFor` compares `new URL(item.href, 'http://x').pathname` and ignores section entries.
- [ ] **Step 4:** `npm run test:js` → PASS.
- [ ] **Step 5:** Commit both files: `feat(ui): decide skeleton kind and shape from the address`

### Task 2: Timing and shared state

**Files:** Create `resources/js/Composables/navigationLoading.js`, `tests/js/navigationLoading.test.mjs`; modify `resources/js/app.js`

**Interfaces**
- Consumes: `navigationKind` (import it with a relative `./pageSkeleton.js` path so node can load it).
- Produces:
  - `createLoadingController({ onChange, delay = 150, min = 300, now = Date.now, setTimer = setTimeout, clearTimer = clearTimeout }) -> { start(kind, path), finish() }`; `onChange` receives `{ mode: null|'page'|'refresh', path: string|null }`
  - `navigationLoading`: a Vue `reactive({ mode: null, path: null })`
  - `installNavigationLoading(router, getPath = () => window.location.pathname)`

Rules: `start` cancels any pending hide. If a skeleton is already visible, a new `page` start only updates `path`, and a `refresh` start leaves it alone. `finish` cancels a not-yet-shown timer; hides `refresh` at once; hides `page` after `max(0, min - shownFor)`. The installer ignores `async` and non-GET visits on both `start` and `finish`.

- [ ] **Step 1: Write failing tests** with a fake clock (`tick(ms)` running due timers) and a `last` state captured from `onChange`:

| Test name | Steps → expected `last.mode` |
|---|---|
| `a quick load never shows` | start page; tick 100; finish; tick 500 → never non-null |
| `a slow load shows after 150 ms` | start page; tick 149 → null; tick 1 → `'page'` |
| `once shown it stays 300 ms` | start; tick 150; finish; tick 299 → `'page'`; tick 1 → null |
| `a second click keeps the skeleton up` | start page `/a`; tick 150; finish; start page `/b` → `'page'`, path `/b`, no null in between |
| `a failed or cancelled visit clears` | start; tick 1000; finish → null immediately |
| `a refresh shows and clears without a hold` | start refresh; tick 150 → `'refresh'`; finish → null |
| `background and save visits are ignored` | fake router; emit start/finish for `async: true` and `post` while a page load is up → still `'page'` |

- [ ] **Step 2:** `npm run test:js` → FAIL (module missing).
- [ ] **Step 3:** Implement; call `installNavigationLoading(router)` once in `app.js`, before `createInertiaApp`.
- [ ] **Step 4:** `npm run test:js` → PASS.
- [ ] **Step 5:** Commit: `feat(ui): shared navigation loading state`

### Task 3: Overlay, shimmer and AdminLayout

**Files:** Create `resources/js/Components/LoadingRegion.vue`; modify `resources/js/Layouts/AdminLayout.vue` (the `isNavigating` block, its router listeners, the `page-fade` markup and styles), `resources/js/Components/PageSkeleton.vue`, `resources/css/app.css`, `tests/js/pageSkeleton.test.mjs`

**Interfaces**
- Consumes: `navigationLoading`, `shapeFor`, `titleFor`.
- Produces:
  - `<LoadingRegion :menu="menuItems">` with a default slot
  - `<PageSkeleton :type="shape" :title="string|null" />`
  - CSS: `.skeleton` (a tinted block), `.skeleton-group` (container carrying one moving sheen)

- [ ] **Step 1: Replace the two source checks on `AdminLayout`** with:

```js
const region = readFileSync(new URL('../../resources/js/Components/LoadingRegion.vue', import.meta.url), 'utf8')
const skeleton = readFileSync(new URL('../../resources/js/Components/PageSkeleton.vue', import.meta.url), 'utf8')

test('the page stays mounted under the skeleton', () => {
  assert.match(layout, /<LoadingRegion/)
  assert.doesNotMatch(layout, /isNavigating/)
  assert.doesNotMatch(region, /<slot[^>]*v-(if|else|show)/)
})

test('nothing from loading is printed', () => assert.match(region, /print:hidden/))

test('the skeleton has no fixed colours and no logo loader', () => {
  assert.doesNotMatch(skeleton, /#[0-9a-fA-F]{6}/)
  assert.doesNotMatch(skeleton, /AtlasMarkLoader/)
})
```

- [ ] **Step 2:** `npm run test:js` → FAIL.
- [ ] **Step 3: CSS.** `.skeleton` background `rgb(var(--bg-slate-100))`. `.skeleton-group` is `relative overflow-hidden`; its `::after` is a full-size gradient moved with `transform: translateX(-100% → 100%)`, 1.6 s, `pointer-events: none`. Sheen is white at about 0.7 in light, 0.05 under `:root.dark`, with a faint `--bg-indigo-100` edge. No animation and no `::after` under reduced motion.
- [ ] **Step 4: `LoadingRegion.vue`.** A `relative` wrapper around an always-rendered slot.
  - `mode === 'page'`: absolute `inset-0` `bg-canvas` overlay, `min-h-[70vh]`, holding `PageSkeleton` in a `sticky top-16` box so it is visible on a scrolled page. The slot wrapper gets `inert`. Overlay fades out in 160 ms.
  - `mode === 'refresh'`: a `pointer-events-none` veil (`bg-canvas/40`, absolute) plus a 2 px indigo bar at the top. Do not set opacity on the content itself (it would trap page modals in a new stacking context).
  - Both carry `print:hidden`, `z-[5]`.
- [ ] **Step 5: AdminLayout.** Wrap `EnforcementBanner` and the slot in `LoadingRegion`; delete `isNavigating`, `navTimer`, the start/finish listeners, the `page-fade` transition and its styles, and unused imports. Keep the `navigate` listener.
- [ ] **Step 6:** Restyle the existing three shapes with `.skeleton` inside one `.skeleton-group`; show `title` as a real heading when given; remove the teleported loader.
- [ ] **Step 7:** `npm run test:js && npx eslint resources/js/Components/LoadingRegion.vue resources/js/Components/PageSkeleton.vue resources/js/Layouts/AdminLayout.vue && npm run build` → all pass.
- [ ] **Step 8:** Commit: `feat(ui): skeleton overlay that keeps the page mounted`

## Phase 2: page shapes

### Task 4: Seven shapes

**Files:** Modify `resources/js/Components/PageSkeleton.vue`; test `tests/js/pageSkeleton.test.mjs`

**Interfaces — Consumes:** the shape names from Task 1.

- [ ] **Step 1: Failing test**

```js
test('every shape has its own layout', () => {
  for (const s of ['dashboard', 'detail', 'form', 'cards', 'calendar', 'chat']) assert.match(skeleton, new RegExp(`type === '${s}'`), s)
})
```

- [ ] **Step 2:** `npm run test:js` → FAIL.
- [ ] **Step 3:** Build the shapes from the spec sketches: `dashboard` 4 stat cards (2 columns on phones) + chart 2/3 and list 1/3; `list` title + button, toolbar, 8 rows; `detail` avatar + name, 3 tabs, label/value grid; `form` two-column fields, save/cancel; `cards` 6 cards, 1/2/3 columns; `calendar` toolbar + 7×5 grid; `chat` conversation list beside message pane (list only on phones). Card surface is `app-card`; `list` rows match `AppTable` padding (`px-4 py-3`).
- [ ] **Step 4:** `npm run test:js && npm run build` → PASS.
- [ ] **Step 5: Screenshots.** Using the Vite preview harness with a stubbed layout, capture all seven shapes at 1440 px and 390 px, day and night (28 images) in the session scratchpad. Pass: no horizontal scroll at 390 px, no bright blocks at night. Show the user.
- [ ] **Step 6:** Commit: `feat(ui): page-shaped skeletons`

## Phase 3: consistency

### Task 5: Shared rows and AppTable

**Files:** Create `resources/js/Components/SkeletonRows.vue`; modify `resources/js/Components/AppTable.vue`

**Interfaces — Produces:** `<SkeletonRows :rows="4" variant="rows|cards|media" height="h-14" label="Loading" />` — root has `role="status"`, `aria-busy="true"`, `aria-label`, class `skeleton-group`. `cards` is a 1/2/3 column grid; `media` is avatar plus two lines.

- [ ] **Step 1:** Create the component.
- [ ] **Step 2:** `AppTable`: desktop loading cells use `.skeleton`, `animate-pulse` removed, scroller gets `skeleton-group` while loading; mobile loading uses `<SkeletonRows variant="media">`. Props unchanged.
- [ ] **Step 3:** `npm run build` → PASS; screenshot a loading table at both widths, day and night.
- [ ] **Step 4:** Commit: `feat(ui): AppTable uses the shared skeleton`

### Task 6: Replace hand-made pulses and panel "Loading…" text

**Files (modify):**
- Pulses: `Components/Access/{AuditTab,UsersTab,MatrixTab,RolesTab,DelegationsTab}.vue`, `Components/Mfa/WatchtowerMfaTab.vue`, `Components/Atlas/{AtlasGoUsersCard,ActiveUsersCard}.vue`, `Components/Impersonation/ViewAsPicker.vue`, `Components/Help/HelpDrawer.vue`, `Pages/HomeroomAttendance/Monitor/Index.vue`, `Pages/CID/ALP/components/{AlpActivityFormEditor,AlpNotices}.vue`, `Pages/Atlas/ModulesDashboard.vue`, `Pages/Approvals/InboxDrawer.vue`
- Panel text: every `Loading…`/`Loading...` that is the sole content of a waiting panel, list or grid (`grep -rnE 'Loading[^<"{}]{0,40}(…|\.\.\.)' resources/js --include='*.vue'`)

**Interfaces — Consumes:** `SkeletonRows`.

**Stays as is:** button labels, `<option>` text, small inline field hints, `…OrData` error branches, progress bars, status pulses (live dots, `BoltIcon`, SOS, chat connection), "Loading from Google Drive…".

- [ ] **Step 1:** Replace the pulse blocks, keeping row count and height. Keep any sentence that tells the user something (ModulesDashboard's "first load can take a little while").
- [ ] **Step 2:** Replace panel text, keeping any `error ||` branch intact and passing the old sentence as `label`.
- [ ] **Step 3:** `grep -rn animate-pulse resources/js --include='*.vue'` → only status pulses and progress bars remain.
- [ ] **Step 4:** `npm run test:js && npm run build && npm run lint` → PASS, no new suppressions.
- [ ] **Step 5:** Commit by name: `feat(ui): one loading style for panels and lists`

### Task 7: Student Portal

**Files:** Modify `resources/js/Layouts/StudentPortalLayout.vue`; test `tests/js/pageSkeleton.test.mjs`

**Interfaces — Consumes:** `LoadingRegion` (no `menu`; the prop defaults to `[]`).

- [ ] **Step 1: Failing test:** read the portal layout and `assert.match(portal, /<LoadingRegion>\s*<slot \/>\s*<\/LoadingRegion>/)`.
- [ ] **Step 2:** `npm run test:js` → FAIL.
- [ ] **Step 3:** Wrap the slot in `LoadingRegion`.
- [ ] **Step 4:** `npm run test:js && npm run build` → PASS; screenshot at 390 px, day and night.
- [ ] **Step 5:** Commit: `feat(ui): skeleton loading in the Student Portal`

## Final check

- [ ] `npm run test:js`, `npm run lint`, `npm run build` pass.
- [ ] With network throttled in the preview harness: typing in a search field during a same-path reload keeps focus and text.
- [ ] Hand the user a click-through list for the signed-in app: a dashboard, a list, a record, a form, calendar, chat, Document Tracking search, the portal; night mode and phone.
