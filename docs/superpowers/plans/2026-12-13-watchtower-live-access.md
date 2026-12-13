# WatchTower Live Access Map Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A "Live Access" tab in Atlas WatchTower showing who is using Atlas, from roughly where and on what device, on an illustrated map with staff avatars.

**Architecture:** A presence entry per session is written to Redis after each real request. A snapshot builder applies the privacy rules on the server and serves JSON that the tab polls every 15 seconds. A 5-minute command stores names-free hourly peaks for replay.

**Tech Stack:** Laravel 12, Redis, MySQL, Vue 3 `<script setup>` (plain JS), Tailwind, `d3-geo` (the only new dependency).

**Spec:** `docs/superpowers/specs/2026-12-13-watchtower-live-access-design.md`

## Global Constraints

- Work on branch `devoct2026`; stage files by name; no push, merge or deploy.
- Migrations are additive only, with `down()`.
- Every presence write is inside `try/catch`; it never changes a response.
- No IP address, raw user agent or precise coordinate (more than 1 decimal) is stored.
- Both settings default off: `watchtower.live_access_collect`, `watchtower.live_access`.
- Names and photos leave the server only for holders of `atlas.watchtower.usage`; students and parents are never sent individually; fewer than 5 students+parents at a place are merged into "Other places".
- Copy: "approximate", "Not on campus network" (never "off campus"), "Location unavailable".
- Status: active under 5 minutes (green), idle 5 to 30 (amber), dropped after 30.
- No new Composer package. UI works at 390px, in night mode (`npm run check:theme`), and with reduced motion. No gradient text, glass or blobs.
- PHP tests, one run at a time:
  `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit <path>"` (from `/Users/junlou/bugsaymis-docker`).

## Review Focus

1. Cloudflare city names with accents or bad bytes (`Parañaque`, Latin-1): must not break the JSON; show a valid name or "Location unavailable". (Task 2)
2. Redis down: requests succeed and the tab says live data is unavailable, never "0 online". (Tasks 3, 5)
3. An IPv6 client on campus: campus rules are IPv4, so it must fall back to the Cloudflare place without error. (Task 2)
4. An account deactivated or suspended while its entry is still live: not shown. (Task 5)
5. A session id that changes mid-visit (sign-in, two-step check): one avatar, not two. (Task 5)

## File Structure

| File | Responsibility |
|---|---|
| `app/Services/Atlas/LiveAccess/DeviceParser.php` | user agent → device, OS, browser |
| `app/Services/Atlas/LiveAccess/PlaceResolver.php` | request → place |
| `app/Services/Atlas/LiveAccess/PresenceStore.php`, `RedisPresenceStore.php`, `ArrayPresenceStore.php` | live entries (mirrors `Usage/UsageBuffer`) |
| `app/Services/Atlas/LiveAccess/PresenceRecorder.php` | decides who and whether to record |
| `app/Services/Atlas/LiveAccess/LiveAccessSnapshot.php` | grouping, permissions, small-group merge |
| `app/Services/Atlas/LiveAccess/LiveAccessHistory.php` | writes and reads hourly peaks |
| `app/Http/Controllers/Atlas/LiveAccessController.php` | two JSON endpoints (keeps the WatchTower controller from growing) |
| `app/Console/Commands/AtlasLiveAccess.php`, `AtlasPresenceSnapshot.php` | settings switch; 5-minute snapshot |
| `resources/js/Components/Atlas/Watchtower/LiveAccess/` | `LiveAccessTab`, `AccessMap`, `PlaceMarker`, `PersonCard`, `Breakdowns`, `LiveFeed`, `ReplayTimeline` |
| `resources/js/Utils/liveAccessLayout.js` | pure layout and filter helpers |

---

### Task 1: Device parser

**Files:** Create `app/Services/Atlas/LiveAccess/DeviceParser.php`; Test `tests/Unit/Atlas/DeviceParserTest.php`

