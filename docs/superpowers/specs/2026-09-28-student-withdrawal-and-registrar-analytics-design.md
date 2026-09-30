# Student Withdrawal Detection + Registrar Analytics Overhaul — Design Spec

**Date:** 2026-09-28
**Status:** Approved by user (Junlou), pending implementation plan
**Module owners:** Registrar (`Registrar\EnrollmentController`, `Registrar\AnalyticsController`), Students (`StudentController`)

## 1. Problem

Of 681 students in the `students` table, only 673 have an active `student_enrollments` row with a section assigned for the current school year. The remaining 8 have an enrollment record marked `enrolled` but with `section_id IS NULL` — they were added to the system (e.g. via an approved enrollment application) but never actually placed in a class and never continued attending PSHS-CRC. There is currently no status value that represents this ("withdrawn" does not exist anywhere in the schema), no dedicated workflow to find these students, and the Registrar Analytics dashboard has no demographic or geographic breakdown of the student body.

This spec covers three related pieces of work:
1. A reusable feature to detect "enrolled but unsectioned" students and let Registrar staff confirm them as **Withdrawn**.
2. Adding student address fields to the Students export.
3. A redesign of the Registrar Analytics dashboard: chart-ify existing sections, add a Demographics section, and add a geographic choropleth map of scholar origin.

## 2. Current state (verified in codebase)

- `students` is a legacy MyISAM table, no FKs, `$guarded = ['*']` on the model — all writes go through `DB::table('students')`. Its own `status` varchar column is vestigial and unused by any current logic.
- The authoritative enrollment state is `student_enrollments.status`, a true DB enum: `enrolled | dropped | transferred_out | on_leave | completed` (default `enrolled`). `section_id` on this table is nullable (made so by a later migration). A `notes` text column already exists on this table and is unused for status-change auditing today.
- `StudentController::applyEnrollmentStatus()` splits the Students index into Active (`status = 'enrolled'`) and Inactive (anything else, including no row at all) tabs — already correct for surfacing withdrawn students once the new status exists.
- `EnrollmentController::unassigned()` already queries `student_enrollments` where `section_id IS NULL`, but only scoped to one grade level at a time, surfaced inside the "assign students to this section" modal on `Registrar/Enrollment/Index.vue`. There is no cross-grade, standalone view of all unsectioned students today.
- `EnrollmentController::update()` already validates status transitions via `Rule::in(['enrolled', 'dropped', 'transferred_out', 'on_leave', 'completed'])` — the pattern for adding `withdrawn` is a one-line change plus the enum migration.
- Student addresses (`students.province/municipal/barangay/region/houseno/zipcode`) are free-text names copied at enrollment approval time from the applicant's `AddressPicker` selection — **not** linked to PSGC by foreign key or code.
- PSGC tables (`psgc_regions/provinces/cities/barangays`) store only `code`/`name`/parent code — **no lat/lng, no boundary geometry**.
- `StudentsExport` (Maatwebsite Excel, `FromArray`) currently exports: Last Name, First Name, Middle Name, Sex, Student No., LRN, Birthdate, Email, Mobile Number, Section. No address columns.
- Registrar Analytics (`Registrar/Analytics/Index.vue`) currently renders everything as hand-rolled HTML/CSS bars and tables — it is the one analytics page in the app that does **not** use Chart.js, despite `chart.js` + `vue-chartjs` being the established house standard elsewhere (HR, CID, CSM, Health, MIS, Executive, FacultyLoading dashboards all use it).
- Leaflet (`leaflet` npm package) is already a dependency, used for a single-marker map in `Sos/AlertMap.vue`. No heatmap plugin, no choropleth library, and no PH boundary GeoJSON currently exist in the codebase.
- Registrar permissions already seeded: `students.enrollment.view`, `students.enrollment.manage`, `students.analytics.view`, `students.records.export`, plus others. The `manage-students` **Gate** (Administrator/SuperAdmin only) is separate and governs Student CRUD, not enrollment status.

## 3. Decisions (confirmed with user)

| Decision point | Choice |
|---|---|
| What counts as "no section" | An enrollment row with `status = 'enrolled'` and `section_id IS NULL` for the current SY (not "no row at all") |
| Workflow | Human-reviewed: staff see a list, select, bulk-confirm — never fully automatic |
| Where "withdrawn" lives | New value in the `student_enrollments.status` enum (not the legacy `students.status` column) |
| Students index surfacing | No new tab — withdrawn students fold into the existing Inactive tab, distinguished by a status badge |
| Export address format | Separate columns per address component (not one combined string) |
| Map type | Choropleth (province/city shaded by count), not a point-based heatmap |
| Map granularity | National provinces view with click-to-drill into cities/municipalities within a province |
| Demographics dimensions | Sex distribution, age distribution, enrollment type breakdown, full status mix (including withdrawn) |
| Withdrawal review permission | `students.enrollment.manage` (Registrar staff), not Administrator-only |

