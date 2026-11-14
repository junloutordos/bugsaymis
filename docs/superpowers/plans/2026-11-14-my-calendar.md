# My Calendar Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A full-screen `/calendar` page where employees see Atlas items, their own events and their Google Calendar, add events with reminders, and keep personal events in two-way sync with their own Google Calendar.

**Architecture:** New personal-event tables + `PersonalCalendarService`; the existing `PersonalDashboardService::calendarEvents()` is reused as-is for Atlas layers. Google access is per-user OAuth (separate consent flow), wrapped in a mockable `GoogleCalendarGateway`; push is queued jobs, pull is incremental `syncToken` sync. Reminders are a per-minute command that hands off to `NotificationService`. Google layer sits behind `GOOGLE_CALENDAR_ENABLED`.

**Tech Stack:** Laravel 12 / PHP 8.4, `google/apiclient` (already installed), Vue 3 `<script setup>` + Inertia 2, Tailwind 3, FullCalendar 6.1.x (`daygrid`/`vue3` installed; add `timegrid`, `list`, `interaction`), Pest/PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-11-14-my-calendar-design.md` (read it; its "Claude's calls" section is binding).

## Global Constraints

- JSON request bodies only; never `multipart/form-data` (Cloudflare WAF).
- Migrations additive only, with `down()`, `->after()` where adding to existing tables; no SoftDeletes trait.
- Plain JS Vue (no TypeScript); Inter / `font-heading`, Heroicons 2 `@heroicons/vue/24/outline`, indigo-dominant, cards `rounded-xl bg-white ring-1 ring-slate-200/70`; reuse `AppModal`, `AppInput`, `AppSelect`, `AppButton`, `AppIconButton`, `EmptyState`; no gradient text / glass badges / blobs.
- Dates/times: stored UTC, entered and shown in `Asia/Manila`, `en-PH` formatting.
- Employees only = `User::scopeEmployees()` predicate (account_type `employee`, or null account_type without Student/Parent roles).
- Redirect URI / secrets via env (`GOOGLE_CALENDAR_REDIRECT_URI`), never in code. Google token columns use the `encrypted` cast.
- Every Google call resolves the connection from the authenticated user (or a job's `user_id`), never a client-supplied id; all Google/reminder-external sends blocked while `ImpersonationService::isActive()`.
- Google caps: first full sync max 2,500 events (pages of 250, chunked job); reconnect pushes max 200 future Atlas-origin events.
- Test runs use a scratch DB: `cd /Users/junlou/bugsaymis-docker && docker compose exec -e DB_DATABASE=bugsaymis_test_claude php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=NAME"` (create `bugsaymis_test_claude` first if missing). Use `Queue::fake()`/`Mail::fake()` where queued work or mail is dispatched.
- Stage files by path (never `git add -A`); commit on `devoct2026`; do not push/merge/deploy.
- Commit trailer on every commit: `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_015wT9GWwudP6PNw14AC1YKj`.

## Review Focus

- All-day event on a single day (Manila) must render on that day, not the previous one (UTC storage); test in Task 3.
- Reminder for an event already in the past, or time edited later: no immediate burst; `remind_at` recomputed and `sent_at` cleared for future ones; Task 4.
- Google event with no title, or all-day (`start.date` not `dateTime`), or cancelled status: shows "(No title)", all-day, removed; Task 7.
- Token revoked mid-job: connection flips to `needs_reconnect`, job does not retry-storm; Task 5/6.
- Another user's event id on PATCH/DELETE, and a Student/Parent hitting any `/calendar` route: 404 / 403; Task 2.

---

### Task 1: Schema, models, config flag, employee gate

**Files:**
- Create: `database/migrations/2026_11_14_220000_create_calendar_tables.php` (three tables below, one migration, `down()` drops them in reverse order)
- Create: `app/Models/Calendar/CalendarEvent.php`, `app/Models/Calendar/CalendarEventReminder.php`, `app/Models/Calendar/GoogleCalendarConnection.php`
- Create: `app/Http/Middleware/EnsureEmployeeAccount.php`
- Modify: `config/services.php` (add `'google_calendar' => ['enabled' => env('GOOGLE_CALENDAR_ENABLED', false), 'redirect' => env('GOOGLE_CALENDAR_REDIRECT_URI')]`), `bootstrap/app.php` (alias `employee`)
- Test: `tests/Feature/Calendar/EmployeeGateTest.php`

