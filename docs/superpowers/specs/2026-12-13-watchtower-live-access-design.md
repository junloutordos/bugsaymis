# Atlas WatchTower — Live Access Map — Design

Status: approach, privacy rules, phases and avatars approved by Junlou 2026-12-13. This written document awaits review. No code yet.

## Intent
Add a "Live Access" tab to Atlas WatchTower (`/atlas/watchtower`) that shows, in near real time, who is using Atlas, from where, and on what device, as an illustrated map with avatars. It should look premium and modern and be readable at a glance.

## Goals
- A live map (Philippines and Caraga views) with a campus marker and city markers.
- Staff shown as avatars with device badges; students and parents as anonymous group counts.
- Device type, operating system and browser breakdown; current module per staff session.
- Replay of the last 24 hours and 7 days.
- Works in night mode and at 390px.

## Non-goals
- No building, room or street-level location, and no GPS or browser geolocation.
- No outside map or tile service, no new AWS resources, no websocket work.
- No tracking of signed-out visitors.
- No movement trail of any individual.

## Anti-goals (failure even if it works)
- Approximate location presented as exact.
- A student or parent identifiable by name, face or individual marker.
- Monitoring that slows or breaks an ordinary request.
- AI-template look: no gradient text, glass badges or blobs.

## Approaches considered
- **A. Own illustrated SVG map (chosen).** Bundled boundary data drawn in Atlas's style. No third party, no fees, full control of the look. Less geographic detail.
- **B. Street map service (MapLibre/Leaflet with tiles, or Google/Mapbox).** More detail, but a third party, possible fees, and it suggests precision the data does not have.
- **C. A charting library with map support (ECharts).** Rich effects, but a second chart system next to Chart.js.

## Existing pieces this builds on
- `AtlasRequestStatsMiddleware` (web only) already keeps `atlas:active_users` and `atlas:user_meta:{id}` in Redis: one entry per user, IP and user agent. Left unchanged.
- nginx rewrites `REMOTE_ADDR` from `CF-Connecting-IP`; the origin accepts only Cloudflare.
- `App\Services\HR\NetworkTrustService` matches an IP against the active campus network rules (`OnlinePunchNetworkRule`). A match is conclusive; a non-match is not.
- `WatchTowerAccess` and `atlas.watchtower.usage`; tabs in `Pages/Atlas/WatchTower.vue`; `useWatchData` for lazy, auto-refreshing JSON; `AtlasModuleResolver` for module names; `config('atlas-modules.usage_excluded_routes')`.
- Staff photos are `users.profile_picture`, shown with the `storageUrl()` helper.

## Design

### Presence (one entry per session, not per user)
- Written after the response, inside `try/catch`; any Redis failure is ignored.
- Redis sorted set `atlas:presence` (member = hash of the session or token id, score = last activity) and a hash per member with a 30-minute TTL: user id, audience (staff, student, parent), device type, OS, browser, place key, place label, rounded coordinates, campus flag, module, last activity.
- No IP address and no raw user agent is stored in the presence data.
- Polling routes do not refresh last activity, so an idle open tab turns amber.
- Sign-out removes the entry.
- During view-as or acting-as, the entry belongs to the real person signed in, never the target.

### Place
1. Campus rule match: placed on the campus marker, whatever Cloudflare says.
2. Otherwise Cloudflare visitor location headers: city, region, country, latitude and longitude rounded to one decimal (about 11 km).
3. Neither: "Location unavailable", listed beside the map, never plotted.

Places outside the Philippines appear as an "Outside the Philippines" list by country, not on the map.

Every non-campus place is labelled "approximate". Mobile data often resolves to Manila or Cebu; the info popover says so. "Not on campus network" is the wording, never "off campus".

### Device
A small in-house user agent parser (no new Composer package): desktop, phone or tablet; OS; browser. An iPad that identifies as a Mac shows as desktop.

### Screen
- Counters: online now, on campus network, elsewhere, devices, places.
- Map: Philippines view and Caraga view; pulsing markers; lines into an Atlas hub. Motion is off when the viewer prefers reduced motion.
- Side panel: devices, OS, browsers, modules in use.
- Live feed: staff by name; students and parents as totals.
- Timeline: replay of 24 hours or 7 days, counts only.
- Clicking a place, device or module filters all panels.

