# Report Center — Design (Phases 1 + 2)

Date: 2026-10-05 · Branch: `devoct2026` · Status: awaiting spec review

## Goal
Turn the near-empty **Reports** sidebar group (a placeholder "Monthly Reports" page + Audit Logs) into a comprehensive, premium Report Center: one searchable catalog, one consistent report experience (filters, KPIs, chart, table, PDF/Excel/CSV export), built on a registry so adding a report is one class, not a new page.

Approved by the user in chat 2026-10-05: registry approach, Phases 1 and 2 delivered together. Phases 3–6 (academics/students, operations/procurement/system, saved views/scheduling/drill-down, linking existing module reports) are out of scope here and get their own spec.

## Assumptions (not yet confirmed by the user)
- Sidebar visibility is by permission, not the current `roles: [Administrator, Faculty, Staff]` list, so HR officers, division chiefs and others can reach their categories. Administrator bypasses all checks as usual.
- Division Chiefs are scoped to their own division on every report; HR and Administrator see all divisions.
- Existing module-level reports (leave-credits ledger, DTR hazard, payroll register, etc.) are left untouched. They are linked into the catalog in a later phase.

## Architecture

### Registry
- `app/Services/Reports/ReportDefinition.php` — abstract base. Each report declares: `key`, `title`, `description`, `category`, `permission`, `filters()`, `columns()`, `query(array $filters, User $viewer)`, optional `summary()` (KPI tiles) and `chart()`.
- `app/Services/Reports/ReportRegistry.php` — resolves definitions, lists the ones the viewer may see. Definitions are registered in a config-style array in `config/reports.php`.
- `app/Services/Reports/Reports/{Category}/*.php` — one class per report.
- Every `query()` receives the viewer and applies division scoping through one shared helper, so scoping cannot be forgotten per report.

### Runner and exports
- `ReportRunner` validates filters against the definition, executes the query (paginated for screen, chunked for export), and returns rows + KPIs + chart series.
- `ReportExportService`: PDF (mPDF, `sys_get_temp_dir()` tempDir, PSHS-CRC letterhead, filter summary, signatory block, page numbers; no purple or template look), Excel (Maatwebsite/PhpSpreadsheet), CSV. Downloads are streamed responses; no multipart, no S3 needed for synchronous exports.
- Every export writes an `AuditLog` entry (report key, format, filters, row count).
- Exports above a row threshold (initially 5,000) dispatch a queued job and notify the user when ready; the file goes to private S3 via the existing proxy route. Below the threshold it is a direct download.

### Routes and controller
- `Reports\ReportCenterController` (thin): `index` (catalog), `show` (report page), `data` (JSON for filter changes), `export`.
- Routes: `reports.index`, `reports.show`, `reports.data`, `reports.export` under `/reports/{key}`; `reports.audit_logs` is kept as is.
- Authorization: `reports.view` for the catalog; each report's own `permission` for `show/data/export`; `reports.export` additionally required for export.

### Permissions (new, seeded via a dedicated seeder, idempotent)
`reports.hr`, `reports.attendance`, `reports.leave`, `reports.payroll`. Existing `reports.view` / `reports.export` stay. The seeder grants them to Administrator (implicit), HR Officer, and Division Chief (hr/attendance/leave only); payroll goes to payroll-cashier roles only. Exact role mapping is checked against `RolePermissionSeeder` before writing it.

### Frontend
- `Pages/Reports/Index.vue` — catalog: search, category chips, report cards grouped by category, favorites and recently viewed (stored per user in the DB table below).
- `Pages/Reports/Show.vue` — generic report page driven by the definition's metadata: shared filter bar (date range with presets, division/office, status, report-specific filters; kept in the URL), KPI tiles, one Chart.js chart, paginated table, export menu.
- Components under `resources/js/Components/Reports/`: `ReportFilterBar`, `ReportKpiRow`, `ReportChart`, `ReportTable`, `ExportMenu`. Follows the existing semantic color tokens, indigo-dominant, navy text, no gradient/glass effects.
- `navigation.js`: replace "Monthly Reports" with "Report Center"; Audit Logs stays under the Reports group.

### Data (one additive migration, nullable/new tables only — blue-green safe)
- `report_favorites` (user_id, report_key, unique pair).
- `report_runs` (user_id, report_key, filters JSON, format, row_count, created_at) — powers "recently viewed" and run history. Audit log remains the compliance record.

## Reports in scope (Phases 1 + 2)

**HR & Workforce** (`reports.hr`)
1. Employee Master & Headcount — by division, category (Plantilla/COS/Faculty/Staff), SG, status.
2. Demographics — age bands, sex, civil status, years of service.
3. Employee Movement — hires and separations within a period.
4. Birthdays & Retirement Forecast — upcoming birthdays; employees reaching 60/65 within N months.

**Attendance & DTR** (`reports.attendance`; source `dtr_records`)
5. Monthly DTR Summary — days present, late/undertime/overtime minutes per employee.
6. Tardiness & Undertime Ranking — top offenders for a period.
7. Absences — unexcused absences per employee.
8. Overtime — overtime minutes by employee and division.
9. WFH & Online-Punch Compliance — submissions vs expected days.

**Leave** (`reports.leave`)
10. Leave Summary — by type, division, month.
11. Leave Balances — VL/SL credit balances (Plantilla only; COS excluded).
12. Leave Approval Turnaround — pending items and average days per stage.

**Payroll & Finance** (`reports.payroll`; source `payroll_items`, never `users.salary_grade`)
13. Payroll Cost by Division — gross, deductions, net per run period.
14. Deductions Summary — by deduction type per period.

Fourteen reports. Report 1 to 3 are in the first build slice, so the runner, exports and catalog are proven early.

## Error handling
- Invalid filters: 422 with field errors, shown inline in the filter bar.
- Unauthorized: 403; the catalog hides reports the viewer cannot open.
- Empty result: the table shows an empty state and exports are disabled.
- Export failure: logged, user sees a toast; queued exports notify on failure.

## Testing
- Unit tests per definition: `query()` returns expected rows and totals against seeded factories.
- Feature tests: catalog lists only permitted reports; division scoping for a Division Chief; 403 without permission; export endpoints return the right content type and write an audit entry.
- Contract test over the whole registry: every definition has unique key, valid category, and columns matching its first row's keys.
- Frontend verified in the dev app (Google-only login, so no session forging) by the user, plus build passes.

## Out of scope
Scheduled email delivery, saved views, drill-down, academics/students/operations/procurement/system reports, and migrating existing module reports into the catalog.
