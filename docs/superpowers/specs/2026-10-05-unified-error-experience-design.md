# Unified Error Experience — Design

Date: 2026-10-05 · Branch: `devoct2026` · Status: awaiting spec review

## Problem
Failures across BugSayMis are inconsistent or silent:
- `bootstrap/app.php` handles only 403 (redirect back with a flashed `error`). 404, 419, 429, 500, 503 and non-form 422 reach the user as Laravel's raw HTML, which Inertia shows in a modal — it looks like "nothing happened".
- `resources/js/bootstrap.js` axios interceptor only logs `/vehicle-requests` errors.
- ~150 call sites use ad-hoc `Swal.fire('Error', …)`; 168 pages render `form.errors` differently, some not at all (this hid a real ALP "New activity" 422).
- `FlashMessage.vue` is a flat one-line banner; no suggested fix, no reference ID.

## Goal
One consistent, premium error experience for every module: vector illustration, restrained animation, plain explanation, suggested fix steps, reference ID, and technical details for admins/MIS only.

## Decisions (approved)
- Approach A: central error system (server renderer + catalog, client store/interceptors, shared components), rolled out in two phases.
- Technical details visible to **Administrator / MIS only**. Everyone else sees friendly message, fix steps, reference ID. Stack traces, SQL bindings and secrets are never sent to any browser.
- Visual language: minimal, indigo/blue-dominant; status colours only for real status; navy text; no gradient text, glassmorphism or glow blobs; dark mode follows the app; CSS-only animation honouring `prefers-reduced-motion`.

## Architecture

### Server
- `App\Support\Errors\ErrorCatalog` — maps status/situation → `code`, `title`, `message`, `fixes[]` (2–4 steps). Covers 403, 404, 419, 422, 429, 500, 503, plus generic fallback.
- `App\Support\Errors\ErrorPayload` — builds the structured payload:
  `{status, code, title, message, fixes[], reference, retry_after?, fields?, debug?}`.
- `reference` = `ERR-<ts>-<rand>`, written to the log with the exception so support can find it.
- `debug` (`exception` class, `file:line`, DB error code, request method/path) is attached only if `$user->isSuperAdmin()` or the user holds the MIS permission; never traces/bindings/secrets.
- Renderer registered in `bootstrap/app.php` `withExceptions`, replacing the 403-only handlers. Behaviour by request type:
  - Inertia (`X-Inertia`): non-GET → `back()->with('error_payload', …)`; GET → render `Errors/ErrorScreen` with proper status.
  - JSON/axios: JSON body = payload, same status.
  - Plain browser: render `Errors/ErrorScreen` via Inertia.
- `HandleInertiaRequests` shares `flash.error_payload` (lazy) alongside existing `flash.error`.

### Client
- `resources/js/stores/errorStore` (module-level reactive state, matching the AdminLayout composable pattern): current payload, open/close.
- `useErrorHandler()` composable: `handle(errorOrResponse)` normalises axios errors, Inertia `form.errors`/422 and flashed payloads into one payload; exposes `showError`.
- Global hooks: axios response interceptor (extends existing one, drops vehicle-only special case) and Inertia `router.on('error'|'invalid')` in `app.js` → store.
- Network failure / timeout (no response) → synthetic "Can't reach the server" payload with retry.

### UI components (`resources/js/Components/Errors/`)
- `ErrorIllustration.vue` — inline SVG set: lock (403), compass (404), hourglass (419), plug (500), gauge (429), wrench (503), generic. Stroke-draw entrance + slow float; static under reduced motion.
- `ErrorScreen.vue` (+ `Pages/Errors/ErrorScreen.vue`) — full-page layout for navigation errors.
- `ErrorPanel.vue` — in-page slide-in dialog mounted once in `AdminLayout`: title, message, "What you can do" steps, reference ID with copy button, Retry (when applicable), "Report this" (opens existing `ErrorReportModal` prefilled with reference), collapsible "Technical details" for admins. Validation errors list the failing fields.
- Field errors keep rendering inline via existing `error` props; the panel summarises them so none are ever silent.

## Rollout
- **Phase 1** (this spec's implementation plan): catalog, payload, renderer, store, composable, global hooks, components, full-page screens, mounting in `AdminLayout`/guest layouts. Every module benefits immediately via global hooks.
- **Phase 2** (separate plan, later): migrate the ~150 `Swal.fire('Error', …)` calls and ad-hoc `form.errors` rendering module by module, one commit per module batch.

## Testing
- Feature tests: payload shape per status (403/404/419/422/429/500/503) for Inertia and JSON; `debug` absent for regular user, present for Administrator/MIS; response never contains trace, bindings or env values; reference ID appears in log.
- Frontend: `npm run build` clean; browser verification of each full-page screen and panel (light/dark, reduced motion) in dev.

## Out of scope (YAGNI)
- User-facing error history page (Error Reports module already exists).
- Per-module custom illustrations.
- Changing deployment, DB schema or permissions beyond reusing an existing MIS check (to be identified during planning).

## Open item for planning
Identify the exact permission/role that defines "MIS" (candidates: existing MIS role used by Error Reports `index`). Resolve before implementing the debug gate.
