# Atlas WatchTower Command Center Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn `/atlas/watchtower` into a command center with AWS cost analytics, estimated per-module cost, per-user/module usage, and peak-time analysis, in a tabbed Atlas Blue UI.

**Architecture:** The middleware writes usage counters to a Redis buffer; an hourly job rolls them into `atlas_usage_hourly`. A daily job copies Cost Explorer into `atlas_cost_daily`. Pure-PHP analytics services read only those tables, and lazy JSON endpoints feed new Vue tab components. A feature flag keeps the old page until enabled.

**Tech Stack:** Laravel 12 / PHP 8.4, aws-sdk-php (`Aws\CostExplorer\CostExplorerClient`), Redis (phpredis), MySQL, Vue 3 `<script setup>` + Inertia 2, Tailwind, Chart.js via `Utils/chartTheme.js`, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-07-watchtower-command-center-design.md`

## Global Constraints

- Migrations additive only (new tables); each has a `down()`; name `YYYY_MM_DD_HHMMSS_description.php`.
- No AWS call in a page-request path. Cost Explorer is called only by `atlas:cost-sync` (and `GetCostForecast` at most once a day inside it).
- Monitoring writes never break the app: wrap in try/catch, swallow silently (as `AtlasRequestStatsMiddleware` does).
- Estimated cost is always labelled "Estimated"; never shown as billed. Currency: USD, `$` prefix, `toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})`.
- Atlas Blue on light only: `BRAND #0068D6`, `CHART_COLORS`, `STATUS` from `resources/js/Utils/chartTheme.js`; status colors only for real status; no gradient text/glass/blobs.
- Plain JS only; Vue `<script setup>`; reuse `AppPageHeader`, `AppCard`, `AppTabs`, `AppBadge`, `WatchStatTile`, `WatchMeter`, `PageSkeleton`.
- New permissions `atlas.watchtower.cost`, `atlas.watchtower.usage`: Administrator only by default, seeded by migration (seeders do not run in prod).
- Usage rows per staff user only (`User::isEmployeeAccount()`); students/parents aggregate into `user_id = null`. Polling routes excluded.
- Retention: usage 13 months. Cost cache TTL 6h. Anomaly: 3-day avg > 40% and > $2 above prior 14-day avg.
- Feature flag: `SystemSetting` key `watchtower.command_center` (default off). Budget: `SystemSetting` key `watchtower.monthly_budget_usd` (unset hides gauge).
- Verify every new UI at 390px width. One phpunit run at a time, private scratch DB, quiet run recipe per memory `feedback_test_run_recipe`. Stage files by name; no `git add -A`. No push/deploy/IAM change without the owner's explicit word.
- Application timezone (Asia/Manila) is used for all hour buckets and heatmap labels; Cost Explorer dates are UTC and are stored as given.

## Review Focus

- Fresh install / empty tables: every tab shows an empty state ("Collecting data…"), never `NaN`, blank charts or a 500. (Tasks 5, 6, 7, 9–11)
- Allocation when a module has `total_ms = 0` or total across modules is 0: no division by zero; shares still sum to 100% or the table is hidden. (Task 6)
- Cost Explorer denies access or errors: page shows the last snapshot with "data as of …" and a warning, not a failure. (Task 4)
- Usage rows for a deleted user or a null user: tables render "Former user" / "Students & parents", not a crash. (Tasks 7, 11)
- Peak-hour heatmap respects Asia/Manila even though a server/cache may run in UTC; a range with under one full week still renders. (Tasks 3, 7)

---

## PHASE 1 — Usage telemetry

### Task 1: Permissions, flag, and gate helpers

**Files:**
- Create: `database/migrations/2026_12_08_100000_seed_watchtower_cost_usage_permissions.php`
- Create: `app/Services/Atlas/WatchTowerAccess.php`
- Test: `tests/Feature/Atlas/WatchTowerAccessTest.php`

**Interfaces:**
- Produces: `WatchTowerAccess::commandCenterEnabled(): bool` (reads `SystemSetting` `watchtower.command_center`, default false); `WatchTowerAccess::canViewCost(User): bool`; `canViewUsage(User): bool` (permission check via `hasPermission`, Administrator bypass via `isSuperAdmin`); `WatchTowerAccess::budgetUsd(): ?float`.

