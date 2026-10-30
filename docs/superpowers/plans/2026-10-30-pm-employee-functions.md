# PM Employee Functions & Non-Teaching Catalogue Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a scoped Performance Management "Employee Functions" page and a Non-Teaching function catalogue, with Help Center coverage.

**Architecture:** A new `EmployeeFunctionAccess` service decides which employees a caller may touch; a new `PerformanceManagement\EmployeeFunctionOverviewController` and `FunctionCatalogController` front the existing `EmployeeFunction` data and reuse `EmployeeFunctionController` rules. Catalogue entries are copied into ordinary `employee_functions` rows, so IPCR V2 and the sync service are untouched.

**Tech Stack:** Laravel 12, Inertia 2 + Vue 3 (plain JS), Tailwind, PHPUnit, Help Center PHP articles.

**Spec:** `docs/superpowers/specs/2026-10-30-pm-employee-functions-design.md`

## Global Constraints
- Additive migrations only (nullable columns with `->after()`, new tables), each with `down()`; blue-green safe.
- Do not change existing `employee-functions.*` routes/names, `EmployeeFunctionSyncService`, or IPCR V2 generation.
- Filter people with `User::employees()` and `status <> 'inactive'`; never `role_id` directly (use `hasRole()`/`hasPermission()`).
- Controllers return `Inertia::render`, use `back()->with('success', ...)`; plain JS Vue; named routes via `route()`.
- Catalogue targeting `emp_categories` limited to `Plantilla Non-Teaching`, `COS Non Teaching`.
- Heads cannot edit their own functions; HR/Administrator can.
- Dev artisan/tests: run inside the `php` container (see CLAUDE.md); scratch test DB, never overlap phpunit runs on one DB.
- Stage files by name; no commit unless the user says so (checkpoint steps below are "ready to commit").
- Work in a main/devoct worktree, not the stale primary checkout.

## Review Focus
- Head posts to `/performance-management/employee-functions/...` with another division's employee id -> 403/404 on every mutating route.
- Employee with Faculty role or `academic_unit_id` targeted by a catalogue rule -> skipped, never given catalogue rows.
- Catalogue core defaults that would push an employee's core total over 100% -> that employee blocked and reported in preview/apply, nothing saved for them.
- Deleted catalogue-sourced row then re-apply -> not recreated (dismissal).
- Employee matching two catalogue rules with same label+type -> one row, not two.

---

## File Structure
- Create `app/Services/EmployeeFunctionAccess.php`: scope + checks.
- Create `app/Services/FunctionCatalogService.php`: targeting, preview, apply.
- Create `app/Models/EmployeeFunctionCatalog.php`, migrations (catalog table + pivot; `catalog_id` + `catalog` source + dismissal key reuse).
- Create `app/Http/Controllers/PerformanceManagement/EmployeeFunctionOverviewController.php`, `FunctionCatalogController.php`.
- Modify `app/Http/Controllers/EmployeeFunctionController.php` (scope-aware authorization), `routes/web.php`, `resources/js/Layouts/navigation.js`, `resources/help/perf.php`, `resources/help/hr.php`.
- Create `database/seeders/PmEmployeeFunctionsPermissionSeeder.php`.
- Create `resources/js/Pages/PerformanceManagement/EmployeeFunctions/Index.vue` (+ `CatalogTab.vue`, `CatalogApplyModal.vue` in same folder).
- Tests: `tests/Feature/EmployeeFunctionAccessTest.php`, `EmployeeFunctionOverviewTest.php`, `FunctionCatalogTest.php`, extend `HelpCenterTest` expectations.

### Task 1: Scope service
**Files:** Create `app/Services/EmployeeFunctionAccess.php`; Test `tests/Feature/EmployeeFunctionAccessTest.php`
**Interfaces:** Produces `employeeIdsFor(User $actor): ?Collection` (null = unrestricted), `canManage(User $actor, User $target): bool`, `scopedQuery(User $actor): Builder` (employees in scope), `isHead(User $actor): bool`.
- [ ] **Step 1: Failing tests** `test_hr_sees_all`, `test_division_chief_sees_only_own_division`, `test_unit_head_sees_only_own_office`, `test_academic_unit_head_sees_only_own_unit`, `test_multi_role_gets_union`, `test_head_cannot_manage_self_but_hr_can`, `test_unrelated_user_sees_nobody`.
- [ ] **Step 2:** Run `php artisan test --filter=EmployeeFunctionAccessTest`; expect FAIL (class missing).
- [ ] **Step 3:** Implement per spec scope table (`divisions.division_chief_id`, `offices.unit_head`, `academic_units.head_user_id`); HR = `hasPermission('employee_functions.manage')` or `isSuperAdmin()`.
- [ ] **Step 4:** Run tests; expect PASS.

