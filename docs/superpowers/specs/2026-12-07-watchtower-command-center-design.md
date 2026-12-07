# Atlas WatchTower Command Center — Design

Status: approved by Junlou 2026-12-07 (decisions below). Next step: implementation plan (superpowers:writing-plans). No code yet.

## Intent
WatchTower is the monitoring page of Atlas (`/atlas/watchtower`, permission `atlas.watchtower.view`). Today it is one long scroll of cards. The owner wants it to be a premium "command center": AWS cost analytics (which services, what they cost), estimated cost per module, who uses which modules, usage peak times, and a modern redesign. Why: understand where the AWS bill goes, see how the campus actually uses Atlas, and plan capacity, in one place instead of the AWS Console.

## Decisions (owner)
1. Look: Atlas Blue on light. No dark theme (the app has none). A dark/navy status header band is allowed within the light page.
2. Cost and per-user usage are Administrator-only by default through new permissions `atlas.watchtower.cost` and `atlas.watchtower.usage`. Existing `.view` and `.manage` keep their meaning.
3. Scope: all four phases, in order.
4. Currency: USD as billed. No peso conversion in v1.
5. Extra AWS cost must stay at about $1–3/month.

## Goals
- Cost tab: cost by AWS service, daily trend, month-to-date, forecast, month-over-month, top movers, budget burn.
- Estimated cost per Atlas module, clearly labelled "Estimated".
- Usage tab: top modules, top users, role mix, peak-time heatmap (hour × weekday) and 24-hour curve.
- Command tab: overall health, live users, today's spend, alerts, a "needs attention" feed.
- Existing cards (Active Users, Pulse, Infra, AtlasGo, MFA) regrouped and polished, none lost.
- 7/30/90-day range selector, CSV export, auto-refresh, usable at 390px.

## Non-goals
- No billed per-module cost (needs cost-allocation tags; out of scope).
- No dark theme, no peso conversion, no Athena/CUR pipeline.
- No resource-level or hourly Cost Explorer data (extra AWS charges).
- No change to tracing (X-Ray stays at 5% sampling); no new AWS services or ECS tasks.
- No student or parent per-user analytics in v1 (staff users only; see Privacy).

## Anti-goals (failure even if it works)
- Any synchronous AWS call in a page request path (the LaraOwl postmortem rule). AWS reads are cached; page views never call Cost Explorer.
- Estimated numbers presented as billed numbers.
- Monitoring that can break the app (all writes wrapped, failure silent, as the current middleware does).
- AI-template look: no gradient text, glass badges or blobs. Status colors only for real status.

## Constraints
- Stack conventions: Inertia + Vue 3 `<script setup>`, plain JS, Tailwind, Chart.js via `Utils/chartTheme.js` (BRAND `#0068D6`, `CHART_COLORS`, `STATUS`). Reuse `AppPageHeader`, `AppCard`, `AppTabs`, `WatchStatTile`, `WatchMeter`.
- Migrations additive only (blue-green rule). New tables, no drops.
- Permissions are seeded by a one-off migration (seeders do not run in prod), same pattern as `2026_07_01_140000_seed_atlas_watchtower_permissions.php`.
- Cost Explorer: ~24h data lag, $0.01 per API call, region `us-east-1` endpoint. Task role needs a new read-only policy `ce:GetCostAndUsage`, `ce:GetCostForecast` (added by the owner or by me with approval, not silently).
- Mobile-ready: verify at 390px. Dates and numbers via en-PH helpers; money shown as `$` USD.
- Shipping: dark first (feature flag off), verified, then enabled; deploy only when told.