### Avatars
- Staff: round photo, or initials when there is none, with a device badge. Green ring under 5 minutes, amber from 5 to 30.
- One avatar per person per place, with a badge for each device there. The same person in two places appears in both.
- A crowded marker shows a few avatars and "+N"; clicking opens the list.
- Clicking an avatar opens a card: name, devices, browser, approximate place, current module, last activity.
- Avatars are arranged around the marker and do not represent positions.
- Students and parents: group icon and count only.

### Privacy and permissions
- The tab needs `atlas.watchtower.view`. Names, photos, the staff feed and the avatar card need `atlas.watchtower.usage`; without it the server sends no identities and the map shows person icons and counts.
- Students and parents are never sent to the browser individually. A place with fewer than 5 of them is merged into "Other places".
- Opening the tab is audit-logged, at most once an hour per viewer.
- History holds counts only, no user ids.
- The privacy officer adds this processing to the privacy notice before collection is turned on in production.

### Data flow
- `GET /atlas/watchtower/live-access`: current snapshot, cached about 10 seconds; the page polls every 15 seconds while visible.
- `GET /atlas/watchtower/live-access/history?range=24h|7d`.
- A scheduled command every 5 minutes writes `atlas_presence_hourly` (hour, place, campus flag, audience, device type, OS, peak sessions, peak people), upserting the higher value. Rows older than 13 months are trimmed.

### Errors
If Redis is unreachable the tab says live data is unavailable. It never shows zero as if nobody were online.

## Phases
1. **Collect.** Parser, place resolver, presence writer, history table and command. Nothing visible.
2. **Live map.** Endpoint, tab, map, counters, breakdowns, avatars, feed.
3. **History and mobile.** Replay, peak-place insights, AtlasGo (API) sessions. Exact phone details may need an app release; until then AtlasGo shows as a phone on AtlasGo.
4. **Optional alerts.** Staff sign-in from an unusual country, off by default. Built only if the owner asks.

## Rollout
- Two settings, both off by default: `watchtower.live_access_collect` and `watchtower.live_access`. The tab also needs the command center on.
- Additive migration only. One new small front-end dependency, `d3-geo`.
- The owner enables Cloudflare's "Add visitor location headers" managed transform. Without it the campus marker still works.
- Deploy only when the owner says so.

## Testing
PHPUnit: parser cases; place precedence (campus, headers, neither); forged headers ignored for campus matching; no identities without the usage permission; no individual students or parents in any response; small-group merge; view-as attribution; request still succeeds when Redis throws; snapshot idempotent. Browser check with seeded sample presence, desktop and 390px, light and night, console clean.

## Calls made while writing (please check)
- Small-group threshold of 5 for students and parents.
- Collection has its own off switch, tied to the privacy notice.
- 5-minute history snapshots, 13-month retention.
- Outside the Philippines as a list rather than a world map.
- In-house device parser instead of a package.

## Left to the builder
The boundary data source (must be openly licensed, simplified for small size, credited if its licence asks), marker clustering and animation detail, component split, and the parser's internals.

## Handover

### Draft for the privacy notice (for the privacy officer to edit and approve)

> **Who is using Atlas right now.** To keep Atlas secure and running well, authorised administrators can see which staff are using it, the kind of device, operating system and browser, the module in use, whether the connection is from the campus network, and otherwise an approximate city taken from the internet connection. Students and parents appear only as totals and are never named on this screen. No GPS location, no IP address and no precise position is kept for this screen. Live entries disappear 30 minutes after the last activity. Hourly counts without names are kept for 13 months.

### Turning it on, in this order
1. The privacy officer approves and publishes the notice.
2. In Cloudflare: Rules → Transform Rules → Managed Transforms → turn on "Add visitor location headers".
3. After deployment, on the production server: `php artisan atlas:live-access collect on`.
4. When ready to view: `php artisan atlas:live-access tab on`.

To stop at any time: the same commands with `off`.