## 4. Data model changes

### 4.1 Migration: add `withdrawn` to `student_enrollments.status`

```php
Schema::table('student_enrollments', function (Blueprint $table) {
    $table->enum('status', ['enrolled', 'dropped', 'transferred_out', 'on_leave', 'completed', 'withdrawn'])
          ->default('enrolled')
          ->change();
});
```

**Blue-green safety:** this is additive in effect even though it's a `MODIFY COLUMN`. The enum still fits in 1 byte (6 values ≪ 255), so it's a fast in-place alter, not a table rebuild. Old (blue) code that reads `status` for display or for `status = 'enrolled'` checks is unaffected — a `withdrawn` row simply falls into "not enrolled," which is the correct behavior even under the old code. The only blue-code path that could reject the new value is `EnrollmentController::update()`'s own `Rule::in(...)` validation — but that action is only reachable through the *new* review UI shipped in the same deploy as the enum change, so there is no window where blue code tries to set `withdrawn` and fails. No second (contract) deploy is needed.

No new column is added. The existing `notes` text field carries an auto-appended audit line when a withdrawal is confirmed:
`"Withdrawn — no section placement. Marked by {user->full_name} on {date}. Reason: {reason|'—'}"`

### 4.2 No changes to `students` table schema
Address columns already exist (`houseno`, `barangay`, `municipal`, `province`, `region`, `zipcode`) and are sufficient for the export.

## 5. Feature: Withdrawal detection & review

### 5.1 New endpoint
`GET /registrar/enrollment/pending-placement` → `EnrollmentController::pendingPlacement()`
- `$this->authorize('students.enrollment.view')`
- Query: `student_enrollments` where `school_year_id = current SY`, `status = 'enrolled'`, `section_id IS NULL` — **no grade-level filter**, across the whole school.
- Returns: enrollment id, student id, full name, grade level, LRN, pisays ID, sex, enrollment type, `enrollment_date` (to compute "days pending").

### 5.2 New page
`Registrar/Enrollment/PendingPlacement.vue`, reachable via a warning badge/card on `Registrar/Enrollment/Index.vue` (e.g. "⚠ 8 students pending section placement").

- Table with checkboxes, grouped/sortable by grade level.
- Bulk toolbar with two actions:
  - **Assign to Section** — routes into the existing per-section assign flow (already built; this is a navigation shortcut, no new logic).
  - **Mark as Withdrawn** — opens a confirm modal (optional free-text reason), then calls the new bulk-withdraw endpoint.

### 5.3 New endpoint: confirm withdrawal
`POST /registrar/enrollment/mark-withdrawn` → `EnrollmentController::markWithdrawn()`
- `$this->authorize('students.enrollment.manage')`
- Payload: `enrollment_ids: int[]`, `reason: ?string`
- Validates each enrollment still has `status = 'enrolled'` and `section_id IS NULL` (re-check at submit time to avoid acting on stale data if another staff member already assigned/withdrew it — skip with a warning rather than error the whole batch).
- `DB::transaction`: for each valid id, set `status = 'withdrawn'`, append the audit line to `notes`.
- `return back()->with('success', "N student(s) marked as withdrawn.")`