## Facts found in the code that shape the design
- `AtlasRequestStatsMiddleware::terminate()` already upserts `atlas_request_stats` (route_name × hour_bucket: requests, errors, duration, query count and ms) synchronously and prunes to 7 days. It has no user or role dimension.
- `recordModuleVisit()` already resolves a route to a module with `AtlasModuleResolver` and `config/atlas-modules.php` (route-name prefix, longest wins) but only keeps a 10-item Redis list per user for 24h.
- `AtlasWatchTowerInfraService` already reads CloudWatch (ALB, ECS, RDS) with caching; its `rescue()` pattern makes AWS failure non-fatal. Cost service follows the same shape.
- `AtlasWatchTowerController::index()` passes everything in one Inertia render; the page is `Pages/Atlas/WatchTower.vue` (446 lines) with `overview` and `mfa` tabs.
- Production Redis exists; the worker service runs cron and queue and is where rollups run.
- November 2026 bill by service (for scale): ECS 143, RDS 82, EC2-Other 67, EC2 57, ElastiCache 36, CloudWatch 26, ALB 21, VPC 21, Rekognition 12, S3 7 (USD).

## Approaches considered
**A. (Chosen) Extend the existing stack.** Redis counters from the middleware, hourly rollup into one MySQL table, Cost Explorer read by a cached service with a daily snapshot table, new Vue shell with tabs. Cheapest, matches the LaraOwl lesson, fits current conventions.
**B. Pulse custom cards for usage.** Pulse already stores user/request aggregates, but only in fixed periods, loses per-module/role detail, trims aggressively, and cannot hold 13 months. Rejected for the usage data; Pulse stays for exceptions, queues and slow queries.
**C. CUR + Athena for cost.** Gives resource-level cost and true allocation but adds an S3/Glue/Athena pipeline, setup effort and recurring cost. Rejected as over-scope for $1–3/month; revisit if tag-based billed per-module cost is wanted.

## Design

### Phase 1 — Usage telemetry
- In `terminate()`, replace nothing existing. Add, after the module is resolved, a Redis `HINCRBY` on key `atlas:usage:{Y-m-d-H}` with field `{module_key}|{user_id}|{role_id}` for requests, plus fields for total ms and DB ms. Counters expire after 3 days. All inside the existing try/catch; Redis failure is ignored.
- New table `atlas_usage_hourly`: `hour_bucket` datetime, `module_key` varchar, `user_id` unsigned bigint null, `role_name` varchar, `requests`, `error_count`, `total_ms`, `db_ms`; unique key (hour_bucket, module_key, user_id); index on `hour_bucket` and `module_key`. A scheduled hourly job `atlas:usage-rollup` (worker, `routes/console.php`) reads the previous completed hour's Redis hash into the table with idempotent upsert, then deletes the key. Trim rows older than 13 months in the same job.
- GET page loads and API calls both count; polling endpoints (active-users, watchtower itself, heartbeats) are excluded so the numbers reflect real usage. Staff users only in v1: rows are written only for users whose account is an employee (`User::employees()` scope); Parent/Student requests are counted into a `user_id = null` "Students & parents" bucket.
- Existing `atlas_request_stats` and the 7-day behavior stay untouched.

### Phase 2 — AWS cost engine
- `App\Services\Atlas\AtlasWatchTowerCostService`: Cost Explorer client (us-east-1) using the task role. Methods: `byService(range)`, `dailyTrend(range)`, `monthToDate()`, `forecast()`, `monthOverMonth()`, `topMovers()`. Every method reads from cache (TTL 6h) and falls back to the last stored snapshot if AWS fails or the role lacks permission, with a visible "data as of …" stamp.
- New table `atlas_cost_daily`: `usage_date`, `service`, `amount` decimal(12,4), `unit` default USD; unique (usage_date, service). Command `atlas:cost-sync` runs once daily (worker) fetching the last 14 days (to absorb late adjustments) and upserting. About 5 CE calls per run, about $1.50/month. The page reads this table; it makes no AWS call.
- Forecast and month-over-month are computed from the table; AWS `GetCostForecast` is called at most once a day and cached.
- Budget burn: a `watchtower.monthly_budget_usd` value in the existing settings mechanism (owner sets it; unset hides the gauge).
- Anomaly flag: a service whose 3-day average is more than 40% and $2 above its prior 14-day average. Pure computation on the table.

