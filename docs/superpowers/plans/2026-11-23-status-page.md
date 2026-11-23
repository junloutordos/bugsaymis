# Atlas Status Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A public, independently hosted status page for Atlas (uptime bars, incidents, maintenance) whose data comes from an outside prober, with incidents authored in the MIS.

**Architecture:** A Tokyo Lambda prober writes per-minute results to DynamoDB and an aggregator publishes `status.json` to S3/CloudFront. A static Vue 3 page on `status.bugsaymis.online` reads `status.json`, `incidents.json` (published by the MIS) and `override.json` (break-glass). The MIS only adds a probe endpoint, admin pages and a publisher.

**Tech Stack:** Laravel 12 / PHPUnit, Vue 3 + Tailwind + Vite (separate static build, plain JS), Node 22 Lambda (`node:test`), OpenTofu, S3 + CloudFront + ACM (us-east-1) + DynamoDB + EventBridge + SSM.

**Spec:** `docs/superpowers/specs/2026-11-23-status-page-design.md`

## Global Constraints

- Uptime comes from the external prober only, never from the MIS reporting on itself.
- State changes only after 2 consecutive failed minutes; major outage minute = fully down; degraded = up but day amber; maintenance excluded from %.
- Days are `Asia/Manila`; dates `en-PH`; times shown in PHT.
- Public JSON and page expose component names only: no hostnames, error text, versions, counts, student data.
- MIS side: additive migrations only (blue-green); permissions `status.view`, `status.manage`; no `FormData`; `Storage::disk('s3')`; plain JS, no TypeScript; named routes; stage files by name; never push or deploy unless the owner says so.
- Secrets live in SSM/Secrets Manager. The probe secret header name is `X-Atlas-Probe`.
- UI: Atlas blue palette, navy text, no gradient text/glass/blobs, status colors only for status, status never color-only, verified at 390px, light + dark.
- Page hostname: `status.bugsaymis.online`. DNS for `bugsaymis.online` is hosted on Cloudflare (Crazy Domains is registrar only; its DNS zone is not in effect): only an ACM validation CNAME and a CNAME to CloudFront, both DNS-only (not proxied), added in the Cloudflare dashboard.

## Review Focus

1. Prober blocked by Cloudflare WAF (403/challenge): record as `probe_blocked` (no data), never as an outage.
2. Prober or publisher stops running: page shows a "data may be out of date" banner when `generatedAt` is older than 5 minutes, never a stale green.
3. Days with no data (before launch, gaps): `nodata`, excluded from uptime %, drawn grey.
4. Manila day boundary and a maintenance window overlapping an outage: assigned to the correct day; maintenance minutes excluded.
5. Incident title/body containing HTML or script: rendered as plain text on the page and in the Atom feed.

---

## File Structure

```
status-page/                         # new top-level dir in this repo
  prober/  src/{config,checks,state,handler}.js  test/*.test.js  package.json
  aggregator/ src/{uptime,publish,handler}.js     test/*.test.js  package.json
  site/    src/{main.js,App.vue,data/,components/}  tests/  package.json vite.config.js
  infra/   *.tf                      # OpenTofu module (to be imported into the Atlas IaC repo)
  scripts/post-override.mjs          # break-glass
app/Http/Controllers/ProbeController.php
app/Http/Controllers/Admin/StatusAdminController.php
app/Services/Status/StatusPublisher.php
app/Models/Status/{Component,Incident,IncidentUpdate,Maintenance}.php
database/migrations/2026_11_23_*_create_status_tables.php
database/seeders/StatusPermissionSeeder.php
resources/js/Pages/Admin/Status/{Index,IncidentForm,MaintenanceForm}.vue
tests/Feature/Status/*.php
.github/workflows/status-site.yml
```

JSON contracts (defined once, used by all tasks):

- `status.json`: `{ generatedAt: ISO, overall: 'operational'|'degraded'|'partial_outage'|'major_outage', components: [{ id, name, group, status: 'operational'|'degraded'|'partial_outage'|'major_outage'|'probe_blocked', uptime30: number|null, uptime90: number|null, days: [{ date: 'YYYY-MM-DD', uptime: number|null, state: 'up'|'degraded'|'down'|'maintenance'|'nodata' }], latency: [{ t: ISO, ms: number }] }] }`
- `incidents.json` (written by the MIS): `{ generatedAt, incidents: [{ id, title, status: 'investigating'|'identified'|'monitoring'|'resolved', impact: 'minor'|'major'|'critical', componentIds: string[], startedAt, resolvedAt|null, auto: boolean, updates: [{ status, body, at }] }], maintenances: [{ id, title, body, componentIds, startsAt, endsAt, status: 'scheduled'|'in_progress'|'completed' }] }`
- `override.json` (break-glass): `{ message, impact, postedAt, componentIds }` or absent.
- Component ids: `web`, `signin`, `portal`, `mobile-api`, `realtime`, `email`, `documents`, `biometric`, `storage`, `dyna` (final list fixed in Task 3).