### 5.4 Students index (existing page, minimal change)
- `applyEnrollmentStatus()` needs no change (Withdrawn already falls into Inactive since it's `status <> 'enrolled'`).
- Add a status badge column/chip in the Inactive tab distinguishing Dropped / Transferred Out / On Leave / Completed / **Withdrawn**, using `StudentEnrollment::statusLabel()` (already exists, just needs the new case added).

## 6. Feature: Export address columns

`app/Exports/StudentsExport.php` — add 6 columns after the existing `Section` column:
House No. · Barangay · Municipality/City · Province · Region · Zip Code, sourced directly from the corresponding `students` columns already in the query. No new filters needed; existing `parseExportFilters()`/`buildExportQuery()` untouched.

## 7. Feature: Registrar Analytics overhaul

### 7.1 Charting
Replace the hand-rolled CSS bars/tables in `Registrar/Analytics/Index.vue` with Chart.js via `vue-chartjs`, using the shared `resources/js/Utils/chartTheme.js` theme already used by every other dashboard, for visual consistency.

### 7.2 Sections (top to bottom)
1. **KPI header cards:** Total Students · Actively Enrolled · Pending Placement · Withdrawn · At-Risk
2. **Enrollment by grade & status:** stacked bar chart (enrolled/dropped/transferred_out/on_leave/completed/withdrawn per grade), replacing the current table
3. **Section utilization:** bar chart (capacity vs. enrolled %), replacing the CSS-width bars
4. **Demographics (new):**
   - Sex distribution — donut, with a grade-level toggle
   - Age distribution — histogram computed from `birthdate`, bucketed per grade level (surfaces over-/under-age patterns)
   - Enrollment type — donut (new/returning/transferee/returnee) from `student_enrollments.enrollment_type`
   - Status mix — donut of the full status enum including withdrawn
5. **Academic standing / honors / GWA distribution:** same underlying queries as today, chart-ified (bar/donut/histogram)
6. **At-risk students:** unchanged — stays a ranked table (individual names, not a chart)
7. **Geographic origin (new):** choropleth map, see 7.3

All sections continue to respect the existing school-year selector.

### 7.3 Geographic origin map

- **Library:** Leaflet (already a dependency) with a GeoJSON layer + `L.geoJSON` styling for choropleth fill — no new mapping library needed. `leaflet.heat` is NOT needed since we're not doing a point heatmap.
- **Boundary data:** source a public-domain/permissively-licensed Philippines administrative boundary GeoJSON (province level + city/municipality level), simplified/optimized for file size, and bundle it as a static asset (e.g. `public/data/ph-provinces.geojson`, `public/data/ph-cities.geojson`). This is sourced once at build time, not fetched live from any external API at runtime.
- **Name matching:** build a small `app/Services/Registrar/GeographicMatchingService.php` that normalizes and matches `students.province`/`students.municipal` free text against both `psgc_provinces`/`psgc_cities` names and the GeoJSON's name property (uppercasing, trimming "City of"/"Del"/"De" variants, handling the 19 HUC/ICC cities PSGC flags as `type = 'city'` under provinces, and NCR's district structure). Unmatched addresses are counted separately and surfaced as a small "N addresses need data cleanup" note rather than silently dropped from the map — this doubles as a data-quality signal for the registrar over time.
- **Interaction:** national view shows all provinces shaded by student count (bucketed legend, e.g. 0-5/6-20/21-50/51+). Clicking a province zooms/drills into that province's cities/municipalities, shaded the same way. Hover tooltip shows name, count, % of total enrolled students.
- **Endpoint:** `GET /registrar/analytics/geographic` (or folded into the existing analytics payload) returning `{ provinces: [{code, name, count}], cities: [{code, province_code, name, count}], unmatched_count }` for the selected school year.

### 7.4 Permissions/routes
No new permission needed — Analytics stays under `students.analytics.view`. New Enrollment routes (`pending-placement`, `mark-withdrawn`) sit under the existing `students.enrollment.view`/`students.enrollment.manage` pair, consistent with every other enrollment-status action.

## 8. Testing plan
- Feature test: migration adds the enum value without breaking existing `EnrollmentController::update()` transitions.
- Feature test: `pendingPlacement()` returns only `enrolled` + `section_id IS NULL` rows for the current SY, across grades.
- Feature test: `markWithdrawn()` sets status correctly, appends notes, skips already-changed rows without failing the batch, requires `students.enrollment.manage`.
- Feature test: Students index Inactive tab includes withdrawn students with the correct badge.
- Feature test: export includes the 6 new address columns with correct values, including students with blank address fields (empty string, not error).
- Feature test: Analytics demographic queries return expected shapes for a seeded school year (sex/age/enrollment-type/status-mix counts).
- Manual/UI check: geographic matching against real production address data — measure the unmatched count and confirm it's an acceptable percentage before considering the feature done; the matching service should be the first thing sanity-checked against real data since it's the one genuinely uncertain part of this spec.

## 9. Out of scope / explicitly not doing
- No automatic/scheduled withdrawal detection — always human-confirmed.
- No new `students` schema changes — address data quality (free text, no PSGC codes) is accepted as-is; the geographic matching service works around it rather than requiring a data migration to backfill PSGC codes onto existing students.
- No point-level/street-level heatmap — choropleth only.
- No change to the `manage-students` Gate or Student CRUD permissions.
