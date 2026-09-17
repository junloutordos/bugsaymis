# Error Reports: Refactor, Dashboard, and Print — Design Spec

Date: 2026-09-17
Status: Approved (design), pending implementation plan

## Context

The Error Reporting module (`error-reports.*`, shipped 2026-06-30) lets any
authenticated user file a bug report (title, description, page URL, browser
info, optional S3 screenshot). MIS (Junlou, Michael) triages reports in
`ErrorReports/Index.vue`.

Current state, read directly from code:

- `app/Http/Controllers/ErrorReportController.php` hardcodes
  `MIS_USER_IDS = [1, 2]`, used for: who gets notified/emailed on a new
  report, who can view a screenshot, and the assignee dropdown on the
  MIS index page.
- `index()` loads the **entire** filtered result set with `->get()` — no
  pagination.
- Business logic (report-number generation, screenshot decode/store, MIS
  notification, response shaping via `mapReport()`) lives directly in the
  controller, not a service class, diverging from the project's
  thin-controller convention.
- There is no dashboard/analytics view and no way to print a report from
  this module.

Elsewhere in the app, printable reports (WFH time logs/accomplishments, DTR,
Leave, Faculty Loading schedules, Org Structure) all follow the same
pattern: a dedicated Inertia page rendering an HTML `<table>` whose
`<thead>`/`<tfoot>` hold `/images/report_header.jpeg` and
`/images/report_footer.jpeg` (browsers repeat a table's head/foot across
print page breaks — this is the project's "browser-print letterhead
trick"), with `window.print()` fired `onMounted`. Each such page duplicates
this markup independently; there is no shared header/footer component or
service, and this design does not introduce one — it follows the existing
precedent (see `resources/js/Pages/HumanResource/WFH/PrintTimeLogs.vue` as
the reference implementation).

## Goals

1. Refactor the module's backend to remove the hardcoded MIS list, extract
   business logic into a service class, and add pagination so the index
   stays bounded as report volume grows.
2. Add a comprehensive analytics dashboard for MIS.
3. Add print support: a filterable tabular log (audit-style) and a
   summary snapshot (management-style), both using the same
   header/footer letterhead pattern as WFH's print pages.

## Non-goals

- No changes to the reporter-facing flow (`ErrorReportModal.vue`,
  `store()`, `My.vue`) beyond what's needed for the MIS-list refactor.
- No new shared PDF/print component — matches existing project precedent
  of per-page duplication.
- No change to `browser_info` capture or screenshot storage mechanics.

## A. Backend refactor

### A.1 `User::scopeHavingPermission`

Add to `app/Models/User.php`, next to the existing `scopeHavingRole`:

```php
public function scopeHavingPermission($query, string $permission)
{
    return $query->where(function ($q) use ($permission) {
        $q->whereHas('roles', fn ($r) => $r->where('name', 'Administrator'))
          ->orWhereHas('roles.permissions', fn ($p) => $p->where('name', $permission));
    });
}
```

This mirrors `loadPermissions()`'s semantics (Administrator bypasses,
otherwise checked via `roles.permissions`) but as a reusable query scope.
`roles.permissions` resolves via `Role::permissions()` (`belongsToMany`
through `permission_role`), same tables `loadPermissions()` already joins
manually.

### A.2 `app/Services/ErrorReportService.php` (new)

Move out of the controller, unchanged in behavior except where noted:

- `generateReportNo(): string`
- `storeScreenshot(string $dataUri): ?string`
- `notifyMis(ErrorReport $report): void` — MIS recipient list becomes
  `User::havingPermission('error-reports.manage')->get()` instead of
  `User::whereIn('id', self::MIS_USER_IDS)->get()`.
- `mapReport(ErrorReport $r): array` — unchanged shape.
- New: `dashboardStats(array $filters): array` (see section B).
- New: `misList(): \Illuminate\Support\Collection` — returns
  `User::havingPermission('error-reports.manage')->get(['id', 'name'])`,
  used by both the index assignee dropdown and dashboard workload panel.

`ErrorReportController::MIS_USER_IDS` constant is deleted.

### A.3 Screenshot authorization

In `screenshot()`, replace:

```php
$isMis = in_array($user->id, self::MIS_USER_IDS) || $user->isSuperAdmin();
```

with:

```php
$isMis = $user->hasPermission('error-reports.manage');
```