- [ ] **Step 1: Write failing tests** — `test_flag_defaults_off`, `test_flag_on_when_setting_true`, `test_cost_requires_permission`, `test_administrator_bypasses`, `test_budget_null_when_unset`. Assert `WatchTowerAccess::commandCenterEnabled() === false` on a fresh DB.
- [ ] **Step 2: Run** `php artisan test --filter=WatchTowerAccessTest` (in container, per CLAUDE.md recipe) — expect FAIL (class missing).
- [ ] **Step 3: Implement** the migration (copy `upsertPermission`/`assignToRole` helpers from `2026_07_01_140000_seed_atlas_watchtower_permissions.php`; assign both new permissions to `Administrator` only; `down()` deletes pivots then permissions) and `WatchTowerAccess` as a small final class using `SystemSetting::find($key)?->value`.
- [ ] **Step 4: Run** the test and the migration in dev: `php artisan migrate --path=database/migrations/2026_12_08_100000_seed_watchtower_cost_usage_permissions.php` — expect PASS / "DONE".
- [ ] **Step 5: Commit** — `git add` the three files; `feat(watchtower): cost and usage permissions, command-center flag`.

### Task 2: Usage buffer and recorder

**Files:**
- Create: `app/Services/Atlas/Usage/UsageBuffer.php` (interface), `RedisUsageBuffer.php`, `ArrayUsageBuffer.php`, `AtlasUsageRecorder.php`
- Modify: `app/Providers/AppServiceProvider.php` (bind `UsageBuffer` → Redis impl; Array impl when `app()->runningUnitTests()` or `config('atlas.usage_buffer') === 'array'`), `app/Http/Middleware/AtlasRequestStatsMiddleware.php` (call recorder from `terminate()`)
- Test: `tests/Unit/Atlas/AtlasUsageRecorderTest.php`

**Interfaces:**
- Produces: `UsageBuffer::increment(string $hourKey, string $field, int $by = 1): void`; `UsageBuffer::drain(string $hourKey): array<string,int>` (returns and deletes the hash); `UsageBuffer::hourKeys(): array<string>` (all pending hour keys). `AtlasUsageRecorder::record(Request $request, Response $response, int $durationMs, int $queryMs): void`.
- Redis key `atlas:usage:{Y-m-d-H}` (app tz), TTL 3 days. Field format `{module_key}|{user_id or 0}|{role_name}|{metric}` with metrics `req`, `err`, `ms`, `dbms`.

- [ ] **Step 1: Write failing tests** with `ArrayUsageBuffer`: `test_records_staff_user_by_id` (employee user → field uses user id), `test_student_goes_to_user_zero`, `test_skips_polling_routes` (`atlas.watchtower.active-users`, `atlas.watchtower.atlasgo-users`, `atlas.watchtower.users.activity`, any route under the existing heartbeat), `test_skips_unresolved_route_and_guest`, `test_counts_error_for_5xx`, `test_swallows_buffer_exception` (buffer that throws → no exception).
- [ ] **Step 2: Run** `--filter=AtlasUsageRecorderTest` — expect FAIL.
- [ ] **Step 3: Implement** recorder using `AtlasModuleResolver::resolve($routeName)` and `User::isEmployeeAccount()`; role name = the user's first role name (`Student`/`Parent` for aggregate). Count both GET and non-GET requests; exclude the polling route list held in `config/atlas-modules.php` key `usage_excluded_routes` (add it). Redis impl uses `HINCRBY` + `EXPIRE` in a pipeline.
- [ ] **Step 4: Hook** `AtlasUsageRecorder::record(...)` at the end of `terminate()`, inside its own try/catch, after the existing `atlas_request_stats` upsert; do not alter existing behavior. Run the existing `AtlasModuleResolverTest` plus the new test — expect PASS.
- [ ] **Step 5: Commit** the files by name; `feat(watchtower): per-user module usage buffer`.

### Task 3: `atlas_usage_hourly` table and hourly rollup