**Interfaces:**
- Produces: tables `calendar_events` (`user_id`, `title`, `description` null, `location` null, `starts_at`, `ends_at` datetime UTC, `all_day` bool, `color` string default `indigo`, `google_event_id` null, `google_etag` null, `google_updated_at` null, `sync_status` string default `local_only`, `source` string default `atlas`; index `(user_id, starts_at)`, index `(user_id, google_event_id)`), `calendar_event_reminders` (`calendar_event_id` FK cascade, `minutes_before` int, `channels` json, `remind_at` datetime index, `sent_at` null), `google_calendar_connections` (`user_id` unique, `google_email`, `refresh_token` text, `access_token` text null, `expires_at` null, `scopes` null, `sync_token` null, `last_synced_at` null, `last_opened_at` null, `status` default `connected`, `last_error` null).
- Produces: models with `$fillable`, casts (`starts_at`/`ends_at` datetime, `all_day` bool, tokens `encrypted`, `channels` array), relations `CalendarEvent::reminders()`, `CalendarEvent::user()`, `GoogleCalendarConnection::user()`; `User::calendarConnection()` hasOne.
- Produces: middleware alias `employee` returning 403 unless `User::employees()->whereKey($user->id)->exists()`.

- [ ] **Step 1: Write failing test** `EmployeeGateTest`: `test_employee_can_reach_calendar_index` (200 on `route('calendar.index')` — stub the route in Task 2; here assert via a temporary `Route::get('/_gate', ...)->middleware(['web','auth','employee'])` registered in the test), `test_student_account_is_forbidden`, `test_parent_account_is_forbidden`, `test_null_account_type_without_roles_is_allowed`.
- [ ] **Step 2: Run** `--filter=EmployeeGateTest`; expect FAIL (middleware/alias missing).
- [ ] **Step 3: Implement** migration, three models, `EnsureEmployeeAccount::handle(Request $request, Closure $next)`, alias in `bootstrap/app.php`, services config.
- [ ] **Step 4: Run migration in dev** (`php artisan migrate --path=database/migrations/2026_11_14_220000_create_calendar_tables.php`) and the test; expect PASS.
- [ ] **Step 5: Commit** `feat(calendar): schema, models, employee gate, Google flag`.

---

### Task 2: Personal event CRUD (service, controller, routes)

**Files:**
- Create: `app/Services/Calendar/PersonalCalendarService.php`, `app/Http/Controllers/Calendar/CalendarEventController.php`, `app/Http/Requests/Calendar/CalendarEventRequest.php`, `routes/calendar.php`
- Modify: `bootstrap/app.php` (load `routes/calendar.php` like `routes/ams.php`; check how ams.php is registered and follow it)
- Test: `tests/Feature/Calendar/CalendarEventCrudTest.php`

**Interfaces:**
- Produces: `PersonalCalendarService::create(User $user, array $data): CalendarEvent`, `update(CalendarEvent $event, array $data): CalendarEvent`, `delete(CalendarEvent $event): void`, `inRange(User $user, Carbon $start, Carbon $end): Collection`, `syncReminders(CalendarEvent $event, array $reminders): void` where each reminder is `['minutes_before' => int, 'channels' => string[] of in_app|email|push]`; `remind_at = starts_at - minutes_before`.
- Produces: routes under middleware `['web','auth','pshs.email','verified','employee']`, prefix `calendar`: `GET /` `calendar.index` (Inertia `Calendar/Index`, props: `googleEnabled`, `googleStatus`), `POST /events` `calendar.events.store`, `PATCH /events/{event}` `calendar.events.update`, `DELETE /events/{event}` `calendar.events.destroy`. Payload: `title` (required, max 200), `description`, `location`, `starts_at`, `ends_at` (ISO 8601, `ends_at >= starts_at`), `all_day` bool, `color` in `indigo|blue|emerald|amber|rose|slate`, `reminders[]`.
- Event routes resolve `{event}` scoped to the authenticated user (404 otherwise); write routes return 403 when `ImpersonationService::isActive($request)`.

