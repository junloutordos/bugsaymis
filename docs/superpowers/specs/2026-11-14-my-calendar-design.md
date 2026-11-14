# My Calendar — Full-Screen Calendar with Personal Events, Reminders and Google Calendar Sync

Date: 2026-11-14 · Status: APPROVED by Junlou (chat, 2026-11-14) · Scope: Phase 1

## Intent

The dashboard's "My Calendar" is a small read-only month grid (FullCalendar `daygrid`) fed by
`PersonalDashboardService::calendarEvents()`, which merges 10 Atlas sources (leave, travel, activities,
facility, vehicle, service, document due, IT job requests, school calendar, computer lab). Users cannot
create anything, set reminders, or see their Google Calendar. Employees want one place to see everything
that touches their time and to add their own items.

Goal: a premium, full-screen calendar page where an employee sees Atlas items and their own events together,
can add events and reminders, and has those events kept in two-way sync with their own Google Calendar.

## Goals

- New full-screen page `/calendar` (route name `calendar.index`), inside `AdminLayout`.
- Views: Month, Week, Day, Agenda (list). Today / prev / next navigation. Mini-month in a left rail.
- Personal events: create, edit, delete. Fields: title, notes, location, start/end, all-day, color/category.
  Create by click, drag-select, or quick-add; reschedule by drag/resize.
- Reminders: each personal event has 0..n reminders ("N minutes/hours/days before"), delivered in-app,
  optionally by email and push, through the existing notification system (respects per-category
  notification preferences and do-not-disturb).
- Layers: left-rail toggles for Personal, Google, and each existing Atlas source (leave, travel, activities,
  facility, vehicle, service, document due, IT job requests, school calendar, computer lab). Toggle state
  remembered per user (localStorage is acceptable; it is a per-viewer convenience).
- Atlas-generated items stay read-only in Atlas, with a link to the source record (current behavior).
- Google Calendar two-way sync with the user's own primary calendar (see below).
- Dashboard card is refactored to a compact widget: mini-month + "Next up" agenda + "Open full calendar" link.
  It must keep using the same data so nothing disappears from the dashboard.
- Employees only. Parent and Student accounts do not get the page or routes (same exclusion as `User::employees()`).
- UI consistent with the codebase: Inter / `font-heading`, Heroicons 2 outline, indigo-dominant palette
  (status colors only where they mean status), `rounded-xl bg-white ring-1 ring-slate-200/70` cards,
  existing `App*` components (`AppModal`, `AppInput`, `AppSelect`, `AppButton`, `AppIconButton`, `EmptyState`).
  Mobile: drawer becomes a bottom sheet (same pattern as the View-as launcher); month view degrades to
  a compact grid + agenda; no horizontal page scroll.

## Non-goals (Phase 2, not built now)

Recurring events (RRULE), attendees/invites, Google Meet links, to-do tasks on the calendar, ICS feed,
Google push webhooks (`events.watch`), sharing a calendar with other Atlas users, multiple Google calendars
(only the primary calendar is synced), writing Atlas-generated items (leave, activities, ...) into Google.

## Anti-goals (would be a failure even if it "works")

- Any path where one user's Google data is readable or writable by another user, by an admin, or while
  an Administrator is impersonating ("View as").
- Silent sync failure: an expired/revoked token must show a "Reconnect Google" state, never look connected.
- Duplicate reminders, or reminders firing for deleted/changed events.
- Losing a user's data on sync conflicts. Google deletes must not hard-delete without a defined rule (see below).
- Gradient text, glass badges, decorative blobs, redundant microcopy (project UI rules).
- `multipart/form-data` uploads (Cloudflare WAF). All requests are JSON.

## Decisions made by Junlou (as decided)

1. **Google access = Option B: per-user OAuth**, not domain-wide delegation. Explicit "Connect Google Calendar"
   consent, stored refresh token, revocable. Login flow is unchanged.
2. **Employees only.**
3. **Phase 1 includes Google sync** (not a later phase).
4. No visual mockup needed.

