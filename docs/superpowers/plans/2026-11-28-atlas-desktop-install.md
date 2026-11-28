# Atlas Desktop Install (PWA) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Employees can install Atlas on a Windows or macOS computer after logging in.

**Architecture:** A static web app manifest plus generated icons makes Atlas installable. A small pure module decides what each browser can do, a composable holds the install state, and a corner card plus a Help-menu item show it. No new service worker and no caching.

**Tech Stack:** Vue 3 (`<script setup>`, plain JS), Inertia 2, Tailwind 3, `node --test`, Python + Pillow (icon generation, run once locally).

**Spec:** `docs/superpowers/specs/2026-11-28-atlas-desktop-install-design.md`

## Global Constraints

- No new npm or Composer packages. No database change. No TypeScript.
- No offline use and no page caching; no `fetch` handler in any service worker.
- Install offer: employees (`auth.user.isEmployee`) on Windows and macOS computers only.
- Name "Atlas"; `display: standalone`; `start_url: /dashboard`; theme colour `#0088F0`.
- Icons 192 and 512: white background, logo moved 3% of logo width left; separate maskable versions.
- "Not now" hides the card for 30 days.
- UI: Atlas blue (`indigo` scale), Heroicons 24 outline, no gradients or glass.
- Run JS tests with `npm run test:js`. Stage files by name. The tree has unrelated uncommitted changes (PDS WES files and others): never stage them.
- Do not push or deploy.

## Review Focus

1. Storage blocked or corrupt (private window, junk in the key): no crash; the card behaves as never dismissed. (Task 2)
2. iPad Safari, which reports itself as a Mac: no offer. (Task 2)
3. Chrome where Atlas is already installed, or the browser never sends the install event: no card, and the menu explains what to do. (Task 2)
4. A student or parent: no card, no menu item, and no manifest on student portal pages. (Tasks 1, 3)
5. User cancels the browser's confirmation: card snoozes 30 days, with no error and no dead button. (Task 2)

---

### Task 1: Manifest, icons, theme colour, server rule

**Files:**
- Create: `scripts/generate-pwa-icons.py`, `public/manifest.json`, `public/images/pwa/{icon-192,icon-512,maskable-192,maskable-512}.png`, `tests/js/pwaManifest.test.mjs`
- Modify: `public/apple-touch-icon.png`, `resources/views/app.blade.php:10-12`, `docker/nginx-app.conf:147`

**Interfaces:**
- Produces: `/manifest.json` and the four icons.

- [ ] **Step 1: Write the failing test** `tests/js/pwaManifest.test.mjs`. Read files relative to the repo root; read PNG width and height from bytes 16–23.
  - `manifest describes a standalone Atlas app`: `name` and `short_name` are `'Atlas'`; `id` and `start_url` are `'/dashboard'`; `scope` is `'/'`; `display` is `'standalone'`; `theme_color` is `'#0088F0'`; `background_color` is `'#FFFFFF'`.
  - `every icon exists at its declared size`: four entries, sizes `192x192` and `512x512` for each of `purpose` `any` and `maskable`; strip `?v=1` before opening.
  - `page shell links the manifest with Atlas blue`: `app.blade.php` contains `<meta name="theme-color" content="#0088F0">`, contains `rel="manifest" href="/manifest.json"` inside an `@unless(request()->is('student-portal', 'student-portal/*'))` block, contains `apple-touch-icon.png?v=3`, and has no `#0A2A5E`.
  - `push worker is never long-cached`: `docker/nginx-app.conf` contains `^/(sw|crcmis-sw|atlas-sw)\.js$`.
  - `no service worker caches pages`: `public/atlas-sw.js` does not match `/addEventListener\(\s*['"]fetch['"]/`.