(`hasPermission()` already bypasses SuperAdmin internally, so the
`isSuperAdmin()` check becomes redundant.)

### A.4 Pagination

`index()` changes from:

```php
$reports = $query->get()->map(fn ($r) => $this->mapReport($r));
```

to:

```php
$reports = $query->paginate(20)->withQueryString()->through(fn ($r) => $this->mapReport($r));
```

matching the pattern already used in `CSMFeedbackController::index()` and
others. Frontend `ErrorReports/Index.vue` renders pagination links via the
existing `resources/js/Components/PaginationControl.vue`, replacing the
current "load everything" behavior. `filters` (status/priority/search)
continue to drive the query; page number is appended by
`withQueryString()`.

### A.5 Migration (additive)

`database/migrations/2026_09_17_HHMMSS_add_created_at_index_to_error_reports_table.php`:

```php
public function up(): void
{
    Schema::table('error_reports', function (Blueprint $table) {
        $table->index('created_at');
    });
}

public function down(): void
{
    Schema::table('error_reports', function (Blueprint $table) {
        $table->dropIndex(['created_at']);
    });
}
```

Purely additive (new index only) — safe under blue-green, no expand/contract
needed.

## B. Dashboard

### B.1 Route & controller

`GET /error-reports/dashboard` → `ErrorReportController::dashboard()`,
inside the existing `permission:error-reports.manage` group. Named
`error-reports.dashboard`.

```php
public function dashboard(Request $request): Response
{
    $this->authorize('error-reports.manage');

    $filters = $request->only(['date_from', 'date_to']); // both nullable => "all time"

    return Inertia::render('ErrorReports/Dashboard', [
        'stats'   => $this->service->dashboardStats($filters),
        'filters' => $filters,
    ]);
}
```

### B.2 `ErrorReportService::dashboardStats(array $filters): array`

Filters carry an explicit `range` key so "no dates chosen yet" and
"explicitly all time" aren't ambiguous:

- `range=all` — no date bound, ignores `date_from`/`date_to`.
- `range=custom` (or omitted) with `date_from`/`date_to` present — bounded
  to that range.
- No `range` and no dates at all (bare first visit to the page) — service
  defaults to the last 30 days. `dashboard()` passes this default back in
  the `filters` prop it renders, so the date inputs show the resolved
  range instead of appearing blank.

The frontend's "All time" button sets `range=all` explicitly; picking
dates sets `range=custom` with both fields populated. Given the resolved
range, compute in one pass over a base query scoped to it:

- `summary`: `total`, `open`, `in_progress`, `resolved`,
  `critical_or_high_open` (priority in [critical,high] AND status != resolved),
  `avg_resolution_hours` (avg of `resolved_at - created_at` in hours, over
  resolved rows in range; `null` if none resolved).
- `trend`: array of `{ date, count }` for reports filed per day in range
  (`GROUP BY DATE(created_at)`), zero-filled for days with no reports so
  the chart.js line chart doesn't skip gaps.
- `by_status`: `{ open, in_progress, resolved }` counts.
- `by_priority`: `{ low, medium, high, critical }` counts.
- `top_pages`: top 8 `page_url` values by count (`GROUP BY page_url ORDER BY
  count DESC LIMIT 8`), null/empty URLs excluded and reported separately as
  `unknown_page_count`.
- `workload`: per MIS user (from `misList()`), `{ name, assigned_count,
  resolved_count }`.
- `recent_unresolved`: latest 5 reports with priority in [critical, high]
  and status != resolved (id, report_no, title, priority, created_at) —
  links into the Index page.

### B.3 Frontend — `resources/js/Pages/ErrorReports/Dashboard.vue`

- `AppPageHeader` + date-range filter (from/to date inputs + an "All time"
  button that clears both), submitted via `router.get(route(
  'error-reports.dashboard'), filters, { preserveState: true })` — same
  pattern as other dashboards' month filters.
- Stat cards row (total/open/in-progress/resolved/critical+high open/avg
  resolution time), same `AppCard` styling as the current Index page's
  cards.
- Trend line chart (chart.js via `vue-chartjs`, using
  `resources/js/Utils/chartTheme.js` for palette consistency).
- Status doughnut + priority bar chart, side by side.
- Top reported pages — simple ranked list/table, each row linking to
  `error-reports.index` filtered by that `page_url` via query string.