## Design

### Google connection (per-user OAuth)

- Separate consent flow from login: `GET /calendar/google/connect` redirects to Google with
  `access_type=offline`, `prompt=consent`, scope `https://www.googleapis.com/auth/calendar.events`
  (events read/write on the user's calendars; no calendar-list management), `login_hint` = user's email,
  `hd=crc.pshs.edu.ph`, and a signed `state` bound to the session/user (CSRF).
  Callback `GET /calendar/google/callback` exchanges the code, stores the connection, redirects to `/calendar`.
- Uses `google/apiclient` (already installed), not Socialite, so scopes/offline access are explicit.
- New table `google_calendar_connections`: `user_id` (unique FK), `google_email`, `refresh_token` (Eloquent
  `encrypted` cast), `access_token` (encrypted) + `expires_at`, `scopes`, `sync_token` (nullable),
  `last_synced_at`, `status` (`connected` | `needs_reconnect` | `disconnected`), `last_error`. Timestamps.
- Connection must verify the Google account returned equals the signed-in user's `@crc.pshs.edu.ph` email;
  otherwise reject (prevents linking a personal Gmail by accident or someone else's calendar).
- Disconnect: `DELETE /calendar/google` revokes the token at Google (best effort), sets `disconnected`, stops
  sync. Existing local events stay; their Google link is cleared (see "Disconnect semantics").
- Token refresh handled in one service; `invalid_grant` => `status = needs_reconnect`, surfaced in the UI
  as a persistent "Reconnect Google" banner in the calendar rail. No retries storm.
- **Manual steps (Junlou, outside code):** register the new redirect URI on the existing Google Cloud OAuth
  client (`GOOGLE_CLIENT_ID`); in the Workspace Admin console, make sure the app/scope is allowed for the
  domain (Education tenants may block unverified third-party scopes). The feature must degrade to a clear
  "Google connection unavailable" message if consent fails, never a 500.
- Redirect URI and any new secrets via env/SSM (`GOOGLE_CALENDAR_REDIRECT_URI`); never in code.

### Data model (additive migrations only; blue-green safe)

- `calendar_events` — personal events: `user_id`, `title`, `description`, `location`, `starts_at`, `ends_at`
  (UTC datetimes), `all_day` bool (for all-day, `starts_at`/`ends_at` are dates in Asia/Manila, end exclusive),
  `color` (enum key, not hex), `google_event_id` (nullable, indexed with `user_id`), `google_etag`,
  `google_updated_at`, `sync_status` (`local_only` | `synced` | `pending` | `error`), `source`
  (`atlas` | `google`), timestamps. Hard delete locally is fine (no SoftDeletes per project rule); deletion
  is propagated to Google by a queued job that carries the `google_event_id`.
- `calendar_event_reminders` — `calendar_event_id`, `minutes_before`, `channels` (json: in_app/email/push),
  `remind_at` (computed, indexed), `sent_at` (nullable). Dispatch idempotency via `sent_at`.
- Timezone: stored UTC, displayed and entered in Asia/Manila (project is PH-only); en-PH locale formatting.

### Sync behavior

- **Atlas -> Google:** create/update/delete of a personal event dispatches a queued job (retry with backoff).
  Only when the user is `connected`. Events created while disconnected stay `local_only` and are pushed on
  (re)connect (initial push of future events only, bounded, so reconnect does not flood).
- **Google -> Atlas:** incremental pull with `syncToken` for the primary calendar, window: 30 days back to
  365 days forward on first full sync. Triggered (a) when `/calendar` is opened if `last_synced_at` is older
  than ~2 minutes (async, UI shows the last-synced time), (b) a "Sync now" button, (c) a scheduled command every
  ~15 minutes for connected users who opened the calendar in the last 14 days. `410 Gone` => drop `sync_token`
  and do a full re-sync.
- Google events are stored as `calendar_events` with `source = google`, shown in the "Google" layer, and are
  editable in Atlas (changes pushed back) since the user owns them. Recurring Google events are expanded
  by the API (`singleEvents=true`) and shown read-only in Phase 1 (editing recurring instances is Phase 2).
- **Conflict rule:** last write wins using Google `updated` vs local `updated_at`; the etag is sent on writes
  (`If-Match`); on 412, refetch then reapply local change once, else mark `error` and show it on the event.
- **Delete from Google:** a Google-side cancellation removes the local copy (Google is the source of truth for
  Google-origin events). Deleting a local event deletes it in Google. Declined/tentative/private status
  from Google is displayed as-is (private events shown only to the owner, which is the only viewer anyway).
- **Disconnect semantics:** Atlas-origin events are kept locally and unlinked from Google; Google-origin
  events are removed locally (they only exist because of the sync). Confirm dialog states this.
- Google API calls are only made for the signed-in user's own connection; every call path resolves the
  connection from `$request->user()` or a job's `user_id`, never from a client-supplied id.
- **Impersonation:** all Google reads/writes/token use and reminder-triggered external sends are blocked while
  `ImpersonationService::isActive()`; the calendar page in View-as shows Atlas layers only, with the Google
  layer and create/edit disabled. Blocked attempts are audit-logged like suppressed mail.

### Reminders

- A scheduled command (every minute) selects due, unsent reminders (`remind_at <= now`, `sent_at null`,
  event still exists), marks `sent_at` first (atomic update, `UPDATE ... WHERE sent_at IS NULL`), then sends
  through `NotificationService` using a new notification category "Calendar" (added to notification
  preferences, in-app/email defaults on, push if the user has it). Editing an event's time recomputes
  `remind_at` and clears `sent_at` for future reminders. Past-due reminders older than a grace window
  (e.g. 15 minutes) are marked sent without sending, so an outage doesn't spam.
- Email goes through the existing queued mail path (note: per-job SMTP fix is already live).
- Reminders for Google-origin events: Phase 1 supports Atlas-side reminders on any editable event the user
  chooses; Google's own default reminders are left to Google.

### Routes and permissions

- `GET /calendar` (Inertia page `Calendar/Index`), `GET /calendar/events?start&end` (JSON; merges Atlas
  sources via the existing `PersonalDashboardService`, personal events, Google-origin events; range capped
  like the existing endpoint at ~62 days), `POST/PATCH/DELETE /calendar/events[/{id}]` (JSON),
  reminders embedded in the event payload, `POST /calendar/google/sync`, `DELETE /calendar/google`,
  connect/callback routes above. Middleware: authenticated employee only; event routes scoped to
  `user_id = auth id` (404 on others' ids). No new permission string needed beyond "is an employee"; add one
  only if the codebase's route-guard convention requires it (builder decides).
- Existing `dashboard.calendar-events` endpoint stays working for the dashboard widget.
- The Atlas-source merging logic is reused, not duplicated: extract a shared method/service if needed.

### Frontend

- New `resources/js/Pages/Calendar/Index.vue` plus components under `resources/js/Components/Calendar/`
  (rail with mini-month + layers + Google status, event drawer/sheet, quick-add, reminder editor).
- FullCalendar: add `@fullcalendar/timegrid`, `@fullcalendar/list`, `@fullcalendar/interaction` (same 6.1.x
  line as existing packages); custom toolbar built with the project's components rather than FullCalendar's
  default buttons, so styling matches. Event chip colors reuse the existing `dash-calendar-*` palette
  (`#0068D6` family, red for overdue, amber for holiday); personal color choices limited to a small
  curated set. Reuse/ move the styles from `Dashboard.vue` into a shared stylesheet/component.
- Dashboard.vue: replace the grid with a compact mini-month + Next up + "Open full calendar" link. Keep
  `data-help="dashboard-calendar"`.
- Keyboard: `t` today, `←/→` navigate, `m/w/d/a` view switch, `c` create, `Esc` closes drawer.
- States: skeleton while loading, `EmptyState` for empty agenda, inline error with retry, Google banner states
  (not connected / connected + last synced / needs reconnect / unavailable).
- Sidebar entry "Calendar" in the existing auto-sorted sidebar.
- No TypeScript. Plain JS `<script setup>`.

### Testing

- Pest feature tests: event CRUD scoped to owner (other user's id => 404), employees-only gating (Student/
  Parent => forbidden), range validation, reminder scheduling/idempotency/grace window, impersonation block,
  Google flows against a mocked Google client wrapper (no network): connect callback email mismatch rejected,
  push on create/update/delete, incremental pull (create/update/cancel), `410` re-sync, `invalid_grant` =>
  `needs_reconnect`, disconnect semantics. Use `Queue::fake()` / `Mail::fake()` appropriately (sync-queue tests).
- Use a scratch test DB when other sessions run tests (known migration-race gotcha).
- `npm run build` clean; `check:confirms` guard (confirm dialogs) respected for delete/disconnect.
- Real Google OAuth cannot be click-tested in automation (Google-only login); the final report must state
  exactly what was and was not click-tested.

## Constraints

Laravel 12 / PHP 8.4, Vue 3 + Inertia 2, Tailwind 3, MySQL, plain JS. JSON-only requests (Cloudflare WAF).
Secrets via SSM/env. Migrations additive and with `down()`. No Laravel 13. No new docs/README beyond this spec.
Deploys only when Junlou says so; work on branch `devoct2026`; stage files by path.

## Claude's calls (not decided by Junlou — added after builder review; Junlou may overrule)

1. **Google go/no-go:** the whole Google layer ships behind a flag (`config('services.google_calendar.enabled')`,
   env `GOOGLE_CALENDAR_ENABLED`, default off until Junlou confirms the OAuth consent screen / Workspace Admin
   allows `calendar.events` for the existing login OAuth client). Personal events, reminders, layers and the
   dashboard refactor work fully with the flag off. Adding a redirect URI and a scope request in a *separate*
   consent flow does not change the login flow (login keeps its identity-only scopes).
2. **Google-origin events edited locally then changed/deleted in Google:** Google wins on remote changes (the
   etag-conflict path refetches). A Google-side deletion deletes the local copy and cascades its reminders
   (reminders belong to the event). No tombstones in Phase 1.
3. **Reminders and DND:** `sent_at` is set when the reminder is handed to `NotificationService`, which owns
   preference/DND handling; the in-app notification is always created (DND suppresses alerts/push/email per
   existing behavior, it does not drop the in-app record). The builder follows the existing DND semantics and
   must not invent a deferral queue.
4. **"Employee":** exactly the existing `User::employees()` definition (builder verifies it in code and uses
   the same predicate for middleware, sidebar and tests).
5. **Dashboard widget** shows all Atlas layers + personal + Google events and ignores the full-page layer
   toggles (layer state is page-only).
6. **Volume caps:** first full sync pulls at most 2,500 events (paged 250 per request, run as a queued job in
   chunks well under `max_execution_time`); reconnect pushes at most 200 future Atlas-origin events.
7. **Disconnect with pending jobs:** pending Google jobs for that user are dropped; the token is not retained
   after disconnect. Atlas-origin events are simply unlinked (a Google copy may remain; the confirm dialog says so).
8. **Activity tracking:** add `last_opened_at` to `google_calendar_connections`, updated at most once per hour.

## Left to the builder

File/class names, exact table/column details beyond the above, color set, exact reminder-offset presets
(suggested: at start, 10 min, 30 min, 1 h, 1 day), sync scheduling cadence, how the shared Atlas-sources
merge is extracted, component breakdown, and whether a permission string is needed.

## Open items for Junlou after build (manual)

Register the OAuth redirect URI; confirm Workspace Admin allows the app; add `GOOGLE_CALENDAR_REDIRECT_URI`
to SSM and the ECS task definition; real-session click-test of connect/sync/reminders.