- [ ] **Step 2:** `npm run test:js` → the new tests FAIL (the last one already passes).
- [ ] **Step 3: Write `scripts/generate-pwa-icons.py`** from `public/images/atlas-mark.png`, cropped to its bounding box. Logo is centred, then moved left by `round(0.03 * logo_width)`.
  - `icon-{S}.png`: logo `0.625*S` (320 at 512, matching the approved preview); white rounded tile, radius `112/512*S`, transparent outside. Draw the mask at 4x and downscale.
  - `maskable-{S}.png`: logo `0.56*S`, full-bleed white square. The script asserts every non-white pixel lies within `0.4*S` of the canvas centre.
  - `public/apple-touch-icon.png`: 180px, logo `0.625*S`, full-bleed white square (Apple applies its own mask).
- [ ] **Step 4:** `python3 scripts/generate-pwa-icons.py` → exits 0. Open `icon-512.png` and `maskable-512.png` and check them by eye.
- [ ] **Step 5:** Write `public/manifest.json` with the values above plus `description: "PSHS-CRC Campus Management Information System"`; icon URLs end in `?v=1` (static files are cached 30 days). Edit `app.blade.php` and the nginx location regex as the tests describe.
- [ ] **Step 6:** `npm run test:js` → all PASS. `curl -sI http://localhost:8080/manifest.json` → `200`.
- [ ] **Step 7: Commit** these files by name: `feat(pwa): Atlas manifest, centred app icons, Atlas blue theme colour`.

### Task 2: Install logic

**Files:**
- Create: `resources/js/Utils/pwaInstall.js`, `resources/js/Composables/usePwaInstall.js`, `tests/js/pwaInstall.test.mjs`
- Modify: `resources/js/app.js` (side-effect import near the top, so the install event is caught before any page mounts)

**Interfaces:**
- Produces, in `pwaInstall.js` (pure, no Vue or `window`):
  - `installMode({ userAgent, maxTouchPoints, standalone, hasPrompt }) → 'hidden' | 'prompt' | 'safari' | 'chromium-manual' | 'unsupported'`
  - `shouldShowCard({ mode, dismissedUntil, installed, now }) → boolean`
  - `snoozeUntil(now) → number` (`now` + 30 days, in ms)
  - `isDesktopTarget(userAgent, maxTouchPoints) → boolean` (Windows or Mac, not phone or tablet)
- Produces, from `usePwaInstall()`: `{ mode, cardVisible, helpOpen, install(), notNow(), markInstalled(), openHelp(), closeHelp() }`; the first three are refs/computed.

- [ ] **Step 1: Write the failing tests** with real user-agent strings as constants (`CHROME_WIN`, `EDGE_WIN`, `CHROME_MAC`, `SAFARI17_MAC`, `SAFARI16_MAC`, `FIREFOX_MAC`, `FIREFOX_WIN`, `CHROME_ANDROID`, `SAFARI_IPHONE`, `CHROME_LINUX`). iPad is `SAFARI17_MAC` with `maxTouchPoints: 5`.

| Input | Expected `installMode` |
|---|---|
| any, `standalone: true` | `hidden` |
| Android, iPhone, iPad, Linux (even with `hasPrompt`) | `hidden` |
| Chrome Win / Chrome Mac / Edge Win with prompt | `prompt` |
| Chrome Win without prompt | `chromium-manual` |
| Safari 17 Mac | `safari` |
| Safari 16 Mac, Firefox Mac, Firefox Win | `unsupported` |

  - `shouldShowCard`: true for `prompt` and `safari` when never dismissed; false for `hidden`, `chromium-manual`, `unsupported`; false when `installed`; false one ms before `dismissedUntil`, true at it.
  - `dismissedUntil` of `null`, `NaN` or `'junk'` counts as never dismissed.
  - `snoozeUntil(1000) === 1000 + 30*24*60*60*1000`.
- [ ] **Step 2:** `npm run test:js` → FAIL, module not found.
- [ ] **Step 3: Implement `pwaInstall.js`.** Safari means `Version/N … Safari/` with no `Chrome`, `Chromium` or `Edg`; require `N >= 17`. Chromium means `Chrome/` is present.
- [ ] **Step 4:** `npm run test:js` → PASS.
- [ ] **Step 5: Implement `usePwaInstall.js`** with module-level state.
  - On `beforeinstallprompt`: only when `isDesktopTarget`, call `preventDefault()` and keep the event. On `appinstalled`: drop it and mark installed.
  - `standalone` comes from `matchMedia('(display-mode: standalone)').matches`.
  - localStorage keys `atlas_install_dismissed_until` and `atlas_install_done`; wrap every read and write in `try/catch`, keeping an in-memory value so "Not now" still works when storage throws.
  - `install()`: call `prompt()`, await `userChoice`, then discard the event (it is single-use). `accepted` → mark installed; `dismissed` or a thrown error → `notNow()`.
