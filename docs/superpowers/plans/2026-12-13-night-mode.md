# Night Mode (Staff Side) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Staff can choose Light, Dark or System, and staff pages look right in dark.

**Architecture:** Tailwind colour utilities resolve to CSS variables, with separate dark values per utility type, switched by `.dark` on `<html>`. The choice lives on `users.appearance`; the server sets the class on first paint and a small script keeps it correct during Inertia navigation.

**Tech Stack:** Laravel 12, Inertia 2, Vue 3 (plain JS), Tailwind 3.4, `node --test`, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-13-night-mode-design.md`

## Global Constraints

- Light mode renders exactly as today: every light variable equals the original hex.
- Dark variables exist only inside `@media screen`.
- Modes are exactly `light`, `dark`, `system`; null means `light`.
- Do not set `darkMode` in `tailwind.config.js`; the new variant is `night:`.
- No new dependencies. No TypeScript.
- Work in a worktree on `feat/night-mode` cut from local `main`, not from `devoct2026` (it carries unfinished leave work).
- PHP tests: private database (`-e DB_DATABASE=bugsaymis_scratch_night -e OTEL_SDK_DISABLED=true`), one phpunit run at a time.
- Stage files by path. No push, merge or deploy.

## Review Focus

1. The operating system switches theme while the app is open in System mode: the page follows. (Task 2)
2. Saving the choice fails (offline, expired session): the old theme comes back and the user is told. (Task 4)
3. Going from a dark page to a print page and back: light, then dark again. (Task 2)
4. Signing out on a shared computer: the sign-in page is light. (Tasks 2, 3)
5. Exporting or printing while dark: the output is light. (Tasks 1, 5)

---

### Task 1: Colour variables

**Files:**
- Create: `tailwind.theme.js`, `tests/js/themePalette.test.mjs`
- Modify: `tailwind.config.js`, `resources/css/app.css`, `resources/js/Components/AppSwitch.vue:17`

**Interfaces:**
- Produces: utilities `bg-canvas` (light `#F4F8FC`, dark `#0B1220`), variant `night:`, class `.theme-light`; `buildTheme(colors)` returning `{ extend, plugin, light, dark }`, where `light`/`dark` map `--<bg|tx|bd>-<family>-<shade>` (plus `--bg-white`, `--bg-canvas`) to `"r g b"`.

The approved spike in `_preview/dm/tailwind.config.js` is the reference for the dark ramps. Differences from it: `slate`/`gray` text 400 is `#7D8DAA`; `success`/`warning`/`danger` use the emerald/amber/red ramps.

- [ ] **Step 1: Write the failing tests** in `tests/js/themePalette.test.mjs`
  - `light values equal the original hex`: for every variable, `light[v]` equals the rgb of the source colour (`--bg-white` is `255 255 255`).
  - `text is readable on the card`: contrast against `17 26 44` is ≥ 4.5 for `--tx-slate-{400..900}`, and ≥ 4.5 for `--tx-{indigo,success,warning,danger}-700`; contrast of each `-700` hue text against its own `-50` tint is ≥ 4.5.
  - `faint white stays white`: compile with `postcss([tailwindcss(config with content:[{raw}])])`; `bg-white/10` yields `255 255 255`, `bg-white/95` and `bg-white` yield `var(--bg-white)`.
  - `dark values are screen only`: in the compiled CSS `:root.dark` appears only inside `@media screen`; `.theme-light` declares the light values.
  - `night variant does not move dark:`: `dark:bg-black` still compiles under `@media (prefers-color-scheme: dark)`; `night:hidden` compiles to a `.dark` selector.
- [ ] **Step 2:** `npm run test:js` — the new file fails (module not found).
- [ ] **Step 3: Implement** `buildTheme` and wire it into `tailwind.config.js` (`backgroundColor`, `gradientColorStops`, `textColor`, `placeholderColor`, `borderColor`, `ringColor`). `backgroundColor.white` and `gradientColorStops.white` are functions of `{ opacityValue }`: literal white when `Number(opacityValue) < 0.5`, the variable otherwise.
- [ ] **Step 4:** In `app.css`, add the dark base rules from the spike's `dark.css` (`color-scheme`, body, inputs, unticked radio and checkbox, `.shadow-sm`), all inside `@media screen` and skipping `.theme-light` descendants; `.theme-light { color-scheme: light; color: #1e293b; }`. Do not carry over the logo `content:url` or `[class*="text-[#0"]` hacks. Change the `AppSwitch` knob to `bg-[#fff]`.
- [ ] **Step 5:** `npm run test:js` passes; `npx vite build` succeeds.
- [ ] **Step 6:** Commit `feat(theme): colour variables with dark values`.

