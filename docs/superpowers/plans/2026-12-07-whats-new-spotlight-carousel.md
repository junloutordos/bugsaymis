# What's New Highlight Carousel + "Show me" Spotlight Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every release can ship 3–5 screenshot "highlight" slides that show in a larger What's New modal (swipeable carousel, optional "Show me" one-step spotlight) and in the release email.

**Architecture:** Additive nullable `highlights` JSON on `app_versions`. A single `AppVersionHighlights` service filters slides per user (permission) and is used by the shared Inertia prop, the Changelog page and the email. The modal renders a CSS scroll-snap carousel; "Show me" reuses the existing `useHelpTour.js` (driver.js, `data-help` anchors) via a `?tour=` query param. Releases without highlights fall back to today's bullet layout.

**Tech Stack:** Laravel 12 / PHPUnit, Vue 3 `<script setup>` plain JS, Inertia 2, Tailwind 3, driver.js 1.10.2 (already installed).

**Spec:** `docs/superpowers/specs/2026-12-07-whats-new-spotlight-carousel-design.md`
(Deviation from spec, my call: reuse the existing `data-help` anchors and `startTour()` in `resources/js/Composables/useHelpTour.js` instead of a new `data-tour` attribute and a second composable. driver.js is already a dependency.)

## Global Constraints
- Migrations additive only (nullable column, `->after('changes')`, with `down()`), file `2026_12_07_160000_add_highlights_to_app_versions_table.php`.
- Slide shape: `{type:'image', title, body, image, alt, permission?, route?, anchor?, cta?}`; only `type:'image'` is rendered now; unknown types are skipped.
- Images are public static files under `public/whats-new/<version>/` (WebP, ~1600w), demo data only, never real student/staff records.
- Max 5 slides recommended (validation allows up to 8); email shows hero (slide 1) + up to 3 further cards.
- Modal size `4xl` (896px) on desktop; bottom sheet at 390px; honor `prefers-reduced-motion`; always skippable; closing always POSTs `notices.acknowledge`.
- Plain JS, no TypeScript; Heroicons; Atlas Blue; Philippine locale; stage files by name, never `git add -A`.
- Stay on a dedicated worktree/branch `feat/whats-new-carousel` from `devoct2026`; use a private scratch test DB; run one phpunit at a time; do not push or deploy until told.

## Review Focus
- Slide with `permission` the user lacks: absent from shared prop and email (not just hidden in UI). Test in Task 2 and Task 6.
- Release with no/empty/`null` `highlights`, or all slides filtered out: modal and email fall back to bullet layout without errors. Tasks 2, 4, 6.
- Slide with unknown `type`, or missing image: skipped; carousel does not render a broken frame. Tasks 1, 4.
- "Show me" when the anchor is absent (permission/collapsed UI): silent no-op, query param stripped. Task 5.
- Email with images blocked: alt text and body copy still carry the message; absolute image URLs. Task 6.

---

### Task 1: Data column, model cast and `AppVersionHighlights` service

**Files:**
- Create: `database/migrations/2026_12_07_160000_add_highlights_to_app_versions_table.php`
- Create: `app/Services/AppVersionHighlights.php`
- Modify: `app/Models/AppVersion.php` (add `highlights` to `$fillable`, cast `'highlights' => 'array'`)
- Test: `tests/Feature/AppVersionHighlightsTest.php`

**Interfaces:**
- Produces: `AppVersionHighlights::forUser(?array $highlights, ?\App\Models\User $user): array` returns the list re-indexed, containing only entries where `type === 'image'`, `title` and `image` non-empty, and (`permission` empty or `$user?->hasPermission($permission)`). Each returned entry is normalized to keys `type,title,body,image,alt,permission,route,anchor,cta` (missing → null; `alt` defaults to `title`; `image` becomes a public URL via `asset()` when it does not start with `http`/`/`). Also `AppVersionHighlights::publicImageUrl(string $path): string`.