**Interfaces — Produces:** `DeviceParser::parse(?string $userAgent): array{device:string, os:string, browser:string}`; `device` ∈ `desktop|phone|tablet|unknown`; `os` ∈ `Windows|macOS|iOS|iPadOS|Android|Linux|ChromeOS|Unknown`; `browser` ∈ `Chrome|Edge|Safari|Firefox|Opera|Samsung Internet|Other`.

- [ ] **Step 1: Write the failing test** — data-provider `test_parses_common_agents` with real user agent strings and these results:
  Windows Chrome → `desktop/Windows/Chrome`; Windows Edge (`Edg/`) → `desktop/Windows/Edge`; macOS Safari → `desktop/macOS/Safari`; iPhone Safari → `phone/iOS/Safari`; iPhone Chrome (`CriOS`) → `phone/iOS/Chrome`; iPad with `iPad` token → `tablet/iPadOS/Safari`; Android phone (`Mobile`) → `phone/Android/Chrome`; Android without `Mobile` → `tablet/Android/Chrome`; Samsung → `phone/Android/Samsung Internet`; Linux Firefox → `desktop/Linux/Firefox`; `null` and `''` → `unknown/Unknown/Other`.
- [ ] **Step 2: Run it** — Expected: FAIL, class not found.
- [ ] **Step 3: Implement** — ordered `preg_match` checks (Edge, Opera and Samsung before Chrome; iOS before macOS; Android before Linux).
- [ ] **Step 4: Run it** — Expected: PASS.
- [ ] **Step 5: Commit** `feat(watchtower): device parser for live access`

### Task 2: Place resolver

**Files:** Create `LiveAccess/PlaceResolver.php`, `config/watchtower.php`; Test `tests/Feature/Atlas/LiveAccess/PlaceResolverTest.php`

**Interfaces**
- Consumes: `NetworkTrustService::resolve(?string $ip)['status'] === 'trusted'`.
- Produces: `PlaceResolver::resolve(Request $request): array{place_key:string, place_label:string, country:?string, lat:?float, lon:?float, campus:bool}`.
- `config('watchtower.campus')` = `['label' => 'PSHS-CRC Campus', 'lat' => 8.9, 'lon' => 125.6]`.

Rules: IP is `$request->server('REMOTE_ADDR')` only. Campus → key `campus`. Else headers `cf-ipcity`, `cf-region`, `cf-ipcountry`, `cf-iplatitude`, `cf-iplongitude` → key `ph:{slug region}:{slug city}`, label `City, Region`; outside PH key `intl:{CC}`; country `XX`, `T1` or missing → key `unknown`, label `Location unavailable`. Coordinates `round(,1)`; non-numeric or out of range → both null. Strings must pass `mb_check_encoding` (else convert from ISO-8859-1), then `Str::limit` 60. The campus rules are cached 60 seconds inside the resolver.