- [ ] **Step 6:** Add `import './Composables/usePwaInstall';` to `app.js`. `npm run test:js` → PASS.
- [ ] **Step 7: Commit** by name: `feat(pwa): install detection and state`.

### Task 3: Card, help dialog and menu item

**Files:**
- Create: `resources/js/Components/Layout/InstallAppCard.vue`, `resources/js/Components/Layout/InstallAppHelp.vue`
- Modify: `resources/js/Layouts/AdminLayout.vue` (mount both beside `ApprovalReminderModal`, with `v-if="user?.isEmployee"`), `resources/js/Components/Layout/HelpMenu.vue`

**Interfaces:**
- Consumes: `usePwaInstall()` from Task 2.

- [ ] **Step 1: `InstallAppCard.vue`**, shown when `cardVisible`. `fixed bottom-24 right-4 z-30 w-80`, so it sits above the Dyna launcher and under modals. `role="region"`, no backdrop, no focus grab. Icon `/images/pwa/icon-192.png?v=1`.
  - Title "Install Atlas on this computer"; text "Open it from your desktop or Dock."
  - Buttons "Not now" (`notNow`) and "Install". In `prompt` mode "Install" calls `install()`; in `safari` mode it reads "Show me how" and calls `openHelp()`.
- [ ] **Step 2: `InstallAppHelp.vue`**, a dialog using the existing `AppModal`, shown when `helpOpen`. Copy per mode:
  - `safari`: "In Safari's menu bar, choose File, then Add to Dock. This needs macOS Sonoma or later. If you don't see it, use Chrome or Edge." Buttons "Already installed" (`markInstalled`, close) and "Close".
  - `chromium-manual`: "Atlas may already be installed. Check your Start menu or Applications. Otherwise, click the install icon in the address bar, or use the browser menu to install this page as an app."
  - `unsupported`: "This browser can't install Atlas. Open Atlas in Google Chrome or Microsoft Edge."
- [ ] **Step 3: `HelpMenu.vue`**: add "Install desktop app" (`ComputerDesktopIcon`, hint "Open Atlas in its own window") above the separator, styled like its neighbours. Show it when `isEmployee` and `mode !== 'hidden'`. Click: close the menu, then `install()` in `prompt` mode, otherwise `openHelp()`.
- [ ] **Step 4:** `npm run test:js && npm run check:confirms && npm run check:actions && npm run check:pagination` → PASS. Then `npm run build` → succeeds.
- [ ] **Step 5: Visual check.** Dev login is Google only, so never forge a session. Preview the card and the three dialog states with the Vite preview and stub layout method, and screenshot at desktop width. Check that the card doesn't cover the Dyna launcher.
- [ ] **Step 6: Commit** by name: `feat(pwa): install card, instructions and Help menu item`.

### Task 4: Verification

- [ ] **Step 1:** In Chrome on `http://localhost:8080` (localhost counts as secure), use DevTools → Application → Manifest. Expected: no installability errors, four icons, and the maskable safe-area preview clips nothing. If the check needs a signed-in session, ask the owner to sign in.
- [ ] **Step 2:** Give the owner this checklist to run after deploy, once on Windows (Chrome or Edge) and once on macOS (Chrome and Safari). Record anything not run as not run.
  1. Install; the icon is centred in the Start menu or Dock; the window bar is Atlas blue.
  2. Google sign-in, sign-out, then sign-in again.
  3. Passkey sign-in or signing.
  4. A push notification opens the right page.
  5. PDF preview, print, file download, and a link that opens a new window.
  6. Reopen the installed app: no install card.