**Files:**
- Create: `database/migrations/2026_12_08_110000_create_atlas_usage_hourly_table.php`, `app/Models/Atlas/AtlasUsageHourly.php`, `app/Console/Commands/AtlasUsageRollup.php`
- Modify: `routes/console.php` (`Schedule::command('atlas:usage-rollup')->hourlyAt(5)->withoutOverlapping();`)
- Test: `tests/Feature/Atlas/AtlasUsageRollupTest.php`

**Interfaces:**
- Consumes: `UsageBuffer::hourKeys()/drain()` from Task 2.
- Produces: table columns `hour_bucket datetime`, `module_key varchar(100)`, `user_id bigint unsigned null`, `role_name varchar(100)`, `requests`, `error_count`, `total_ms`, `db_ms` (unsigned ints/bigints); unique `(hour_bucket, module_key, user_id, role_name)`; indexes on `hour_bucket`, `module_key`. Note: MySQL unique indexes allow duplicate NULL, so the rollup writes `user_id = null` rows with an explicit upsert-by-select, not by unique key. Command `atlas:usage-rollup` drains only completed hours (not the current hour) and trims rows older than 13 months.

- [ ] **Step 1: Write failing tests**: `test_rollup_writes_completed_hour_only`, `test_rollup_idempotent_when_buffer_replayed` (drain, re-add same data, run again → counts add exactly once per drain, never doubled from the same drain), `test_null_user_row_accumulates_not_duplicates`, `test_trims_rows_older_than_13_months`, `test_current_hour_left_in_buffer`.
- [ ] **Step 2: Run** `--filter=AtlasUsageRollupTest` — expect FAIL.
- [ ] **Step 3: Implement** migration, model, and command. A drained hour is written inside a DB transaction; on failure the hash is re-incremented so nothing is lost.
- [ ] **Step 4: Run** tests and `php artisan migrate --path=...` in dev; run `php artisan atlas:usage-rollup` once — expect "0 hours rolled up" with no error.
- [ ] **Step 5: Commit**; `feat(watchtower): hourly usage rollup table and job`.

---

## PHASE 2 — AWS cost engine

### Task 4: Cost sync (Cost Explorer → `atlas_cost_daily`)

**Files:**
- Create: `database/migrations/2026_12_08_120000_create_atlas_cost_daily_table.php`, `app/Models/Atlas/AtlasCostDaily.php`, `app/Services/Atlas/AtlasWatchTowerCostSyncService.php`, `app/Console/Commands/AtlasCostSync.php`
- Modify: `routes/console.php` (`Schedule::command('atlas:cost-sync')->dailyAt('03:30')->withoutOverlapping();`)
- Test: `tests/Feature/Atlas/AtlasCostSyncTest.php`

**Interfaces:**
- Produces: table `atlas_cost_daily(usage_date date, service varchar(150), amount decimal(12,4), unit varchar(8) default 'USD', fetched_at timestamp)`, unique `(usage_date, service)`. `AtlasWatchTowerCostSyncService::__construct(?CostExplorerClient $client = null)`; `sync(int $days = 14): array{rows:int, ok:bool, error:?string}`; `fetchedAt(): ?Carbon` (max `fetched_at`). Client config: region `us-east-1`, 5s HTTP timeout. Also stores the AWS forecast for the month-end in `Cache::forever('atlas.cost.forecast')` with its date.