- [ ] **Step 1: Write failing tests** in `AppVersionHighlightsTest`: `test_null_or_empty_highlights_return_empty_array`; `test_slide_with_permission_the_user_lacks_is_removed` (user without perm gets 1 of 2 slides; Administrator role gets 2); `test_unknown_type_and_missing_image_are_skipped`; `test_image_path_becomes_absolute_url_and_alt_defaults_to_title`; `test_model_casts_highlights_to_array` (create `AppVersion` with `highlights`, refresh, assert array).
- [ ] **Step 2: Run** `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AppVersionHighlightsTest"` (use the scratch-DB recipe from memory). Expected: FAIL (class/column missing).
- [ ] **Step 3: Implement** migration (`json('highlights')->nullable()->after('changes')`, `down()` drops it), model change, and the service per the Interfaces block (pure static methods; no DB access).
- [ ] **Step 4: Run** the test again. Expected: PASS (5 tests).
- [ ] **Step 5: Commit** `git add` the five files; message `feat(whats-new): highlights column and per-user slide filter`.

### Task 2: Share highlights per user (modal prop + Changelog page)

**Files:**
- Modify: `app/Http/Middleware/HandleInertiaRequests.php:592-636` (`appVersion` prop)
- Modify: `app/Http/Controllers/ChangelogController.php` (`versions()`)
- Test: extend `tests/Feature/AppVersionsWhatsNewTest.php`, `tests/Feature/ChangelogControllerTest.php`

**Interfaces:**
- Consumes: `AppVersionHighlights::forUser`.
- Produces: `appVersion.unseen.highlights` (filtered array, always present, `[]` when none) and `versions[].highlights` on the Changelog page. `appVersion.history[]` entries do **not** carry `highlights` (keeps payload small). The `app.version` cache keeps storing the **unfiltered** `highlights` for the current release only (add `'highlights' => $v->highlights ?? []` to the cached map for `id === currentId`), filtered after the cache read.

- [ ] **Step 1: Write failing tests:** `test_unseen_shares_only_highlights_the_user_may_see` (two slides, one with `permission: 'hr.leave.approve'`; plain user sees 1, no title of the other anywhere in the Inertia props via `assertInertia`/`json_encode` search); `test_unseen_highlights_is_empty_array_when_release_has_none`; `test_history_entries_do_not_include_highlights`; Changelog: `test_changelog_versions_include_filtered_highlights`.
- [ ] **Step 2: Run** `--filter="AppVersionsWhatsNewTest|ChangelogControllerTest"`. Expected: new tests FAIL.
- [ ] **Step 3: Implement** as in Interfaces; leave `Cache::forget('app.version')` behavior untouched.
- [ ] **Step 4: Run** both test classes fully. Expected: PASS, existing tests unaffected.
- [ ] **Step 5: Commit** files by name; `feat(whats-new): share per-user highlights`.

### Task 3: Edit validation for highlights

**Files:**
- Modify: `app/Http/Controllers/AppVersionController.php`
- Modify: the SuperAdmin edit UI (find with `grep -rn "app-versions.update" resources/js` excluding `ziggy.js`; likely `VersionHistoryModal.vue`/Changelog edit form) to add a repeatable slide editor (title, body, alt, image path, permission, route, anchor, cta; add/remove/reorder up to 8; no file upload)
- Test: `tests/Feature/AppVersionUpdateHighlightsTest.php`

**Interfaces:**
- Produces: `PATCH app-versions.update` accepts optional `highlights` array: `highlights.*.type` in `image`, `title` required max 80, `body` nullable max 300, `image` required max 200 and matching `#^(/|whats-new/)[A-Za-z0-9._/-]+\.(webp|png|jpg|jpeg)$#i`, `alt` nullable max 160, `permission` nullable max 100, `route` nullable max 100 and must be a defined route name when present (`\Illuminate\Support\Facades\Route::has`), `anchor` nullable max 60 `[a-z0-9-]+`, `cta` nullable max 30; max 8 entries. When `highlights` key is absent, stored highlights are left untouched. `Cache::forget('app.version')` as today.

- [ ] **Step 1: Write failing tests:** `test_admin_can_save_highlights`; `test_omitting_highlights_keeps_existing_ones`; `test_image_path_with_traversal_or_external_url_is_rejected` (`../x.webp`, `https://evil/x.webp` → 422/session errors); `test_unknown_route_name_is_rejected`; `test_non_admin_gets_403`; `test_more_than_eight_slides_rejected`.
- [ ] **Step 2: Run** `--filter=AppVersionUpdateHighlightsTest`. Expected: FAIL.
- [ ] **Step 3: Implement** validation + persistence in `update()` (keep the existing `preview` carry-over behavior and `AppVersionUpdatePreviewTest` passing); then the Vue editor section using the project's input/button Tailwind classes and `useForm`/`router.patch`.
- [ ] **Step 4: Run** `--filter="AppVersionUpdateHighlightsTest|AppVersionUpdatePreviewTest"`. Expected: PASS. Manually open the edit form in the browser and save one slide.
- [ ] **Step 5: Commit** by name; `feat(whats-new): edit highlights as SuperAdmin`.