---

## Phase A: Probing and data

### Task 1: Deep probe endpoint in the MIS

**Files:** Create `app/Http/Controllers/ProbeController.php`; Modify `routes/web.php:109-112` (add beside `/_status`); Test `tests/Feature/Status/ProbeEndpointTest.php`.

**Interfaces:** Produces `GET /_probe` (route name `system.probe`) returning `{ database, redis, queue, storage, biometric }`, each `'ok'|'degraded'|'fail'`, no other detail. Secret from `config('services.status_probe.secret')` (env `STATUS_PROBE_SECRET`).

- [ ] **Step 1: Write failing tests** in `ProbeEndpointTest`: `test_missing_header_returns_404`, `test_wrong_secret_returns_404`, `test_valid_secret_returns_only_component_keys_with_ok_fail_values` (assert exact key set and that no key contains the word `error`), `test_database_failure_reports_fail_not_500` (mock `DB::select` to throw), `test_endpoint_is_throttled` (31st request in a minute is 429).
- [ ] **Step 2: Run** `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=ProbeEndpointTest"`. Expected: FAIL (route missing).
- [ ] **Step 3: Implement** `ProbeController::__invoke(Request): JsonResponse`. Compare the header with `hash_equals`; any mismatch or empty configured secret returns 404. Reuse the DB/Redis/failed_jobs logic from `HealthController::check`; `storage` = S3 `exists` on a fixed key; `biometric` = ok when the latest attendance-sync timestamp is under 30 minutes old (builder: find the existing last-sync column; if none exists, drop `biometric` from this endpoint and Task 3's config). Route has `throttle:30,1`, no `auth`.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `git add app/Http/Controllers/ProbeController.php routes/web.php config/services.php tests/Feature/Status/ProbeEndpointTest.php` then `git commit -m "feat(status): secret-guarded deep probe endpoint"`.

### Task 2: Prober state machine (pure logic)

**Files:** Create `status-page/prober/src/state.js`, `status-page/prober/package.json`; Test `status-page/prober/test/state.test.js`.

**Interfaces:** Produces `evaluate(prev: ComponentState, result: CheckResult): ComponentState` where `CheckResult = { id, ok: boolean|null, blocked?: boolean, latencyMs, cause?: 'app'|'dns'|'tls' }` and `ComponentState = { status, consecutiveFails: number, since: ISO }`.

- [ ] **Step 1: Write failing tests** (`node --test`): one failed minute keeps `operational`; two consecutive fails give `major_outage`; a success resets `consecutiveFails` to 0; `blocked: true` gives `probe_blocked` and never increments fails; `cause: 'dns'` is preserved on the state; a slow-but-ok result over the degraded threshold gives `degraded`.
- [ ] **Step 2: Run** `cd status-page/prober && node --test`. Expected: FAIL.
- [ ] **Step 3: Implement** `evaluate` as a pure function; thresholds are named constants at the top of the file (`FAILS_TO_DOWN = 2`, `DEGRADED_MS = 4000`).
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** the prober files with `feat(status): prober state machine`.

### Task 3: Prober checks, config and Lambda handler

**Files:** Create `status-page/prober/src/{config,checks,handler}.js`; Test `status-page/prober/test/checks.test.js`.

**Interfaces:** Consumes `evaluate` (Task 2). Produces `runChecks(config, deps): Promise<CheckResult[]>` and `handler(event): Promise<void>`, which writes one DynamoDB item per component per minute (`pk=component id`, `sk=ISO minute`, `ok`, `latencyMs`, `status`, `ttl` = 120 days) and updates the current-state item.

- [ ] **Step 1: Inventory.** List the real public endpoints for each component (web `/health`, `/_probe` keys, sign-in page, portal login, AtlasGo API health route, Soketi, email, documents, Dyna). Write the confirmed list in `config.js`; components with no honest external check are omitted and noted in a comment. Ask the owner if an endpoint is unclear; do not guess a URL.
- [ ] **Step 2: Write failing tests** with injected fake `fetch`/`dns`/`tls` deps: 200 gives ok with latency; 5xx or timeout gives `ok:false, cause:'app'`; 403 or a Cloudflare challenge body gives `blocked:true`; DNS NXDOMAIN gives `ok:false, cause:'dns'`; a cert expiring in under 14 days gives `degraded` on `web` only; `/_probe` `{database:'fail'}` fails only the `database`-backed components.
- [ ] **Step 3: Implement** `runChecks` and `handler` (the secret is read from SSM at cold start, never logged).
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(status): prober checks and handler`.

### Task 4: Aggregator (uptime rules and publishing)

**Files:** Create `status-page/aggregator/src/{uptime,publish,handler}.js`; Test `status-page/aggregator/test/uptime.test.js`.

**Interfaces:** Produces `buildDays(minutes: Minute[], maintenances: Window[], now: Date): Day[]` (90 entries, Manila days) and `buildStatusJson(componentStates, days, latency): StatusJson`; `handler` runs every minute after the prober and writes `status.json` to the status bucket (`Cache-Control: max-age=30`), skipping the write (keeping the previous object) if reads fail.

- [ ] **Step 1: Write failing tests:** a fully-down day gives uptime proportional to down minutes; degraded minutes count as up but set `state:'degraded'`; maintenance minutes are excluded from numerator and denominator; a day with zero minutes is `nodata` with `uptime:null`; a check at 23:59 Manila vs 00:00 Manila lands on the right day; `uptime30/uptime90` ignore `nodata` days; `overall` is the worst component status, ignoring `probe_blocked`.
- [ ] **Step 2: Run** `cd status-page/aggregator && node --test`. Expected: FAIL.
- [ ] **Step 3: Implement** the three functions as pure code; I/O (DynamoDB read, S3 put) stays in `publish.js` and `handler.js`.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(status): uptime aggregator`.

### Task 5: Infrastructure (OpenTofu)

**Files:** Create `status-page/infra/{main,variables,outputs}.tf`.

**Interfaces:** Produces outputs `cloudfront_domain`, `acm_validation_records` (name/value for the Cloudflare DNS zone), `bucket_name`, `distribution_id`.

- [ ] **Step 1:** Define: private S3 bucket (separate from `crcmis-mis-storage`) with CloudFront OAC; CloudFront distribution with alias `status.bugsaymis.online`, default root `index.html`, SPA fallback to `index.html`, security headers; ACM cert in `us-east-1` with DNS validation; DynamoDB table (on-demand, TTL attribute `ttl`); two Lambdas (prober, aggregator) in `ap-northeast-1` on EventBridge `rate(1 minute)`; SSM parameter `/crcmis/status/probe-secret` (value set manually); least-privilege IAM; CloudWatch alarm on prober errors.
- [ ] **Step 2: Verify** `cd status-page/infra && tofu init -backend=false && tofu validate`. Expected: `Success! The configuration is valid.`
- [ ] **Step 3: Cost check.** Estimate monthly cost from the AWS pricing docs and report it to the owner before any `apply`.
- [ ] **Step 4: Commit** `feat(status): OpenTofu module`. `tofu apply` and the two Cloudflare DNS records happen only when the owner says so.

## Phase B: The page

### Task 6: Site shell and data layer

**Files:** Create `status-page/site/{package.json,vite.config.js,index.html}`, `src/{main.js,App.vue}`, `src/data/{load.js,merge.js}`; Test `status-page/site/tests/merge.test.js` (vitest).

**Interfaces:** Produces `loadAll(): Promise<{status, incidents, override}>`, `mergeFeed(status, incidents, override): ViewModel` with `ViewModel = { overall, stale: boolean, components, activeIncidents, pastIncidents, maintenances }`.

- [ ] **Step 1: Write failing tests:** `stale` true when `generatedAt` is older than 5 minutes; an unreachable `incidents.json` still renders status (incidents empty, flagged); an `override.json` becomes an active incident and raises `overall` to at least `partial_outage` when impact is major or critical; an active incident with a component raises that component's displayed status; resolved incidents older than 14 days go to the archive list.
- [ ] **Step 2: Run** `cd status-page/site && npx vitest run`. Expected: FAIL.
- [ ] **Step 3: Implement** `load.js` (fetch with `cache: 'no-store'`, 8 s timeout, re-poll every 60 s) and `merge.js` as pure functions.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(status-site): data layer`.

### Task 7: Premium UI

**Files:** Create `status-page/site/src/components/{StatusBanner,ComponentList,UptimeBar,LatencyChart,IncidentCard,MaintenanceList,StaleNotice}.vue`; Test `status-page/site/tests/render.test.js`.

**Interfaces:** Consumes `ViewModel` (Task 6).

- [ ] **Step 1: Invoke the `frontend-design` skill** and show the owner a mockup/first render in the browser; adjust to feedback before finishing.
- [ ] **Step 2: Write failing render tests:** `UptimeBar` renders 90 segments with `aria-label` containing date and uptime; every status has text as well as color; an incident body containing `<script>alert(1)</script>` is rendered as text (no element created); `StaleNotice` appears when `stale`.
- [ ] **Step 3: Implement** the components with the layout in the spec (banner, groups, 90-day bars with tooltips, 24h/7d/30d latency, active incident timeline, maintenance, past incidents, footer with link to the MIS and the Atom feed). Navy text, Atlas blue accent, light + dark.
- [ ] **Step 4: Run tests**, then build with `npx vite build` and check the page in the browser at 1280px and 390px, light and dark, with fixture JSON for: all up, partial outage, major outage, maintenance, stale, `nodata` days. Screenshots go to the owner.
- [ ] **Step 5: Commit** `feat(status-site): status page UI`.

### Task 8: Site deploy workflow

**Files:** Create `.github/workflows/status-site.yml`.

- [ ] **Step 1:** Workflow runs on pushes to `main` touching `status-page/site/**`: build, `aws s3 sync` to the status bucket, CloudFront invalidation of `/index.html`. Use the OIDC role pattern from `deploy.yml`.
- [ ] **Step 2: Verify** with `actionlint` if installed, otherwise `python3 -c "import yaml,sys; yaml.safe_load(open('.github/workflows/status-site.yml'))"`. Expected: no error.
- [ ] **Step 3: Commit** `ci(status): status site deploy workflow`. It does not run until the owner merges to `main`.

## Phase C: MIS admin

### Task 9: Tables and models

**Files:** Create `database/migrations/2026_11_23_120000_create_status_tables.php`, the four models under `app/Models/Status/`; Test `tests/Feature/Status/StatusModelsTest.php`.

**Interfaces:** Produces tables `status_components(id, slug unique, name, group, sort_order, active)`, `status_incidents(id, title, status, impact, auto, started_at, resolved_at, created_by)`, `status_incident_updates(id, incident_id, status, body, created_by, created_at)`, `status_maintenances(id, title, body, starts_at, ends_at, created_by)`, plus pivots `status_component_incident` and `status_component_maintenance`.

- [ ] **Step 1: Write failing tests:** an incident has many updates ordered by time; `resolved_at` null means active; pivots attach components.
- [ ] **Step 2: Run** (private test DB per the test-run recipe). Expected: FAIL.
- [ ] **Step 3: Implement** the migration (new tables only, with `down()`) and models; seed the ten component slugs in the migration or seeder.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** the migration, models and test by name.

### Task 10: Permissions, routes, controller

**Files:** Create `database/seeders/StatusPermissionSeeder.php`, `app/Http/Controllers/Admin/StatusAdminController.php`; Modify `routes/web.php`, the audit-log PHRASES map in `app/Http/Controllers/Reports/AuditLogController.php`; Test `tests/Feature/Status/StatusAdminTest.php`.

**Interfaces:** Produces named routes `admin.status.index`, `.incidents.store`, `.incidents.update`, `.incidents.updates.store`, `.maintenances.store`, `.maintenances.destroy` under `permission:status.manage` (`status.view` for index).

- [ ] **Step 1: Write failing tests:** a user without `status.manage` gets 403; posting an incident creates it plus a first update, writes an audit-log entry with a readable phrase, and calls `StatusPublisher::publish()` (mocked); resolving sets `resolved_at`; validation rejects an empty title and an unknown impact.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** The seeder follows `ErrorReportPermissionSeeder`; the controller stays thin and always returns `Inertia::render` or `back()->with('success', ...)`; add PHRASES entries for each new action code.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** by file name.

### Task 11: StatusPublisher

**Files:** Create `app/Services/Status/StatusPublisher.php`; Test `tests/Feature/Status/StatusPublisherTest.php`.

**Interfaces:** Produces `StatusPublisher::publish(): void`, building `incidents.json` per the contract and putting it to the status bucket (`config('services.status.bucket')`) via `Storage::build` with the status bucket's own config, then invalidating `/incidents.json` on CloudFront.

- [ ] **Step 1: Write failing tests:** output matches the `incidents.json` contract exactly (keys and enums); user-entered text is stored raw, and the page escapes it; only the last 90 days of resolved incidents are included; a failed S3 write logs and does not throw to the admin user (shows a warning flash instead).
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** with a disk that points at the status bucket (not `crcmis-mis-storage`) and an invalidation call via the AWS SDK already in the project.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** by file name.

### Task 12: Admin pages

**Files:** Create `resources/js/Pages/Admin/Status/{Index,IncidentForm,MaintenanceForm}.vue`; add a menu entry beside WatchTower, gated on `status.view`.

- [ ] **Step 1:** Index lists active incidents, upcoming maintenance, component list, and a "View public page" link. Forms use `useForm`; JSON/axios only, no multipart. Follow the project Tailwind input/button conventions and the pagination pattern.
- [ ] **Step 2: Verify** with `docker compose exec php bash -c "cd /var/www/html/bugsaymis && npm run build"` (or the `/build` skill), then check the pages at 390px with the UI preview recipe. Expected: build succeeds; no console errors.
- [ ] **Step 3: Commit** by file name.

### Task 13: Break-glass script

**Files:** Create `status-page/scripts/post-override.mjs`; Test `status-page/scripts/post-override.test.mjs`.

**Interfaces:** `node post-override.mjs --message "..." --impact major --components web,signin` writes `override.json`; `--clear` deletes it.

- [ ] **Step 1: Write failing tests** for argument validation (unknown impact, empty message rejected; message length cap 500) and for the JSON written (inject a fake S3 client).
- [ ] **Step 2: Run** `node --test`. Expected: FAIL.
- [ ] **Step 3: Implement**; the script prints the resulting public URL and a CloudFront invalidation reminder (or runs it).
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(status): break-glass override script`.

## Phase D: Polish and rollout

### Task 14: Atom feed and history archive

**Files:** Create `status-page/aggregator/src/feed.js`; Modify `status-page/site/src/App.vue` (history view); Test `status-page/aggregator/test/feed.test.js`.

- [ ] **Step 1: Write failing tests:** the feed is valid Atom (id, updated, entries for the latest 20 incidents); `<`/`&` in titles and bodies are escaped; empty incident list still yields a valid feed.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** `buildAtom(incidents): string`, written as `feed.xml` by the aggregator; the site's "view history" lists everything older than 14 days.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** by file name.

### Task 15: Redirect, links and announcement copy

**Files:** Modify `routes/web.php` (add `GET /status` redirect, route name `status.public`), the login page Vue file, `config/services.php`; Test `tests/Feature/Status/StatusRedirectTest.php`.

- [ ] **Step 1: Write failing tests:** `GET /status` returns a 302 to `config('services.status.public_url')`; the login page props include the status URL.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the redirect and a small "System status" link on the login page. Draft (do not send) a short staff announcement and a note for the AtlasGo repo owner to add the link.
- [ ] **Step 4: Run tests.** Expected: PASS.
- [ ] **Step 5: Commit** by file name.

## Rollout order (needs owner go-ahead at each step)

1. Owner confirms the subdomain (auto-renew on the registrar is left as is by owner's decision; expiry 2027-03-19), and asks Sir Lyle about the WAF skip rule.
2. `tofu apply`; owner adds the two Cloudflare DNS records; set the SSM probe secret and `STATUS_PROBE_SECRET` in prod SSM.
3. Deploy the MIS (Tasks 1, 9-12, 15), then the site; run the prober for 24 hours before announcing.
4. Announce to staff; add links in the login page and AtlasGo.

## Self-review

- Spec coverage: architecture (T2-5), components (T3), uptime rules (T4), UX (T6-7, 14), MIS admin and publishing (T9-12), break-glass (T13), redirect and links (T15), phasing and risks (rollout, T3 WAF case, T5 cost check). Email subscriptions and a second probe location are deferred by the spec.
- Types: `ViewModel`, `StatusJson`, `incidents.json` and component ids are defined once above and reused unchanged.
- Open point for the owner: the OpenTofu repo location is not known to me, so the module lives in `status-page/infra/` for now and can be imported there later.