- [ ] **Step 1: Write failing tests**
  - `test_campus_rule_wins_over_cloudflare_headers` → `campus=true`, `place_key='campus'`, label and coordinates from config.
  - `test_forged_x_forwarded_for_or_cf_connecting_ip_does_not_grant_campus` → REMOTE_ADDR outside, headers carry a campus IP → `campus=false`.
  - `test_city_from_headers_is_rounded` → `8.94753`/`125.54062` → `8.9`/`125.5`, key `ph:caraga:butuan`.
  - `test_outside_ph_and_unknown_countries` → `SG` → `intl:SG`; `XX`, `T1`, none → `unknown`.
  - `test_accented_and_latin1_city_names_stay_valid_utf8` → `json_encode($result) !== false` and label contains `Parañaque` for both encodings.
  - `test_ipv6_client_falls_back_to_headers`; `test_garbage_coordinates_are_null`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** the signature above. **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(watchtower): resolve a request to a campus or approximate place`

### Task 3: Presence store, recorder and switches

**Files:** Create `LiveAccess/{PresenceStore,RedisPresenceStore,ArrayPresenceStore,PresenceRecorder}.php`, `app/Console/Commands/AtlasLiveAccess.php`; Modify `app/Providers/AppServiceProvider.php` (binding beside `UsageBuffer`, Logout listener), `app/Http/Middleware/AtlasRequestStatsMiddleware.php` (`terminate`), `app/Services/Atlas/WatchTowerAccess.php`, `StudentPortal/AuthController::logout`; Test `tests/Feature/Atlas/LiveAccess/PresenceRecorderTest.php`

**Interfaces**
- Consumes: Tasks 1, 2; `AtlasModuleResolver::resolve()`; `ImpersonationService::impersonatorId()` and session `student_impersonated_by`.
- Produces:
  - `PresenceStore { put(string $member, array $entry): void; forget(string $member): void; since(int $timestamp): array; }` — `since` returns `member => entry`, skips members whose hash expired, prunes older than 30 minutes, and lets Redis errors throw.
  - Entry keys: `subject` (`u:{id}`|`s:{pisaysystemID}`), `user_id` ?int, `audience` (`staff|student|parent`), `device`, `os`, `browser`, `place_key`, `place_label`, `country`, `lat`, `lon`, `campus`, `module_key`, `module_name`, `app` (`web|atlasgo`), `at` int.
  - `PresenceRecorder::record(Request $request, Response $response): void`; `forget(Request $request): void`; member = `hash('sha256', $request->session()->getId())`.
  - `WatchTowerAccess::liveAccessCollecting(): bool` (cached 60s), `liveAccessEnabled(): bool`.
  - `php artisan atlas:live-access {collect|tab} {on|off}` writes the setting (group `atlas`) and clears the cache.

Record when: collecting is on; status < 400; the route is named and not in `usage_excluded_routes`; and not (XHR GET without `X-Inertia`), so polling never keeps someone "active". A signed-in `User` is `staff` when `isEmployeeAccount()`, otherwise `parent` or `student` by role. Student portal requests have no `$request->user()`: use session `student_pisaysystemID`, audience `student`. Under view-as or acting-as (`session('true_user_id')`), the entry belongs to the real person. Call it from `terminate()` before the existing early return on missing user, in its own `try/catch`.

- [ ] **Step 1: Write failing tests**
  - `test_nothing_is_recorded_while_collection_is_off`
  - `test_staff_page_visit_is_recorded_without_ip_or_user_agent` → entry keys equal the list above exactly.
  - `test_polling_and_error_requests_do_not_record`
  - `test_student_portal_session_is_recorded_as_student`
  - `test_view_as_records_the_real_administrator` (employee and student view-as)
  - `test_logout_removes_the_entry` (staff and student)
  - `test_page_still_loads_when_the_store_throws` → bind a throwing store, `assertOk()`.
  - `test_command_toggles_each_setting`
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** Redis keys `atlas:presence` (sorted set) and `atlas:presence:{member}` (JSON string, TTL 1800).
- [ ] **Step 4: Run** this file and `tests/Feature/Atlas` — PASS.
- [ ] **Step 5: Commit** `feat(watchtower): record live presence per session (off by default)`

### Task 4: Hourly history

**Files:** Create migration `2026_12_15_100000_create_atlas_presence_hourly_table.php`, `app/Models/Atlas/AtlasPresenceHourly.php`, `LiveAccess/LiveAccessHistory.php`, `AtlasPresenceSnapshot.php`; Modify `routes/console.php`; Test `tests/Feature/Atlas/LiveAccess/PresenceHistoryTest.php`

**Interfaces**
- Produces: table `atlas_presence_hourly` (`hour_bucket`, `place_key` 120, `place_label`, `lat`, `lon` decimal(5,1) nullable, `campus` bool, `audience`, `device`, `os`, `peak_sessions`, `peak_people`), unique on (`hour_bucket`,`place_key`,`audience`,`device`,`os`). Rows with `device='all'`, `os='all'` hold distinct people for that place and audience.
- `LiveAccessHistory::capture(): int`; command `atlas:presence-snapshot`, scheduled `->everyFiveMinutes()->withoutOverlapping()`.

- [ ] **Step 1: Write failing tests**
  - `test_snapshot_is_idempotent_and_keeps_the_higher_peak` (3 people, then 1 in the same hour → stays 3; running twice adds no rows)
  - `test_one_person_on_two_devices_counts_once_in_the_all_row`
  - `test_entries_older_than_5_minutes_are_not_counted`
  - `test_rows_older_than_13_months_are_trimmed`
  - `test_no_column_holds_a_user_or_subject_id`
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** (entries active in the last 5 minutes; upsert with `GREATEST`). **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(watchtower): keep hourly live-access peaks without names`