- [ ] **Step 1: Write failing tests** with a fake client injected: `test_sync_upserts_rows_by_day_and_service`, `test_sync_twice_does_not_duplicate`, `test_sync_overwrites_changed_amount` (late adjustment), `test_sync_failure_keeps_existing_rows_and_returns_error` (client throws → `ok=false`, rows intact), `test_command_exits_zero_on_aws_error` (never fail the scheduler).
- [ ] **Step 2: Run** `--filter=AtlasCostSyncTest` — expect FAIL.
- [ ] **Step 3: Implement** one `GetCostAndUsage` call (DAILY, `UnblendedCost`, group by SERVICE, last N days) and one `GetCostForecast` call (end of month, MONTHLY, `UNBLENDED_COST`); skip zero-amount rows below `$0.0001`.
- [ ] **Step 4: Run** tests — expect PASS. Do not run against real AWS yet (needs Task 14's IAM).
- [ ] **Step 5: Commit**; `feat(watchtower): daily Cost Explorer sync`.

### Task 5: Cost analytics service

**Files:**
- Create: `app/Services/Atlas/AtlasWatchTowerCostAnalytics.php`
- Test: `tests/Unit/Atlas/AtlasWatchTowerCostAnalyticsTest.php`

**Interfaces:**
- Consumes: `AtlasCostDaily` table (Task 4), `WatchTowerAccess::budgetUsd()`.
- Produces (all read from DB, cached 6h with `Cache::remember`, keyed by range): `summary(int $days): array` with keys `monthToDate`, `forecast` (AWS value or linear projection with `source: 'aws'|'projected'`), `lastMonth`, `monthOverMonthPct` (null when last month = 0), `budget` (`{limit, burnPct}` or null), `asOf` (nullable ISO string), `hasData` (bool); `byService(int $days): array<{service, amount, sharePct}>` sorted desc with services under 1% folded into "Other"; `dailyTrend(int $days): array<{date, total, services: array<string,float>}>`; `topMovers(): array<{service, current, previous, deltaUsd, deltaPct}>` (current 7d vs previous 7d, top 5 by absolute delta); `anomalies(): array<{service, avg3d, avg14d, deltaUsd, deltaPct}>` using the Global Constraints rule.

- [ ] **Step 1: Write failing tests** seeding rows: `test_empty_table_returns_hasData_false`, `test_month_to_date_sums_current_month`, `test_projection_when_no_aws_forecast`, `test_mom_null_when_last_month_zero`, `test_by_service_folds_under_one_percent_into_other_and_sums_to_total`, `test_anomaly_flags_service_over_40pct_and_2usd`, `test_anomaly_ignores_small_dollar_change` (e.g. +300% but +$0.50 → not flagged), `test_budget_burn_pct`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** the six methods above.
- [ ] **Step 4: Run** — expect PASS.
- [ ] **Step 5: Commit**; `feat(watchtower): cost analytics service`.

### Task 6: Estimated per-module cost allocation

**Files:**
- Create: `app/Services/Atlas/AtlasWatchTowerCostAllocator.php`, `config/watchtower-cost.php`
- Test: `tests/Unit/Atlas/AtlasWatchTowerCostAllocatorTest.php`

**Interfaces:**
- Consumes: `AtlasCostDaily`, `AtlasUsageHourly`.
- Produces: `allocate(int $days): array{ready: bool, rows: array<{module_key, module_name, direct, shared, database, total, sharePct}>, unallocated: float, method: array}`. `config/watchtower-cost.php` holds `direct` map: service name → module_key (`Amazon Rekognition` → time-punch module key, `Amazon Transcribe` → meetings, `Amazon Bedrock` and names starting `OpenAI GPT` → dyna), `database_services` (`Amazon Relational Database Service`), `ignored_prefix` for non-compute lines folded into shared. Look up the real module keys in `config/atlas-modules.php` before filling the map. Shared compute split by `total_ms` share, database by `db_ms` share, direct by assignment.

- [ ] **Step 1: Write failing tests**: `test_not_ready_when_no_usage_rows` (`ready=false`), `test_shares_sum_to_total_cost` (sum of `total` + `unallocated` equals the period's total within $0.01), `test_direct_service_goes_only_to_its_module`, `test_zero_total_ms_no_division_error` (all modules 0 ms → ready=false, no exception), `test_database_split_uses_db_ms`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** `allocate()`; return `method` as a small array of plain-language rule strings for the UI popover.
- [ ] **Step 4: Run** — expect PASS.
- [ ] **Step 5: Commit**; `feat(watchtower): estimated per-module cost allocation`.

---

## PHASE 3 — Usage analytics, endpoints, and UI

### Task 7: Usage analytics service

**Files:**
- Create: `app/Services/Atlas/AtlasWatchTowerUsageAnalytics.php`
- Test: `tests/Unit/Atlas/AtlasWatchTowerUsageAnalyticsTest.php`

**Interfaces:**
- Consumes: `AtlasUsageHourly`, `User`.
- Produces (cached 5 min per range): `topModules(int $days, int $limit = 10): array<{module_key, module_name, requests, users, avgMs, errorPct}>`; `topUsers(int $days, int $limit = 15): array<{user_id, name, role, requests, modules, lastSeen}>` (null user → name "Students & parents"; missing user → "Former user"); `roleMix(int $days): array<{role, requests, sharePct}>`; `heatmap(int $days): array{cells: array<7×24 ints>, max: int, weekdays: string[]}` (Mon–Sun × 00–23, Asia/Manila); `hourlyCurve(int $days): array<24 ints>`; `busiest(int $days): ?array{weekday: string, startHour: int, endHour: int, requests: int}` (best 2-hour window); `hasData(): bool`. Module names come from `AtlasModuleResolver`/`config('atlas-modules.modules')` by key, falling back to `Str::headline(key)`.

- [ ] **Step 1: Write failing tests**: `test_empty_returns_no_data`, `test_top_modules_ranks_by_requests`, `test_null_and_deleted_user_labels`, `test_heatmap_buckets_in_manila_time` (row at 2026-12-07 01:00 UTC → Monday 09:00 cell), `test_heatmap_single_week_range_ok`, `test_busiest_two_hour_window`, `test_role_mix_sums_to_100`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** with grouped SQL on `hour_bucket` (stored in app tz, so no conversion needed — assert this in the test with an explicit hour).
- [ ] **Step 4: Run** — expect PASS.
- [ ] **Step 5: Commit**; `feat(watchtower): usage analytics service`.

### Task 8: Controller endpoints, routes, gating, audit

**Files:**
- Modify: `app/Http/Controllers/Atlas/AtlasWatchTowerController.php` (inject new services; add `command()`, `cost()`, `usage()`, `exportCost()`, `exportUsage()`; `index()` passes `commandCenter` flag, `can: {cost, usage}`, `budgetConfigured`), `routes/web.php` (inside the existing `atlas.watchtower.` group)
- Test: `tests/Feature/Atlas/WatchTowerCommandCenterTest.php`

**Interfaces:**
- Produces routes (all under `permission:atlas.watchtower.view`): `GET atlas/watchtower/command` → `atlas.watchtower.command` (JSON: health, summary spend, alerts feed); `GET atlas/watchtower/cost?days=` → `.cost` (needs cost permission, else 403; JSON `{summary, byService, trend, movers, anomalies, modules}`); `GET atlas/watchtower/usage?days=` → `.usage` (needs usage permission; JSON `{topModules, topUsers, roleMix, heatmap, hourly, busiest}`); `GET .../cost/export` and `.../usage/export` (CSV via `streamDownload`). `days` validated `in:7,30,90`, default 30. Opening cost or usage logs `AuditLogger::log(['action' => 'view', 'description' => 'WatchTower cost tab'|'… usage tab'])` at most once per user per hour (`Cache::add`).
- `index()` Inertia prop `commandCenter` = `WatchTowerAccess::commandCenterEnabled()`.

- [ ] **Step 1: Write failing tests**: `test_cost_endpoint_403_without_permission`, `test_usage_endpoint_403_without_permission`, `test_administrator_gets_cost_json_with_keys`, `test_days_validation_rejects_14`, `test_audit_logged_once_per_hour`, `test_index_passes_flag_off_by_default`, `test_csv_export_has_header_row`, `test_non_view_user_403_everywhere`. Reuse `viewer()` pattern from `WatchTowerMfaCoverageTest`.
- [ ] **Step 2: Run** `--filter=WatchTowerCommandCenterTest` — expect FAIL.
- [ ] **Step 3: Implement** controller methods; thin — delegate to Tasks 5–7 services.
- [ ] **Step 4: Run** the new test plus `WatchTowerMfaCoverageTest` and `AtlasWatchTowerAtlasGoUsersTest` (regression) — expect PASS.
- [ ] **Step 5: Commit**; `feat(watchtower): command center endpoints with permission gating`.

### Task 9: UI shell, header band, Command tab

**Files:**
- Modify: `resources/js/Pages/Atlas/WatchTower.vue` (becomes the shell; old content kept behind `v-if="!commandCenter"` until Task 12 moves it)
- Create: `resources/js/Components/Atlas/Watchtower/WatchHeaderBand.vue`, `RangeSelector.vue`, `CommandTab.vue`, `AttentionFeed.vue`, `useWatchData.js` (composable that RETURNS refs; lazy fetch with axios, loading/error state, 60s auto-refresh paused when tab hidden)
- Test: manual browser check (see Step 4)

**Interfaces:**
- Consumes: routes from Task 8 via `route('atlas.watchtower.command')` etc.
- Produces: `useWatchData(routeName, params)` → `{ data, loading, error, refresh }`; `<RangeSelector v-model="days">` with 7/30/90; tabs from `AppTabs`: `command`, `cost`, `usage`, `infra`, `app`, `security`; tabs the viewer lacks (`can.cost`, `can.usage`) are not rendered.

- [ ] **Step 1: Build** the header band (navy band, health pill with real status color, live users, today's spend, alert count, "updated Ns ago", refresh button) and Command tab (health tiles via `WatchStatTile`, spend sparkline, live-users strip reusing `ActiveUsersCard` compact, attention feed).
- [ ] **Step 2: Empty states**: spend tile shows "Collecting data" when `hasData=false`.
- [ ] **Step 3: Run** `npm run build` via the `build` skill — expect success.
- [ ] **Step 4: Verify** in a browser with the flag on (`SystemSetting watchtower.command_center = true` in dev) at 1440px and 390px; console clean; screenshot both. Use the dev verification workflow (no forged sessions; Vite preview with stub layout per `reference_ui_preview_without_login`).
- [ ] **Step 5: Commit** by name; `feat(watchtower): command center shell and Command tab`.

### Task 10: Cost tab

**Files:**
- Create: `resources/js/Components/Atlas/Watchtower/CostTab.vue`, `ServiceBreakdown.vue`, `ModuleCostTable.vue`, `MethodPopover.vue`

**Interfaces:**
- Consumes: `GET atlas.watchtower.cost` JSON (Task 8).

- [ ] **Step 1: Build** stat row (month-to-date, forecast with `source` chip "AWS forecast"/"Projected", MoM %, budget `WatchMeter` when set), service horizontal bars (`CHART_COLORS`, remainder `OTHER`), stacked daily trend (Chart.js `Bar`), top movers and anomaly callouts (real status colors only), per-module table with an "Estimated" badge and `MethodPopover`, CSV export button, "data as of" stamp with a warning when stale over 36h.
- [ ] **Step 2: Handle** `hasData=false` and `ready=false` empty states with the exact copy "Collecting data — first sync runs daily at 03:30" and "Module estimates appear after a few days of usage".
- [ ] **Step 3: Build and verify** in browser at 1440px and 390px with seeded dev rows (insert via tinker `DB::table`), console clean; screenshot.
- [ ] **Step 4: Commit**; `feat(watchtower): Cost tab`.

### Task 11: Usage tab

**Files:**
- Create: `resources/js/Components/Atlas/Watchtower/UsageTab.vue`, `PeakHeatmap.vue`, `TopUsersTable.vue`

**Interfaces:**
- Consumes: `GET atlas.watchtower.usage` JSON (Task 8).

- [ ] **Step 1: Build** busiest-hour callout, top modules bars, role mix, 24-hour curve (`Line`), heatmap (CSS grid 7×24, single-hue Atlas Blue scale from `withAlpha(BRAND, …)`, tooltip with count, horizontally scrollable at 390px), top users table (sortable; "Students & parents" and "Former user" rows), CSV export.
- [ ] **Step 2: Empty and single-week states**; table hidden without `can.usage` (never rendered, not just hidden by CSS).
- [ ] **Step 3: Build and verify** at 1440px and 390px with seeded rows; screenshot.
- [ ] **Step 4: Commit**; `feat(watchtower): Usage tab with peak-time heatmap`.

### Task 12: Regroup existing cards into Infrastructure, Application, Security & Fleet tabs

**Files:**
- Modify: `resources/js/Pages/Atlas/WatchTower.vue`
- Create: `resources/js/Components/Atlas/Watchtower/InfraTab.vue`, `AppHealthTab.vue`, `SecurityFleetTab.vue` (move markup from the current Overview and MFA tabs; no behavior change)

- [ ] **Step 1: Move** existing cards: Infra (ALB/ECS/RDS/X-Ray) → InfraTab; Exceptions, Queue Throughput, Slow Requests, Slow Queries → AppHealthTab; `WatchtowerMfaTab`, `CoverageCard`, `AtlasGoUsersCard` → SecurityFleetTab. Keep `ActiveUsersCard` on the Command tab. Remove the old Overview once all cards render in new tabs; keep `v-if` fallback for flag off.
- [ ] **Step 2: Run** `AtlasWatchTowerAtlasGoUsersTest`, `WatchTowerMfaCoverageTest` — expect PASS (props unchanged).
- [ ] **Step 3: Build and verify** every card still loads at 1440px and 390px with the flag on and off; console clean.
- [ ] **Step 4: Commit**; `refactor(watchtower): regroup existing cards into command-center tabs`.

---

## PHASE 4 — Insights and alerts

### Task 13: Rule-based insights and the attention feed

**Files:**
- Create: `app/Services/Atlas/AtlasWatchTowerInsights.php`
- Modify: `app/Http/Controllers/Atlas/AtlasWatchTowerController.php` (`command()` returns `insights` and `attention`)
- Test: `tests/Unit/Atlas/AtlasWatchTowerInsightsTest.php`

**Interfaces:**
- Consumes: Tasks 5 and 7 analytics, `Pulse` exception/failed-job counts already shown on the page, `MfaCoverageService`.
- Produces: `insights(): array<{id, tone: 'info'|'warning'|'danger', title, detail}>` with rules: busiest window ("Peak is Mon 08:00–10:00"), cost anomaly per flagged service ("Rekognition up 40% vs prior 14 days"), budget over 80% / 100%, month-end forecast above budget, MFA un-enrolled count. `attention(): array` merges insights with failed jobs and exceptions counts, ordered danger → warning → info, max 8.

- [ ] **Step 1: Write failing tests**: `test_no_insights_when_no_data_returns_empty_not_error`, `test_peak_insight_text`, `test_budget_80_and_100_thresholds`, `test_anomaly_insight_per_service`, `test_attention_ordered_by_tone_and_capped_at_8`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** the service; plain strings only, no LLM.
- [ ] **Step 4: Run** the new test and `WatchTowerCommandCenterTest` — expect PASS; wire `AttentionFeed.vue` to render `attention`.
- [ ] **Step 5: Commit**; `feat(watchtower): insights and needs-attention feed`.

---

## ROLLOUT

### Task 14: Verification, IAM step, and staged enable (owner-gated)

- [ ] **Step 1: Full local verification** — run each new test file one at a time, then `tests/Feature/Atlas` and `tests/Unit/Atlas`; run `php -l` on changed PHP (lint skill); `npm run build` clean. Expect all PASS.
- [ ] **Step 2: Present** a diff summary and screenshots (desktop and 390px) to the owner. Stop for approval before any push.
- [ ] **Step 3: IAM (needs owner's explicit word):** show the exact inline policy `AtlasWatchTowerCostReadAccess` (`ce:GetCostAndUsage`, `ce:GetCostForecast` on `*`) for `crcmisECSTaskRole`, apply only when told, then verify with a read-only `aws ce` call.
- [ ] **Step 4: Deploy dark** (only when told): merge, let the deploy run, confirm the pre-deploy migrations ran (tables + permissions), flag still off. After the first 03:30 run, confirm `atlas_cost_daily` rows and, after one full hour of traffic, `atlas_usage_hourly` rows, using the read-only ECS exec recipe with a `crcmis-prod-service` task.
- [ ] **Step 5: Enable** after at least a few days of collected data and the owner's go-ahead: set `watchtower.command_center` true; click-test every tab on prod; check CloudWatch for new exceptions. Record owed items (budget value, optional cost alarms, extra permission holders) in the memory index.

## Self-review

- Spec coverage: permissions/flag (T1), usage collection (T2–3), cost engine (T4–5), allocation (T6), usage analytics (T7), endpoints, gating, audit (T8), shell/Command/Cost/Usage UI and regroup (T9–12), insights and feed (T13), IAM and staged rollout (T14), privacy (T2, T7, T8), CSV export (T8, T10, T11). PDF export and cost alarms are deliberately deferred per the spec.
- Types: `UsageBuffer` method names, `AtlasUsageHourly` columns, `summary()/byService()/…` keys and the route names are used identically in later tasks.
- Proportion: tasks carry signatures, tests and values; bodies are left to the implementer.