### Task 4: Carousel modal (larger size, hero compaction, fallback)

**Files:**
- Create: `resources/js/Components/Changelog/HighlightCarousel.vue` (props: `slides: Array`, emits `show-me(slide)`, `change(index)`)
- Modify: `resources/js/Components/Layout/WhatsNewModal.vue` (size `4xl`, carousel, footer buttons, "Everything in this release" final slide)
- Modify: `resources/js/Components/AppModal.vue` only if `4xl` needs no change (it already maps `4xl`; verify, do not edit if fine)

**Interfaces:**
- Consumes: `page.props.appVersion.unseen.highlights` (Task 2).
- Produces: `HighlightCarousel` with CSS scroll-snap track, dots, prev/next buttons, ←/→ keys, `role="region" aria-roledescription="carousel"`, each slide `role="group" aria-label="n of N"`, images 16:10 with `loading="lazy"` except the first, skeleton until `load`, `@error` hides the image frame and shows only text. `prefers-reduced-motion` → no smooth scroll. Modal footer: "Skip" (ghost, dismiss) always; on a slide with `route`, primary button `cta || 'Show me'` emits `show-me`; on the last slide, "See full changelog". With empty `highlights` the modal renders exactly the current layout (hero + bullets) at size `xl`.
- Hero: after the existing intro animation (~1.7s) and when highlights exist, the hero collapses to a compact version/date header (CSS transition on `max-height`/`min-height`, transform/opacity only); on <640px it already hides the scene.

- [ ] **Step 1: Build** `HighlightCarousel.vue` and wire into the modal; add a throwaway local release row via tinker with 3 demo slides (images placed under `public/whats-new/9.9.999/`, delete after) so the UI can be seen.
- [ ] **Step 2: Verify in the browser** (stub-layout/preview recipe from memory if login blocks): swipe/drag, arrows, dots, ←/→, last slide bullets, Skip posts `notices.acknowledge` once, release without highlights unchanged, a slide with a broken image path shows text only.
- [ ] **Step 3: Verify at 390px** (bottom sheet, buttons full width, nothing clipped) and with reduced motion enabled; check no console errors.
- [ ] **Step 4: Run** `npm run build` (in a tracked-only worktree per memory if checking CI parity). Expected: success.
- [ ] **Step 5: Commit** by name; `feat(whats-new): highlight carousel in a larger modal`.

### Task 5: "Show me" one-step spotlight

**Files:**
- Create: `resources/js/Composables/useWhatsNewSpotlight.js` exporting `buildShowMeUrl(slide, version): string` and `runPendingSpotlight(): Promise<void>`
- Modify: `resources/js/Components/Layout/WhatsNewModal.vue` (handle `show-me`)
- Modify: `resources/js/Layouts/AdminLayout.vue` (call `runPendingSpotlight()` on mount and on Inertia `navigate` finish; skip while any blocking modal is open)
- Modify: `resources/js/Composables/useHelpTour.js` only to add a shared `waitForAnchor(anchor, timeoutMs)` helper if needed
- Add `data-help="<anchor>"` attributes to the target elements of the first real release that uses a slide (done in Task 7)

**Interfaces:**
- Produces: `buildShowMeUrl(slide, version)` → `route(slide.route)` plus `?tour=<version>:<anchor>` (keep an existing query intact). `runPendingSpotlight()` reads `tour` from `location.search`, removes it via `history.replaceState`, waits up to 3000 ms for `[data-help="<anchor>"]` (MutationObserver), then calls `startTour({steps:[{target: anchor, title, body, side:'bottom'}]})` using the slide title/body that were stashed in `sessionStorage` under `whatsnew.tour`; no anchor in time → return silently.
- Clicking "Show me" acknowledges the release first (same as dismiss), then `router.visit(url)`. Slides with `route` but no `anchor` just navigate.