### Task 2: Theme logic in the browser

**Files:**
- Create: `resources/js/Utils/theme.mjs`, `tests/js/theme.test.mjs`
- Modify: `resources/js/app.js`

**Interfaces:**
- Consumes: page prop `appearance = { mode, available, excluded: string[] }` (Task 3).
- Produces: `isDark(appearance, component, systemDark): boolean`; `applyTheme(dark: boolean): void` (toggles `html.dark`, sets `meta[name=theme-color]` to `#111A2C` or `#0088F0`, dispatches `atlas:theme` with `{ dark }`); `syncTheme(page?): void` (no argument = last page seen).

- [ ] **Step 1: Write the failing tests** (`isDark`, with `excluded = ['^Auth/', 'Print']`)

```js
assert.equal(isDark({ mode: 'dark', available: true, excluded }, 'Dashboard', false), true)
assert.equal(isDark({ mode: 'system', available: true, excluded }, 'Dashboard', true), true)
assert.equal(isDark({ mode: 'system', available: true, excluded }, 'Dashboard', false), false)
assert.equal(isDark({ mode: 'dark', available: true, excluded }, 'HR/Leave/PrintForm', true), false)
assert.equal(isDark({ mode: 'dark', available: false, excluded }, 'Dashboard', true), false)
assert.equal(isDark(undefined, 'Auth/Login', true), false)
```

- [ ] **Step 2:** `npm run test:js` fails.
- [ ] **Step 3: Implement** the three functions. In `app.js`, call `syncTheme` with the initial page, on `router.on('navigate')`, and on the `change` event of `matchMedia('(prefers-color-scheme: dark)')`.
- [ ] **Step 4:** `npm run test:js` passes.
- [ ] **Step 5:** Commit `feat(theme): apply the chosen theme across navigation`.

### Task 3: Saving the choice and first paint

**Files:**
- Create: `database/migrations/2026_12_14_100000_add_appearance_to_users.php`, `config/appearance.php`, `app/Support/Appearance.php`, `app/Http/Controllers/AppearanceController.php`, `tests/Feature/AppearanceTest.php`
- Modify: `routes/web.php` (beside `profile.update`), `config/impersonation.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/views/app.blade.php`

**Interfaces:**
- Produces: route `profile.appearance.update` (`PUT /profile/appearance`, body `{ mode }`, returns `{ mode }`); `Appearance::for(?User $user, Request $request): array{mode:string, available:bool, excluded:string[]}`; `Appearance::excludes(string $component): bool`.
- `config('appearance.excluded')` = `['^Auth/', '^StudentPortal/', 'Print', 'IdCard|DigitalId', 'Kiosk', 'Public', 'Verify', '^(Welcome|Developer)$']` (regex bodies valid in PHP and JS).

`available` is true only for a signed-in employee account (`isEmployeeAccount()`), past the second-factor prompt, not inside a view-as session. When false, `mode` is `light`. The migration adds a nullable `string('appearance', 6)`; write it with `down()`; save with `forceFill`.

- [ ] **Step 1: Write the failing tests** (role setup as in `tests/Feature/Impersonation/ImpersonationServiceTest.php`)
  - `test_employee_saves_a_mode`: put `dark` → 200, column is `dark`.
  - `test_unknown_mode_is_refused`: put `sepia` → 422, column null.
  - `test_guest_and_student_account_cannot_save`: guest redirected to login (401 for JSON); student account 403.
  - `test_view_as_cannot_save_and_shows_light`: during impersonation put → 403, target column unchanged, prop `appearance.available` false.
  - `test_first_paint_carries_the_class`: with `dark` saved, the dashboard HTML has `<html` with class `dark`; with null it does not.
  - `test_excluded_pages`: `excludes()` is true for `Auth/Login`, `HR/Leave/PrintForm`, `StudentPortal/Signature`; false for `Dashboard`, `HR/Leave/Index`.
- [ ] **Step 2:** `php artisan test --filter=AppearanceTest` fails.
- [ ] **Step 3: Implement.** Share `appearance` as a closure. In the blade, when available and the component is not excluded: mode `dark` prints `class="dark"` on `<html>`; mode `system` adds an inline `<script data-cfasync="false">` in `<head>`, before the styles, that adds the class when the OS is dark. Add the route name to `impersonation.blocked_routes`.
- [ ] **Step 4:** The filter passes; also run `--filter=Impersonation`.
- [ ] **Step 5:** Commit `feat(theme): save the appearance choice`.

### Task 4: The switch

