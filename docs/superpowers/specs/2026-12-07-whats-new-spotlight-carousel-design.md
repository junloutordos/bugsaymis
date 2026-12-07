# What's New: Highlight Carousel + "Show me" Spotlight (Design)

Date: 2026-12-07 · Status: awaiting approval · Size: project

## Intent
Every release, users see *what the new feature looks like* instead of reading bullets. Modal and email both lead with screenshots; the modal can also take the user to the page and spotlight the new control. Premium, modern, Atlas Blue; never nags.

## Goals
- Larger What's New modal with a swipeable screenshot carousel (3–5 slides per release).
- Optional per-slide "Show me": navigate to the route and run a one-step spotlight on the control.
- Role/permission-targeted slides, in both modal and email.
- Email: hero image + up to 3 feature cards (screenshot each) + one "Open in Atlas" button.
- Full bullet lists (features/fixes/improvements) remain, as an "Everything in this release" section.
- Slide format open to a future `video` type (gated video stays parked, see parked-video memory).

## Non-goals / anti-goals
- No multi-step guided tours (approach C rejected: brittle, per-release upkeep).
- No video playback or watch-gating now. Slide `type` field exists (`image` only) so video can be added later.
- Never block the user: always skippable, Esc/backdrop/X close, no forced completion.
- No real student/staff data in screenshots (images are public static files). Dev + demo data only.
- No gradient-text/glass/blob "AI template" look; keep existing hero language.

## Approaches considered
A. Carousel only: robust, but doesn't take users there. B. **Carousel + one-step "Show me" spotlight (chosen by Junlou)**: robustness of A, fragility limited to one step. C. Full tours: rejected.

## Design

### Data (expand-only, blue-green safe)
New nullable `highlights` JSON on `app_versions` (`->after('changes')`, with `down()`). Entry:
`{type:'image', title, body, image, alt, permission?, route?, anchor?, cta?}`
- `image`: path under `public/whats-new/<version>/` (WebP, ~1600w for 2x; versioned filenames so 30-day cache is safe).
- `permission`: if set, only users with it see the slide (`hasPermission`); `route`: named route for "Show me"; `anchor`: `data-tour="..."` attribute value of the target element.
- Added to `AppVersion::$fillable`/casts. Shared in `HandleInertiaRequests` `appVersion.history` and `unseen`, **filtered server-side per user** (so unauthorized slide titles never reach the client). Cache key `app.version` stores unfiltered; filter happens after the cache read.
- If a release has no `highlights`, the modal falls back to today's bullet layout (all old releases keep working).

### Modal (`WhatsNewModal.vue`)
- Size `xl` → `4xl` (896px) on desktop; bottom sheet at <640px (390px verified). Image area 16:10, lazy-loaded except slide 1, skeleton while loading.
- Keep the gift-box hero but compact once highlights exist (hero shrinks to a version/date header after the intro animation) so the screenshots get the room.
- Carousel: CSS scroll-snap (native swipe), dots, prev/next arrows, ←/→ keys, `aria-roledescription="carousel"`, slide live-region labels, respects `prefers-reduced-motion`. Final slide = "Everything in this release" (existing grouped bullets) + See full changelog.
- Footer: "Skip" (ghost) and, on slides with `route`, "Show me" (primary). Closing via any path still POSTs `notices.acknowledge` as today.

### "Show me" spotlight
- Dependency: Driver.js (≈5 kB gz, MIT). Click → acknowledge modal → `router.visit(route)` with `?tour=<version>:<slideIndex>` → on page mount a small composable `useWhatsNewSpotlight` finds `[data-tour="<anchor>"]`, highlights it with a popover (title/body/Done). If the anchor isn't found within ~3 s it silently does nothing (no error). The query param is stripped afterward.
- Anchors (`data-tour`) are added by me to the target components in the same release as the slide.
- Reopenable from the Changelog page (per-version "View highlights") so users can revisit.
- `ApprovalReminderModal` keeps its existing wait on `whatsNewDismissed`; spotlight must not start while another blocking modal is open.

### Email (`app_version_release.blade.php`)
- Layout: header (existing), lead, hero image (slide 1), then up to 3 cards (image, title, body) from the recipient's allowed slides, then "Open in Atlas" button → changelog `#version-X`; bullets list kept below as a compact "Also in this release" block. Absolute image URLs (`asset()`), `width`/`alt` set, fixed max width 560, dark-mode safe backgrounds, readable with images blocked (alt text + body copy carry the message).
- `AppVersionReleaseMail` already receives the employee; filter slides with the same helper used by the shared prop.

### Authoring (my job each release, per Junlou)
- I capture screenshots on dev with demo data (browser tooling), export WebP into `public/whats-new/<version>/`, write slides in the release seed migration (`'highlights' => json_encode([...])`) like current seed migrations, and add `data-tour` anchors.
- SuperAdmin edit form (`AppVersionController@update`) gains highlight text fields (title/body/alt/permission/route/anchor) validated; images are not uploaded through it (static files via repo). Clears `app.version` cache; preserves `preview` as today.
- Reuse existing `reset_app_version`-style migration when a release needs re-showing.

### Constraints / gotchas
- Production images are public static files: no PII, so demo data only; blue-green: additive migration only; Cloudflare caches images (versioned names avoid stale).
- Plain JS, no TypeScript; Heroicons; Atlas Blue palette; verify at 390px; no multipart uploads involved.
- Keep Inertia payload small: `history` entries for old versions don't need `highlights` (only the unseen/current release and Changelog page ones).

## Left to the builder
Slide transition polish, exact skeleton/hero-shrink animation, Driver.js theme to match Atlas, number of demo-data records for screenshots, test layout.

## Verification plan
Feature tests for per-user filtering (shared prop + mail), fallback for releases without highlights, update validation; browser check of carousel (swipe/keys/dots), "Show me" on one real feature, 390px, reduced motion, email render in a real client preview with images blocked and allowed.

## Open (my calls, marked)
- Modal width 4xl (896px) — my call; say if you want wider/narrower.
- Spotlight library Driver.js — my call.
- Max 5 slides recommended, not enforced.