### Task 5: Snapshot and endpoint

**Files:** Create `LiveAccess/LiveAccessSnapshot.php`, `LiveAccessController.php`; Modify `routes/web.php` (WatchTower group), `config/atlas-modules.php` (exclude `atlas.watchtower.live-access*`); Test `tests/Feature/Atlas/LiveAccess/LiveAccessEndpointTest.php`

**Interfaces**
- Produces: `GET atlas/watchtower/live-access` (`atlas.watchtower.live-access`); `LiveAccessSnapshot::build(bool $withPeople): array`; 404 when the tab setting is off.
- Shape: `{available, refreshed_at, counts:{online,campus,elsewhere,devices,places}, places:[{key,label,campus,approximate,lat,lon,staff,students,parents,people:[{id,name,initials,photo,state,devices:[{device,os,browser,module,last_activity}]}]}], other:{students,parents}, outside_ph:[{country,count}], unknown:int, breakdown:{devices,os,browsers,modules}, feed:[{id,name,device,place,module,at}]}`
- `online` = distinct subjects active in 5 minutes; `elsewhere` = online − campus. `photo` is the raw `profile_picture` value. Without `$withPeople`, `people` and `feed` are `[]`. `feed` is staff only, newest 30. Cache 10 seconds per `$withPeople`. Viewing is audit-logged `watchtower.live_access.viewed`, once an hour per viewer.