**Files:**
- Create: `resources/js/Components/Layout/ThemeMenu.vue`
- Modify: `resources/js/Utils/theme.mjs`, `resources/js/Components/Layout/AdminTopbar.vue` (before `HelpMenu`), `tests/js/theme.test.mjs`

**Interfaces:**
- Consumes: `syncTheme`, route `profile.appearance.update`.
- Produces: `changeMode(page, mode, save, sync): Promise<boolean>` in `theme.mjs`.

- [ ] **Step 1: Write the failing tests:** success keeps the new `page.props.appearance.mode` and returns true; a `save` that rejects restores the old mode, calls `sync` again and returns false.
- [ ] **Step 2:** `npm run test:js` fails.
- [ ] **Step 3: Implement** `changeMode`, then `ThemeMenu`: sun/moon button (Heroicons) opening Light, Dark, System with the current one ticked and a "Beta" label; shown only when `appearance.available`; on failure show "Could not save your theme. Please try again."; keyboard and Escape behaviour like `HelpMenu`.
- [ ] **Step 4:** Tests and build pass.
- [ ] **Step 5:** Commit `feat(theme): Light / Dark / System switch`.

### Task 5: Shared parts and third-party pieces

**Files:**
- Modify: `resources/css/app.css`, `resources/js/Layouts/AdminLayout.vue`, `resources/js/Utils/chartTheme.js`, `resources/js/Components/{DigitalSignatureImage,DigitalSignaturePin,SignaturePad,RichTextEditor}.vue`, `resources/js/Components/Layout/SignatureSetupModal.vue`, `resources/js/Pages/{Profile/Signature,Issuances/Show,Quiz/Host,Auth/MfaSetup,DataManagement/Offices/Index,CSM/Offices,ITJobRequests/PMSEquipments}.vue`

**Interfaces:**
- Consumes: `.theme-light`, `bg-canvas`, `night:`, event `atlas:theme`.

- [ ] **Step 1:** `AdminLayout`: page `bg-canvas`; both logos get a white-logo twin (`atlas-logo-white.png`, `atlas-mark-white.png`) swapped with `night:hidden` / `hidden night:block`.
- [ ] **Step 2:** `theme-light` plus a white background on every signature image and pad and every QR code (Auth/MfaSetup is already always light: skip it), the rich-text editing surface, and the element passed to `html2pdf()` in `PMSEquipments.vue`. Iframe previews need nothing.
- [ ] **Step 3:** `chartTheme.js`: grid, tick, legend and arc-border colours chosen from `html.dark`, re-applied on `atlas:theme`, then `update()` on every `Chart.instances` entry.
- [ ] **Step 4:** Dark rules in `app.css` for FullCalendar (`.fc`), SweetAlert (`.swal2-*`), tooltips and scrollbars, inside `@media screen`.
- [ ] **Step 5:** `npm run test:js` and `npx vite build` pass.
- [ ] **Step 6:** Commit `feat(theme): dark layout, charts, popups, signatures`.

### Task 6: Sweep the screens

**Files:**
- Create: `scripts/check-theme.mjs`; `package.json` script `check:theme`
- Modify: whatever the check and the screenshots point at

**Interfaces:**
- Consumes: `config/appearance.php` patterns (copied into the script).

- [ ] **Step 1:** Script lists every `bg-`, `text-`, `border-`, `from-`, `to-` class with an arbitrary `#hex` value without a `night:` partner on the same element, skipping excluded pages; exits 1 if any. A one-line `theme-ok` comment skips a deliberate fixed colour.
- [ ] **Step 2:** Fix every hit (prefer a palette class over a `night:` pair), and the 80 files with `<style>` blocks where they set a light colour. `npm run check:theme` exits 0.
- [ ] **Step 3:** Screenshot in dark at 1440px and 390px, using the harness recipe in memory `reference_ui_preview_without_login` with the real config: dashboard, leave, DTR, approvals inbox, class record, calendar, a chart dashboard, document tracking, payroll workbench, chat, a signature screen, the Vuetify pages (OPCR). Fix what is unreadable; repeat until clean.
- [ ] **Step 4:** Screenshot the same leave table in light before and after: no visible difference.
- [ ] **Step 5:** Commit per module group; delete `_preview/dm`.

### Task 7: Final check

- [ ] **Step 1:** `npm run test:js`, `npm run check:theme`, `npx vite build` in the worktree, `--filter="Appearance|Impersonation"` all pass.
- [ ] **Step 2:** Ask the user to click through on dev with their own login: switch all three modes, reload, sign out, print a leave form, open a signature screen.
- [ ] **Step 3:** Report what was and was not looked at. Release (version bump, announcement, deploy) only when told.