### Task 2: Permissions seeder
**Files:** Create `database/seeders/PmEmployeeFunctionsPermissionSeeder.php`; Test in `EmployeeFunctionAccessTest`.
**Interfaces:** Produces permissions `pm.employee_functions.view`, `pm.employee_functions.manage`, `pm.function_catalog.view`, `pm.function_catalog.manage`.
- [ ] **Step 1:** Test `test_seeder_grants_expected_roles_idempotently` (HR gets all four; Division Chief and Unit Head roles get view+manage employee_functions and catalog view; Academic Unit Head gets employee_functions view/manage only). Look up the real role names in the roles table/other seeders first.
- [ ] **Step 2:** Implement seeder modeled on `EmployeeFunctionsPermissionSeeder` (`firstOrCreate`, `syncWithoutDetaching`, module `Employee Functions`). Run test -> PASS.

### Task 3: Overview page backend
**Files:** Create `PerformanceManagement/EmployeeFunctionOverviewController.php`; Modify `routes/web.php`, `EmployeeFunctionController.php`; Test `EmployeeFunctionOverviewTest.php`
**Interfaces:** Consumes Task 1. Produces routes `pm-employee-functions.index` (GET `/performance-management/employee-functions`), `.employee.show`, `.store`, `.update`, `.destroy`, `.sync`, `.preview-scope`, `.bulk-store` (mirroring existing ones, using `EmployeeFunctionAccess`).
- [ ] **Step 1: Tests:** `test_index_lists_only_scoped_employees_with_counts_and_core_total`; `test_filters_office_division_category_no_functions`; `test_out_of_scope_employee_is_403_on_show_store_update_destroy_sync`; `test_head_cannot_edit_own_functions`; `test_bulk_all_is_limited_to_caller_scope`; `test_bulk_skips_duplicates`.
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement controller (index returns paged-by-client list of in-scope employees with `core_count`, `support_count`, `core_weight` via grouped query, no N+1; filters as props). Delegate mutations to shared logic by extracting a trait/protected methods from `EmployeeFunctionController` rather than copying; existing routes keep `employee_functions.manage` plus the same `EmployeeFunctionAccess::canManage` check.
- [ ] **Step 4:** Routes under `auth` + `permission:pm.employee_functions.view|employee_functions.manage`; run tests -> PASS; run existing employee function tests to confirm no regression.

### Task 4: Overview page frontend
**Files:** Create `resources/js/Pages/PerformanceManagement/EmployeeFunctions/Index.vue`; Modify `resources/js/Layouts/navigation.js` (entry after "Work Distribution Plan", permissions `["pm.employee_functions.view","employee_functions.manage"]`); Modify `Pages/Users/EmployeeFunctions.vue` back link (use `usePage` referrer / `?from=pm`).
- [ ] **Step 1:** Build Employees tab per CLAUDE.md conventions (15/page local pagination, Tailwind input/button classes, indigo, status badge for core total != 100). Add `data-help` anchors: `pmef-scope-filter`, `pmef-weight-badge`, `pmef-bulk-assign`, `pmef-catalogue-tab`.
- [ ] **Step 2:** `npm run build` (in container) succeeds; open in browser with a stubbed layout per `reference_ui_preview_without_login`, screenshot desktop + phone width; verify badge and filters.

### Task 5: Catalogue schema + model
**Files:** Create migrations `2026_10_30_100000_create_employee_function_catalog_tables.php`, `2026_10_30_100100_add_catalog_id_to_employee_functions.php`; Create `app/Models/EmployeeFunctionCatalog.php`; Modify `EmployeeFunction.php` (`SOURCE_CATALOG = 'catalog'`, fillable `catalog_id`, `catalog()` relation).
**Interfaces:** Produces model with `plans()` BelongsToMany, casts for targeting JSON, `scopeActive()`.
- [ ] **Step 1:** Test `test_catalog_model_casts_targeting_and_links_plans`; run -> FAIL.
- [ ] **Step 2:** Write migrations (table cols per spec; pivot `employee_function_catalog_plan`; `catalog_id` nullable `->after('sync_source_key')`; confirm `source_type` column type accepts `catalog`, widen only if it is an enum/short string, additive); run in dev; run tests -> PASS. Verify `down()` rolls back cleanly.