- [ ] **Step 1: Write failing tests**
  - `test_requires_view_permission`, `test_is_404_while_the_tab_is_off`
  - `test_without_usage_permission_no_names_ids_or_photos_are_sent` (search the whole JSON)
  - `test_students_and_parents_are_never_listed_individually`
  - `test_fewer_than_5_students_and_parents_at_a_place_are_merged_into_other` (4 → `other`; 5 → shown)
  - `test_two_devices_give_one_person_with_two_devices_and_counted_once`
  - `test_same_device_under_two_session_ids_shows_once` (keep the newest)
  - `test_inactive_and_suspended_accounts_are_left_out`
  - `test_state_turns_idle_after_5_minutes_and_is_dropped_after_30`
  - `test_store_failure_reports_unavailable_not_zero` → `available=false`, `counts=null`
  - `test_viewing_is_audit_logged_once_an_hour`
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** (load users in one query with `whereIn`, `status <> 'inactive'`; use the suspension column that `EnsureNotSuspended` reads). **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(watchtower): live access snapshot with privacy rules`

### Task 6: The tab — map, avatars, panels, feed

**Files:** Create the `LiveAccess/` components (not `ReplayTimeline` yet), `Utils/liveAccessLayout.js`, `resources/js/data/ph-provinces.json`; Modify `Pages/Atlas/WatchTower.vue`, `AtlasWatchTowerController::index()` (`can.liveAccess`), `package.json`; Test `tests/js/liveAccessLayout.test.mjs`

**Interfaces**
- Consumes: Task 5 shape; `useWatchData(..., { every: 15000 })`; `storageUrl()`; `Utils/chartTheme` colours.
- Produces: `visibleAvatars(people, max) → {shown, more}` (active first, then most recent); `ringPositions(count, radius) → [{x,y}]`; `filterPlaces(places, {placeKey, device, module}) → places`. `AccessMap` props `places`, `view` (`ph|caraga`), `selected`; emits `select-place`, `select-person`.
- Boundaries: geoBoundaries PHL ADM2 (openly licensed, CC BY), simplified to under 200 KB, credited under the map. Caraga view = the five Caraga provinces.

- [ ] **Step 1: Write failing JS tests** — `visibleAvatars` with 61 people and max 3 → 3 shown, `more=58`, idle never ahead of active; `ringPositions(3, 40)` → 3 distinct points at distance 40; `filterPlaces` by `device:'phone'` drops places with no phone and keeps counts right.
- [ ] **Step 2: Run** `npm run test:js` — FAIL. **Step 3: Implement** the helpers; run — PASS.
- [ ] **Step 4: Build the components** per the spec's "Screen" and "Avatars" sections: five counters; view switch; SVG map with `geoMercator`; hub and flow lines animated only under `motion-safe:`; round avatars with initials fallback, device badge and status ring; "+N" opening the list; `PersonCard`; group icon with counts for students and parents; "approximate" popover (mobile data note); "Location unavailable", "Other places" and "Outside the Philippines" lists; empty state; unavailable state. The tab appears only when `can.liveAccess`; the map lazy-loads with `defineAsyncComponent`.
- [ ] **Step 5: Verify** — `npm run check:theme`, `npm run build`; screenshot with sample presence (Vite preview recipe in `_preview/`) at desktop and 390px, light and night; console clean. Send the screenshots to Junlou.
- [ ] **Step 6: Commit** `feat(watchtower): live access map with staff avatars`

### Task 7: Replay and peak insights

**Files:** Create `ReplayTimeline.vue`; Modify `LiveAccessHistory.php`, `LiveAccessController.php`, `routes/web.php`, `LiveAccessTab.vue`; Test `tests/Feature/Atlas/LiveAccess/LiveAccessHistoryEndpointTest.php`

**Interfaces — Produces:** `LiveAccessHistory::read(string $range): array`; `GET atlas/watchtower/live-access/history?range=24h|7d` (`atlas.watchtower.live-access.history`) → `{range, hours:[{at, places:[{key,label,campus,lat,lon,staff,students,parents}], other:{students,parents}}], insights:{peak_hour:{at,people}|null, top_place:{label,people}|null}}`.

- [ ] **Step 1: Write failing tests** — `test_range_must_be_24h_or_7d` (422); `test_small_student_and_parent_groups_are_merged_in_history_too`; `test_hours_are_ordered_and_labelled_in_app_timezone`; `test_empty_history_returns_no_insights`; `test_requires_view_permission`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** (read only the `all` rows). **Step 4: Run** — PASS.
- [ ] **Step 5: UI** — slider with play/pause feeding `AccessMap` with counts only (no avatars), "Live" button returning to now; build and screenshot.
- [ ] **Step 6: Commit** `feat(watchtower): replay live access for 24 hours and 7 days`

### Task 8: AtlasGo sessions

**Files:** Modify `PresenceRecorder.php`, `bootstrap/app.php` (api group); Test `tests/Feature/Atlas/LiveAccess/AtlasGoPresenceTest.php`

**Interfaces — Produces:** API requests authenticated by Sanctum recorded with `app='atlasgo'`, `device='phone'`, member = `hash('sha256', 'token:'.$tokenId)`; `Student` → `student`, `ParentContact` → `parent` (subject `p:{id}`), `User` → by `isEmployeeAccount()`; `IctEquipmentDevice` never recorded. `os` from the user agent (`okhttp` → Android, `CFNetwork`/`Darwin` → iOS, else Unknown); add these two cases to `DeviceParser`.

- [ ] **Step 1: Write failing tests** — one per principal type, `test_ict_agent_is_never_recorded`, `test_staff_token_request_is_not_double_counted_with_web` (one person, two devices).
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** as a terminable middleware or an `app()->terminating` hook that runs after `auth:sanctum` has resolved the user. **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(watchtower): include AtlasGo sessions in live access`

### Task 9: Whole-feature check and handover

- [ ] **Step 1:** Run `tests/Feature/Atlas` and `tests/Unit/Atlas`, then `npm run test:js`, `npm run check:theme`, `npm run build` — all pass.
- [ ] **Step 2:** On dev: run the migration, `atlas:live-access collect on`, `tab on`, browse as two users, confirm the map and one `atlas:presence-snapshot` row.
- [ ] **Step 3:** Draft the privacy notice paragraph for the privacy officer and list the owner steps: privacy notice, then Cloudflare "Add visitor location headers", then `collect on`, then `tab on`.