### Estimated cost per module (Cost tab)
Transparent allocation, shown with a method popover:
- **Direct costs** (assigned entirely to a module when attributable): Rekognition → Online Time Punch, Transcribe → Meetings, Bedrock → Dyna / Software Requests, S3 → split by key prefix share where determinable, otherwise shared.
- **Shared compute** (ECS, EC2, ALB, ElastiCache, VPC, CloudWatch, Secrets): split by each module's share of request time (`total_ms`) in the period.
- **Database** (RDS): split by each module's share of DB time (`db_ms`).
- Every figure is marked "Estimated". Shares come from `atlas_usage_hourly`, so Phase 2's module split needs Phase 1 data to accumulate; until then the tab shows service-level cost only with a "collecting usage data" note.

### Phase 3 — Command-center UI
- `WatchTower.vue` becomes a shell: header band (health state, live users, today's spend, open alerts, "last updated", range selector, refresh) over `AppTabs`: Command, Cost, Usage, Infrastructure, Application, Security & Fleet (MFA and AtlasGo). Each tab is its own component under `Components/Atlas/Watchtower/` so the page stays small; existing cards move into Infrastructure, Application, Security & Fleet unchanged in behavior.
- Command tab: health tiles, spend sparkline and forecast, live users strip, "Needs attention" feed (failed jobs, exceptions, p99, MFA gap, cost anomaly, budget burn).
- Cost tab: service donut/bars, daily stacked trend, MoM table, top movers, estimated per-module table with sort, CSV export.
- Usage tab: top modules bar, top users table (permission-gated), role mix, hour × weekday heatmap (CSS grid, Atlas Blue scale, not rainbow), 24-hour curve, "busiest hour" callout.
- Loading: first render passes only the Command summary; other tabs fetch lazily by JSON endpoints (`/atlas/watchtower/cost`, `/usage`) with skeletons, avoiding the multi-MB Inertia HTML problem.
- Permissions: Cost tab needs `atlas.watchtower.cost`; user tables and the Usage tab need `atlas.watchtower.usage`; tabs the viewer cannot see are not rendered and their endpoints return 403.

### Phase 4 — Insights and alerts
- Rule-based plain-language callouts computed server-side (e.g. "Peak is Mon 08:00–10:00 PHT", "Rekognition up 40% vs prior 14 days"). No LLM.
- Optional CloudWatch alarm or in-app banner when spend passes the budget threshold; at most 1–2 alarms ($0.10/month each), only if the owner confirms.
- CSV export per tab; PDF is deferred unless the owner asks.

### Privacy
Per-user usage shows only module, counts and times — never request contents or URLs. Visible only to holders of `atlas.watchtower.usage`. Student/parent traffic is aggregated, never listed per person. Access to the Usage and Cost tabs is itself audit-logged.

## Testing
PHPUnit with `Queue::fake`, private scratch DB, one phpunit run at a time: rollup idempotency (run twice → same rows), exclusion of polling routes, cost service fallback when AWS errors, allocation math sums to the total (shares add to 100%), permission 403s, anomaly rule. Browser check at desktop and 390px with real seeded data, console clean.

## Rollout
Four reviewable phases, each its own commit set on the work branch. Feature flag `watchtower.command_center` (default off) gates the new UI so Phase 1–2 collection can run in prod for days before anyone sees the page; the old page remains the fallback until the flag is on. IAM change for Cost Explorer is a separate, explicitly approved step. Deploy and merge to main only when the owner says so.

## Left to the builder
Exact heatmap and chart component choices, endpoint naming, skeleton styling, the module-to-direct-cost mapping table beyond the four listed, and ordering of cards inside each tab.

## Open items needing owner input later (not blocking the plan)
- Monthly budget value in USD for the burn gauge.
- Whether to add cost-threshold CloudWatch alarms in Phase 4.
- Who besides Administrator should get `.cost` and `.usage`.

## Builder check (self-review, no subagent spawned)
Reading as an implementer: the only ambiguities were Redis key shape, retention, and the staff-only rule — each is now specified above. Calls I made that the owner may check: 13-month retention, 6h cache TTL, 40%/$2 anomaly rule, lazy-loaded tab data, students/parents aggregated rather than listed, polling routes excluded, flag name `watchtower.command_center`.