### Task 6: Catalogue service (targeting, preview, apply)
**Files:** Create `app/Services/FunctionCatalogService.php`; Test `FunctionCatalogTest.php`
**Interfaces:** Consumes Tasks 1, 5. Produces `targets(EmployeeFunctionCatalog $c, ?User $actor): Collection`, `preview(EmployeeFunctionCatalog $c, User $actor): array{add:int,skipped:int,blocked:array<int,array{user_id:int,name:string,core_total:float}>}`, `apply(EmployeeFunctionCatalog $c, User $actor): array` (same keys + `created`).
- [ ] **Step 1: Tests:** `test_targets_match_position_office_division_category`; `test_teaching_and_academic_unit_employees_excluded`; `test_targets_limited_to_actor_scope`; `test_apply_creates_rows_with_catalog_id_and_source_catalog`; `test_duplicate_label_and_type_skipped`; `test_core_overflow_employee_blocked_and_reported_nothing_saved`; `test_reapply_updates_label_output_but_keeps_hand_edited_weight`; `test_deleted_catalogue_row_not_recreated` (dismissal via `EmployeeFunctionSyncDismissal` keyed `catalog:{id}`; update the destroy path in `EmployeeFunctionController` to record it); `test_two_rules_same_function_one_row`.
- [ ] **Step 2:** Run -> FAIL. **Step 3:** Implement in a DB transaction; core total = existing core weights + catalog default must be <= 100 (spec: must total 100% per employee, so preview flags totals != 100 but apply blocks only overflow > 100; both are listed in `blocked`/`warnings` — keep `blocked` for >100). **Step 4:** Run -> PASS.

### Task 7: Catalogue controller + routes
**Files:** Create `PerformanceManagement/FunctionCatalogController.php`; Modify `routes/web.php`; Test in `FunctionCatalogTest.php`
**Interfaces:** Routes `pm-function-catalog.store|update|destroy` (manage permission, HR/Admin), `.preview` and `.apply` (POST, `pm.employee_functions.manage` plus scope; Academic Unit Heads 403), catalogue list passed to Index as prop (view permission).
- [ ] **Step 1: Tests:** `test_only_hr_can_create_update_retire`; `test_division_chief_can_preview_apply_only_in_scope`; `test_academic_unit_head_cannot_apply`; `test_view_permission_required_for_list`; validation (core requires weight 0.01-100, targeting categories limited).
- [ ] **Step 2-4:** FAIL -> implement thin controller delegating to the service -> PASS.

### Task 8: Catalogue tab frontend
**Files:** Create `CatalogTab.vue`, `CatalogApplyModal.vue`; Modify `Index.vue` (tab, only for catalogue viewers).
- [ ] **Step 1:** List with type badge, default weight, targeting chips, active toggle; editor modal (HR only) with positions/offices/divisions/categories pickers, plan multi-select, per-rule default-core-weight sum hint; apply modal shows preview counts and blocked employees, confirm via existing tiered confirm dialog (`check:confirms` guard must pass). No `FormData`; JSON via axios/useForm.
- [ ] **Step 2:** Build + browser check on dev as HR (desktop/phone); note click-test on prod owed.

### Task 9: Help Center
**Files:** Modify `resources/help/perf.php` (new article slug `employee-functions`, group per neighbouring articles, `routes` `['pm-employee-functions.*','pm-function-catalog.*','employee-functions.*']`, `page_tasks`, one tour using the Task 4 anchors, problems per spec, related `ipcr`, `opcr-and-strategic-plan`, `updated` 2026-10-30); modify `ipcr` article (Non-Teaching rows from catalogue, link) and `resources/help/hr.php` `employee-records` pointer.
- [ ] **Step 1:** Run `php artisan test --filter=HelpCenterTest` before editing to see baseline; add a test asserting the article is visible to a Division Chief and hidden from a student, and that the "i" route index resolves `pm-employee-functions.index` to the slug.
- [ ] **Step 2:** Write the article; run HelpCenterTest -> PASS; verify the "i" button opens the guide in the browser.

### Task 10: Full verification
- [ ] Run the new tests, `EmployeeFunction*` and IPCR V2 generation tests, `HelpCenterTest`, `npm run build`, `php artisan check:confirms`, and a manual HR vs Division Chief walk-through on dev. Write a deploy note: run `PmEmployeeFunctionsPermissionSeeder` on prod via ECS exec after the migration; nothing else needs seeding.