- Workload table (per MIS member: assigned vs. resolved).
- Recent unresolved critical/high list, each row linking to the Index page
  (deep link opens filtered to that report — reuses `search` filter with
  the report_no).
- "Print Summary" button → opens `/error-reports/print/summary?<current
  date range>` in a new tab (`<a target="_blank">`), and a "View All
  Reports →" link to the Index page.

### B.4 Navigation

Sidebar (AdminLayout, MIS section): add "Reports Dashboard" entry above the
existing "Error Reports" entry, same `error-reports.manage` visibility gate.
`Index.vue` gets a small "View Dashboard →" link near its `AppPageHeader`;
`Dashboard.vue` gets "View All Reports →" back to Index.

## C. Print

### C.1 Routes & controller

Both inside the `permission:error-reports.manage` group:

```php
Route::get('/print/log',     [ErrorReportController::class, 'printLog'])->name('print.log');
Route::get('/print/summary', [ErrorReportController::class, 'printSummary'])->name('print.summary');
```

`printLog()` accepts the same filters as `index()` (`status`, `priority`,
`search`, plus new `date_from`/`date_to`) and reuses the same query builder
logic (extract the shared filter-application into
`ErrorReportService::filteredQuery(array $filters)` so `index()` and
`printLog()` don't duplicate the `where`/`orWhere` chain) — no pagination
here, this is a bounded print run, not the live triage list.

`printSummary()` accepts the same `range`/`date_from`/`date_to` filters as
the dashboard and calls the same
`dashboardStats()` used by the dashboard, so the printed numbers and the
on-screen dashboard numbers can never drift apart.

### C.2 `resources/js/Pages/ErrorReports/PrintLog.vue`

Structure mirrors `HumanResource/WFH/PrintTimeLogs.vue` exactly:

- `<table>` with `<thead>` = `/images/report_header.jpeg`,
  `<tfoot>` = `/images/report_footer.jpeg`, body in `<tbody><tr><td>`.
- Title block: "ERROR REPORTS LOG", period label (derived from
  `date_from`/`date_to` or "All Time"), active filters shown as a
  subtitle line (e.g. "Status: Open · Priority: Critical").
- Table columns: Report No, Title (truncated), Reporter, Priority, Status,
  Filed (date), Resolved (date or "—").
- Totals row: count of rows shown.
- Signature block (two boxes, same `.tl-sig-*` styling as WFH): "Prepared
  by" (blank line, MIS staff) and "Reviewed by" (blank line, MIS Head /
  OCD) — no name pre-filled, since this is a log a preparer signs by hand
  at print time, unlike WFH's self-certifying employee signature.
- `onMounted(() => setTimeout(() => window.print(), 400))`.

### C.3 `resources/js/Pages/ErrorReports/PrintSummary.vue`

Same letterhead structure, body differs:

- Title block: "ERROR REPORTS SUMMARY", period label.
- Stat summary rendered as a plain bordered table (not a canvas chart —
  chart.js canvases are unreliable across print page breaks and don't
  render in all print-to-PDF paths), e.g. one row per stat in `summary`.
- Status breakdown and priority breakdown each as a small two-column
  table (label, count) — same data as the dashboard's charts, just
  tabular for print.
- Top reported pages as a ranked table.
- No signature block (this is a snapshot report, not a form requiring
  sign-off) — open to revisiting if MIS wants one.

### C.4 Frontend triggers

- `Index.vue`: a "Print Log" button building the URL from the current
  `filters` (status/priority/search) the same way WFH's
  `printTimeLogsUrl` computed property builds its query string, opened via
  `<a target="_blank">`.
- `Dashboard.vue`: a "Print Summary" button building the URL from the
  current date-range filter, same pattern.

## Testing

- Feature tests for `ErrorReportService::dashboardStats()` — verify counts,
  trend zero-filling, and `avg_resolution_hours` null-when-no-resolved
  case.
- Feature test confirming `screenshot()` now authorizes via permission
  (a user with `error-reports.manage` but not in the old hardcoded array
  can view; a user without the permission cannot).
- Feature test for `index()` pagination (more than 20 rows → second page
  returns the remainder).
- Feature test for `dashboard()`, `printLog()`, `printSummary()` routes:
  permission-gated (403 for a non-MIS user), 200 + expected Inertia
  component for MIS.