- [ ] **Step 1: Write the composable**; unit-check pure `buildShowMeUrl` in the browser console or a small Vitest-free node check (project has no JS test runner, so verify behavior by the manual steps below).
- [ ] **Step 2: Verify in the browser** with the throwaway release: "Show me" navigates, spotlight highlights the anchor, Done closes, URL has no `tour` param afterward, reload does not re-run it; with a missing anchor nothing happens and no console error; with a blocking modal open (e.g. ApprovalReminderModal) the spotlight waits/doesn't start.
- [ ] **Step 3: Commit** by name; `feat(whats-new): Show me spotlight`.

### Task 6: Email — hero image and feature cards

**Files:**
- Modify: `resources/views/emails/app_version_release.blade.php`
- Modify: `app/Mail/AppVersionReleaseMail.php` (pass `highlights` = `AppVersionHighlights::forUser($version->highlights, $employee)`)
- Modify: `app/Console/Commands/NotifyVersionRelease.php` `$hasContent` check to also count non-empty `highlights`
- Test: extend `tests/Feature/AppVersionReleaseMailTest.php`, `tests/Feature/NotifyVersionReleaseCommandTest.php`

**Interfaces:**
- Consumes: `AppVersionHighlights::forUser`.
- Produces: email layout: header and lead (unchanged), hero `<img>` for slide 1 (`width=520`, `style="max-width:100%;height:auto"`, `alt`), up to 3 cards (image, title, body) for slides 2–4, button "Open in Atlas" → `route('changelog.index')#version-X`, then bullets under "Also in this release". No highlights → current layout unchanged. Slide `route` is not linked in email (only the one button).

- [ ] **Step 1: Write failing tests:** `test_email_renders_hero_and_cards_with_alt_text_for_allowed_slides`; `test_email_omits_slides_the_recipient_cannot_see` (rendered HTML does not contain the restricted title); `test_email_without_highlights_is_unchanged` (still contains "See Full Changelog" or new button text per final copy, bullets present); `test_release_with_only_highlights_still_sends` in the command test.
- [ ] **Step 2: Run** the two classes. Expected: new tests FAIL.
- [ ] **Step 3: Implement** the template changes using the existing `x-email.button` and layout styles (Atlas Blue); keep copy readable with images blocked.
- [ ] **Step 4: Run** the two classes. Expected: PASS. Render a sample to HTML and check it in a mail client preview with images allowed and blocked.
- [ ] **Step 5: Commit** by name; `feat(whats-new): release email with screenshots`.

### Task 7: Changelog "View highlights" and first real release content

**Files:**
- Modify: `resources/js/Pages/Changelog/Index.vue` (per-version "View highlights" button when `entry.highlights?.length`, opening the carousel in `AppModal` size `4xl`)
- Create (when a release is being cut, per Junlou's workflow): `database/migrations/<date>_seed_app_version_<x>.php` with `'highlights' => json_encode([...])`, images in `public/whats-new/<version>/`, and `data-help` anchors on target components
- Test: `tests/Feature/ChangelogControllerTest.php` (already extended in Task 2)

**Interfaces:**
- Consumes: `HighlightCarousel` (Task 4), `versions[].highlights` (Task 2).

- [ ] **Step 1: Implement** the Changelog button + modal reuse; verify opening an older release with no highlights shows no button.
- [ ] **Step 2: Capture** 3–5 demo-data screenshots of the features in the next release on dev (browser tooling), export WebP (~1600w), write slide copy and `data-help` anchors, and add the seed migration; present slides to Junlou for review before anything ships.
- [ ] **Step 3: Final check:** full run of `--filter="AppVersion|Changelog|NotifyVersionRelease"`; `npm run build`; 390px and reduced-motion pass; cache-bust note (versioned image folder).
- [ ] **Step 4: Commit** by name; `feat(whats-new): changelog highlights and first slides`.

---

## Self-review (spec coverage)
- Larger modal, carousel, bullets kept, fallback → Task 4. Hero compaction → Task 4.
- Optional "Show me" spotlight, silent miss, strip param → Task 5. Reopen from Changelog → Task 7.
- Role-targeted slides in modal and email, server-side → Tasks 1, 2, 6.
- Email hero + 3 cards + one button → Task 6. Alt text / blocked images → Task 6.
- Expand-only migration; cache note; small payload (history without highlights) → Tasks 1, 2.
- Authoring flow (me: screenshots, seed migration, edit form) → Tasks 3, 7. Public-image/no-PII rule → Global Constraints, Task 7.
- Video slide left open: `type` field validated to `image` now; the service skips unknown types → Tasks 1, 3.