- [ ] **Step 1: Write failing tests**: `test_employee_creates_event_with_reminders` (assert row + two reminders with correct `remind_at`), `test_validation_rejects_end_before_start`, `test_update_changes_fields_and_resyncs_reminders`, `test_delete_removes_event_and_reminders`, `test_cannot_update_or_delete_another_users_event` (404), `test_student_gets_403_on_all_calendar_routes`, `test_writes_blocked_while_impersonating` (403, no row).
- [ ] **Step 2: Run** `--filter=CalendarEventCrudTest`; expect FAIL.
- [ ] **Step 3: Implement** service methods in a DB transaction, FormRequest, controller returning JSON (`201`/`200` with the serialized event from Task 3's `serialize()` — until then return the model array and adjust in Task 3), routes file.
- [ ] **Step 4: Run tests**; expect PASS.
- [ ] **Step 5: Commit** `feat(calendar): personal event CRUD with reminders`.

---

### Task 3: Merged events endpoint

**Files:**
- Create: `app/Services/Calendar/CalendarFeedService.php`
- Modify: `app/Http/Controllers/Calendar/CalendarEventController.php` (add `index`), `routes/calendar.php`, `app/Services/Calendar/PersonalCalendarService.php` (add `serialize`)
- Test: `tests/Feature/Calendar/CalendarFeedTest.php`

**Interfaces:**
- Consumes: `PersonalDashboardService::calendarEvents(User, ?Carbon, ?Carbon): array`, `PersonalCalendarService::inRange`.
- Produces: `CalendarFeedService::events(User $user, Carbon $start, Carbon $end): array` merging Atlas events (existing shape: `id,title,start,end,type,url,muted,className`) with personal/Google events serialized as FullCalendar objects: `id` = `cal-{id}`, `title`, `start`/`end` (ISO with `+08:00` for timed; `Y-m-d` with exclusive end for all-day), `allDay`, `type` = `personal` or `google`, `className` = `['cal-personal']`/`['cal-google']` + `cal-color-{color}`, `extendedProps` = `{event_id, description, location, color, editable: bool, sync_status, reminders: [...]}`; Atlas items have `editable:false`.
- Produces: `GET /calendar/events?start&end` `calendar.events.index` (validation as existing endpoint, 62-day cap).

- [ ] **Step 1: Write failing tests**: `test_feed_includes_atlas_and_personal_events` (a leave + a personal event both present), `test_all_day_event_renders_on_its_manila_day` (Review Focus), `test_timed_event_at_2330_manila_stays_on_that_date`, `test_feed_excludes_other_users_events`, `test_range_over_62_days_is_capped`, `test_dashboard_calendar_events_endpoint_still_works`.
- [ ] **Step 2: Run** `--filter=CalendarFeedTest`; expect FAIL.
- [ ] **Step 3: Implement** `serialize(CalendarEvent): array` in `PersonalCalendarService` and the feed service; wire controller `index`.
- [ ] **Step 4: Run** feed + CRUD tests; PASS.
- [ ] **Step 5: Commit** `feat(calendar): merged Atlas + personal events feed`.

---

### Task 4: Reminders delivery

**Files:**
- Create: `app/Console/Commands/SendCalendarReminders.php` (signature `calendar:send-reminders`), `app/Mail/CalendarReminderMail.php` + blade `resources/views/emails/calendar-reminder.blade.php` (match the existing email blade style; check `resources/views/emails`)
- Modify: `config/notification_categories.php` (category `calendar` => label "Calendar", description, `mandatory` false; `request_types` `'Calendar Reminder' => 'calendar'`), `routes/console.php` (`Schedule::command('calendar:send-reminders')->everyMinute()->withoutOverlapping()`)
- Test: `tests/Feature/Calendar/CalendarRemindersTest.php`

**Interfaces:**
- Consumes: `NotificationService::notifyUser(User $user, string $requestType, string $referenceNo, string $newStatus, string $url, ?string $remarks = null, ?string $category = null): void` (handles in-app, DND, push) with requestType `'Calendar Reminder'`, reference = event title, status = "Starts {formatted time}", url `route('calendar.index')`.
- Produces: command logic — select reminders where `remind_at <= now()`, `sent_at` null, event exists; atomically claim with `UPDATE ... WHERE id=? AND sent_at IS NULL`; if `remind_at` older than 15 minutes, set `sent_at` without sending; else send per channel: `in_app`/`push` via `notifyUser`, `email` via queued `CalendarReminderMail` only when `Prefs::shouldDeliver($user,'calendar','email')`. `PersonalCalendarService::update` clears `sent_at` and recomputes `remind_at` for reminders whose new `remind_at` is in the future.

- [ ] **Step 1: Write failing tests**: `test_due_reminder_is_sent_once` (run command twice, one notification), `test_stale_reminder_is_marked_sent_without_notifying` (Review Focus), `test_editing_event_time_reschedules_reminder_and_clears_sent_at`, `test_deleted_event_reminder_never_fires`, `test_email_channel_queues_mail_only_when_pref_allows` (`Mail::fake`), `test_calendar_category_appears_in_preferences`.
- [ ] **Step 2: Run** `--filter=CalendarRemindersTest`; expect FAIL.
- [ ] **Step 3: Implement** command, mailable, config, schedule entry.
- [ ] **Step 4: Run tests**; PASS.
- [ ] **Step 5: Commit** `feat(calendar): reminder delivery command and Calendar notification category`.

---

### Task 5: Google gateway and per-user OAuth connection

**Files:**
- Create: `app/Services/Calendar/GoogleCalendarGateway.php`, `app/Services/Calendar/GoogleConnectionService.php`, `app/Http/Controllers/Calendar/GoogleConnectionController.php`
- Modify: `routes/calendar.php`
- Test: `tests/Feature/Calendar/GoogleConnectionTest.php`

**Interfaces:**
- Produces `GoogleCalendarGateway` (the only class touching `Google\Client`/`Google\Service\Calendar`; bound in the container so tests swap it with Mockery): `authUrl(string $state, string $loginHint): string` (scope `https://www.googleapis.com/auth/calendar.events`, `access_type=offline`, `prompt=consent`, `hd=crc.pshs.edu.ph`), `exchangeCode(string $code): array{refresh_token,access_token,expires_in,scope,email}` (email from ID token / userinfo), `refresh(GoogleCalendarConnection $c): array{access_token,expires_at}` (throws `GoogleAuthRevokedException` on `invalid_grant`), `revoke(string $token): void`, `insert(GoogleCalendarConnection $c, array $event): array`, `patch(GoogleCalendarConnection $c, string $id, array $event, ?string $etag): array`, `delete(GoogleCalendarConnection $c, string $id): void`, `list(GoogleCalendarConnection $c, array $params): array{items,nextPageToken,nextSyncToken}` (throws `GoogleSyncTokenExpiredException` on 410). Calls `refresh` transparently when expired.
- Produces `GoogleConnectionService`: `begin(User $user): string` (creates signed state stored in session, returns auth URL), `complete(User $user, string $state, string $code): GoogleCalendarConnection` (verifies state; rejects if Google email ≠ `$user->email` with `DomainException`), `disconnect(User $user): void` (revoke best-effort, status `disconnected`, null tokens, delete pending jobs for user, unlink Atlas-origin events (`google_event_id` null, `sync_status` `local_only`), delete `source=google` events), `markNeedsReconnect(GoogleCalendarConnection $c, string $why): void`.
- Produces routes: `GET /calendar/google/connect` `calendar.google.connect`, `GET /calendar/google/callback` `calendar.google.callback`, `DELETE /calendar/google` `calendar.google.disconnect`. All return 404 when `services.google_calendar.enabled` is false; all blocked when impersonating; callback failures redirect to `/calendar` with `error` flash ("Google connection unavailable"), never a 500.

- [ ] **Step 1: Write failing tests** (gateway mocked): `test_flag_off_returns_404`, `test_connect_redirects_to_google_with_offline_scope_and_state`, `test_callback_rejects_mismatched_google_email` (no connection row), `test_callback_rejects_bad_state`, `test_callback_stores_encrypted_tokens` (raw DB value ≠ plaintext), `test_disconnect_revokes_unlinks_and_removes_google_origin_events`, `test_connect_blocked_while_impersonating`, `test_oauth_error_shows_flash_not_500`.
- [ ] **Step 2: Run** `--filter=GoogleConnectionTest`; expect FAIL.
- [ ] **Step 3: Implement** gateway (real Google client code), service, controller, routes, two exception classes in `app/Services/Calendar/Exceptions/`.
- [ ] **Step 4: Run tests**; PASS.
- [ ] **Step 5: Commit** `feat(calendar): per-user Google OAuth connection behind flag`.

---

### Task 6: Push sync (Atlas → Google)

**Files:**
- Create: `app/Jobs/Calendar/PushEventToGoogleJob.php`, `app/Jobs/Calendar/DeleteGoogleEventJob.php`, `app/Services/Calendar/GoogleEventMapper.php`
- Modify: `app/Services/Calendar/PersonalCalendarService.php` (dispatch after create/update/delete when the user's connection is `connected`), `app/Services/Calendar/GoogleConnectionService.php` (on `complete`, dispatch initial push of up to 200 future `local_only` events)
- Test: `tests/Feature/Calendar/GooglePushTest.php`

**Interfaces:**
- Produces `GoogleEventMapper::toGoogle(CalendarEvent $e): array` (summary, description, location, `start`/`end` with `dateTime`+`timeZone: Asia/Manila`, or `date` for all-day with exclusive end) and `fromGoogle(array $g): array` (inverse, used in Task 7; no title => "(No title)").
- Produces `PushEventToGoogleJob(int $eventId)`: inserts when `google_event_id` null, else patches with etag; stores `google_event_id`, `google_etag`, `google_updated_at`, `sync_status=synced`; on 412 refetch-and-reapply once else `sync_status=error`; on `GoogleAuthRevokedException` calls `markNeedsReconnect` and does not retry (`$tries` 3 with backoff for transient errors only). `DeleteGoogleEventJob(int $userId, string $googleEventId)` deletes; ignores 404.
- Jobs no-op if the connection is not `connected` or flag is off.

- [ ] **Step 1: Write failing tests** (`Queue::fake` for dispatch assertions, mocked gateway for job bodies): `test_create_dispatches_push_when_connected`, `test_no_dispatch_when_disconnected_or_flag_off`, `test_push_job_inserts_and_stores_google_id`, `test_push_job_patches_with_etag_when_linked`, `test_all_day_event_maps_to_date_fields`, `test_revoked_token_marks_needs_reconnect_without_retry` (Review Focus), `test_delete_dispatches_delete_job_with_google_id`, `test_reconnect_pushes_at_most_200_future_local_events`.
- [ ] **Step 2: Run** `--filter=GooglePushTest`; expect FAIL.
- [ ] **Step 3: Implement** mapper, jobs, hooks in service.
- [ ] **Step 4: Run** Task 2/5/6 tests; PASS.
- [ ] **Step 5: Commit** `feat(calendar): push personal events to Google Calendar`.

---

### Task 7: Pull sync (Google → Atlas)

**Files:**
- Create: `app/Services/Calendar/GoogleSyncService.php`, `app/Jobs/Calendar/SyncGoogleCalendarJob.php`, `app/Console/Commands/SyncGoogleCalendars.php` (`calendar:google-sync`)
- Modify: `app/Http/Controllers/Calendar/GoogleConnectionController.php` (add `sync`), `app/Http/Controllers/Calendar/CalendarEventController.php` (on `calendar.index`: update `last_opened_at` at most hourly; dispatch sync job if `last_synced_at` older than 2 minutes), `routes/calendar.php` (`POST /calendar/google/sync` `calendar.google.sync`), `routes/console.php` (every 15 minutes)
- Test: `tests/Feature/Calendar/GoogleSyncTest.php`

**Interfaces:**
- Consumes: `GoogleCalendarGateway::list`, `GoogleEventMapper::fromGoogle`.
- Produces `GoogleSyncService::sync(GoogleCalendarConnection $c): void`: with no `sync_token` do full sync (`timeMin` −30d, `timeMax` +365d, `singleEvents=true`, pages of 250, stop at 2,500 events), else incremental with `syncToken`; upsert by `(user_id, google_event_id)` as `source=google`, `sync_status=synced`; `status=cancelled` deletes local copy (and reminders); an item whose `google_event_id` matches an Atlas-origin event updates it only if Google `updated` is newer than local `updated_at`; stores `nextSyncToken`, `last_synced_at`; `GoogleSyncTokenExpiredException` => clear `sync_token`, full re-sync once; `GoogleAuthRevokedException` => `markNeedsReconnect`. Guard: skip when flag off, status ≠ `connected`, or impersonating.
- Scheduled command syncs only connections with `last_opened_at` within 14 days.

- [ ] **Step 1: Write failing tests** (mocked gateway): `test_full_sync_creates_google_origin_events`, `test_google_event_without_title_gets_placeholder_and_all_day_date_maps` (Review Focus), `test_incremental_sync_updates_and_cancels`, `test_410_triggers_full_resync`, `test_revoked_token_flips_to_needs_reconnect`, `test_full_sync_stops_at_2500_events`, `test_google_cancellation_cascades_reminders`, `test_scheduled_command_skips_inactive_connections`, `test_opening_calendar_updates_last_opened_at_at_most_hourly`, `test_sync_endpoint_blocked_while_impersonating`.
- [ ] **Step 2: Run** `--filter=GoogleSyncTest`; expect FAIL.
- [ ] **Step 3: Implement** service, job (queued, `$timeout` 100), command, controller hooks, schedule.
- [ ] **Step 4: Run** all Calendar tests (`--filter=Calendar`); PASS.
- [ ] **Step 5: Commit** `feat(calendar): incremental Google → Atlas sync`.

---

### Task 8: Calendar page shell (read-only view)

**Files:**
- Create: `resources/js/Pages/Calendar/Index.vue`, `resources/js/Components/Calendar/CalendarRail.vue` (mini-month + layer toggles + Google status), `resources/js/Components/Calendar/CalendarToolbar.vue`, `resources/js/Components/Calendar/calendarStyles.css` (shared FullCalendar + `dash-calendar-*`/`cal-*` styles moved out of `Dashboard.vue`)
- Modify: `package.json` (add `@fullcalendar/timegrid`, `@fullcalendar/list`, `@fullcalendar/interaction` at the same `^6.1.19` as daygrid), `resources/js/Layouts/navigation.js` (a "Calendar" item with `CalendarDaysIcon`, `routeName: "calendar.index"`, near "Dashboard", visible to all employee roles — follow how the Dashboard item is gated)
- Verify: `npm run build`

**Interfaces:**
- Consumes: `GET calendar.events.index` (Task 3 shape), props `googleEnabled`, `googleStatus` (`not_connected|connected|needs_reconnect|unavailable`, plus `lastSyncedAt`).
- Produces: `Calendar/Index.vue` with full-height layout, FullCalendar (`dayGridMonth`, `timeGridWeek`, `timeGridDay`, `listWeek`), custom toolbar (Today, prev/next, title, view switch Month/Week/Day/Agenda), left rail with layer toggles (Personal, Google, and each Atlas `type`: leave, travel, activity, facility, vehicle, service, document, itjr, lab, holiday; state in `localStorage` wrapped in try/catch) filtering by `event.type`, Google status block with Connect / Reconnect / Sync now / Disconnect buttons (calls Task 5/7 routes), skeleton while loading, inline error + retry, `EmptyState` on empty agenda, Atlas items link to their `url`.
- Mobile: rail collapses into a top sheet toggle; month falls back to compact grid; no horizontal scroll.

- [ ] **Step 1: Install** the three FullCalendar packages in the dev container (`npm install --save @fullcalendar/timegrid@^6.1.19 @fullcalendar/list@^6.1.19 @fullcalendar/interaction@^6.1.19`).
- [ ] **Step 2: Implement** page, rail, toolbar, shared styles, nav item.
- [ ] **Step 3: Verify** `npm run build` clean; render the page in the throwaway preview approach from memory `reference_ui_preview_without_login` (Vite preview + stub layout) and screenshot Month/Week/Agenda + mobile width; fix visible defects.
- [ ] **Step 4: Commit** `feat(calendar): full-screen calendar page shell with layers`.

---

### Task 9: Create / edit UX (drawer, quick-add, reminders, drag)

**Files:**
- Create: `resources/js/Components/Calendar/EventDrawer.vue` (side drawer on desktop, bottom sheet on mobile; follow `resources/js/Components/Impersonation` bottom-sheet pattern), `resources/js/Components/Calendar/ReminderEditor.vue`, `resources/js/Components/Calendar/QuickAdd.vue`
- Modify: `resources/js/Pages/Calendar/Index.vue`
- Verify: `npm run build`

**Interfaces:**
- Consumes: `POST calendar.events.store`, `PATCH calendar.events.update`, `DELETE calendar.events.destroy` (JSON via axios), event payload shape from Task 2.
- Produces: click or drag-select on grid opens drawer with start/end prefilled; quick-add input ("+ New event", Enter creates a 1-hour event at the next hour); drawer fields: title, all-day toggle, start/end, location, notes, color swatches (the six allowed keys), reminders list with presets At start / 10 min / 30 min / 1 h / 1 day and channel checkboxes (In-app, Email, Push); Save / Delete (delete uses the project's tiered confirm pattern — run `npm run check:confirms`); drag/resize calls `PATCH` and reverts on failure; Atlas items are read-only (click opens link); Google-origin recurring instances read-only; views disabled-state in View-as (create/edit hidden, banner "Read-only while viewing as another user"). Keyboard: `t` today, `←/→`, `m/w/d/a`, `c` create, `Esc` closes drawer (ignored while typing in inputs). Errors from validation show inline.

- [ ] **Step 1: Implement** components and wire into page.
- [ ] **Step 2: Verify** `npm run build` and `npm run check:confirms` pass; preview-screenshot drawer on desktop and mobile widths; exercise create/drag in the preview with mocked axios and confirm payloads match the Task 2 request contract.
- [ ] **Step 3: Commit** `feat(calendar): event drawer, quick-add, reminders editor, drag/resize`.

---

### Task 10: Dashboard widget refactor

**Files:**
- Modify: `resources/js/Pages/Dashboard.vue` (replace the FullCalendar block at ~lines 464–500 and the `<style>` rules for `.dashboard-calendar` with the shared styles from Task 8)
- Create: `resources/js/Components/Calendar/MiniMonth.vue` (reuse in rail and widget)
- Test: `tests/Feature/PersonalDashboardServiceTest.php` (existing; must stay green)

**Interfaces:**
- Consumes: existing Dashboard props `calendarEvents`, `calendarRange`, `summary.upcoming_events`; `MiniMonth` props `events: Array`, emits `select-date(Date)`.
- Produces: widget with `data-help="dashboard-calendar"` retained: mini-month with event dots, "Next up" list (existing `nextEvents` logic kept), "Open full calendar" link to `route('calendar.index')`, selecting a date links to `route('calendar.index', { date })` and `Calendar/Index.vue` honors a `date` query param by jumping to it. Widget ignores page layer toggles (spec call #5) and shows personal + Google events too (add them to the dashboard payload by calling `CalendarFeedService::events` in `PersonalDashboardService::payload`'s calendar section only if that stays within the existing range/perf budget; otherwise the widget fetches via `calendar.events.index`).

- [ ] **Step 1: Run** `--filter=PersonalDashboardServiceTest` to capture the green baseline.
- [ ] **Step 2: Implement** widget, `MiniMonth.vue`, `date` query param handling in `Calendar/Index.vue`.
- [ ] **Step 3: Verify** baseline tests still pass, `npm run build` clean, preview screenshot of Dashboard card.
- [ ] **Step 4: Commit** `refactor(dashboard): compact My Calendar widget linking to full calendar`.

---

### Task 11: Whole-feature verification and handoff notes

- [ ] **Step 1:** Run `--filter=Calendar` plus `PersonalDashboardServiceTest`, `ApprovalInboxPrintTest` not required; run the full suite once (`php artisan test`) in the scratch DB and report any failures verbatim (2 pre-existing `SubstitutionRevocationTest` failures are known/unrelated).
- [ ] **Step 2:** `npm run build` clean; `php -l` on every touched PHP file (use the `lint` skill).
- [ ] **Step 3:** Write a short end-of-work report listing exactly what was and was not click-tested (real Google OAuth cannot be exercised in automation) and the manual open items: register `GOOGLE_CALENDAR_REDIRECT_URI` on the OAuth client; confirm Workspace Admin allows the app/scope; add `GOOGLE_CALENDAR_REDIRECT_URI` and `GOOGLE_CALENDAR_ENABLED` to SSM + ECS task definition; real-session click-test of connect/sync/reminders; `calendar:send-reminders` and `calendar:google-sync` run under the existing prod scheduler (confirm cron is running).
- [ ] **Step 4:** Do not push, merge or deploy; wait for Junlou's instruction.

---

## Self-Review

- **Spec coverage:** page/views (T8–9), personal CRUD (T2), reminders + Calendar category + DND (T4), layers (T8), dashboard refactor (T10), employees only (T1/T2), per-user OAuth + email-match + revoke + disconnect semantics + flag (T1/T5), push and etag/412 (T6), pull + syncToken/410 + caps + cancel cascade + hourly `last_opened_at` + 15-min schedule (T7), impersonation blocks (T2/T5/T7/T9), volume caps (T6/T7), Phase 2 items excluded.
- **Type consistency:** gateway method names (`list`, `insert`, `patch`, `delete`, `refresh`), exceptions (`GoogleAuthRevokedException`, `GoogleSyncTokenExpiredException`), `serialize`, `CalendarFeedService::events`, status values (`connected|needs_reconnect|disconnected`; sync_status `local_only|synced|pending|error`) are used identically across tasks.
- **Proportion:** tasks carry signatures, test names and spec values; bodies left to the implementer.
