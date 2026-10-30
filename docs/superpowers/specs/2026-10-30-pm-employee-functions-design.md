# Performance Management — Employee Functions & Non-Teaching Function Catalogue

Date: 2026-10-30 · Status: approved by Junlou (chat, 2026-10-30)

## Intent
Core and Support functions (`employee_functions`) are only reachable through an icon on the HR user list (`/users/{user}/functions`, permission `employee_functions.manage`, HR only). Teaching staff get functions from the Designation/Faculty Loading sync (`EmployeeFunctionSyncService`); Non-Teaching staff have no source and are keyed in by hand. IPCR V2 generation reads these rows.

Add a Performance Management module that (1) gives HR, Division Chiefs, Unit Heads and Academic Unit Heads a scoped overview and editor, and (2) adds a function **catalogue** for Non-Teaching personnel, the counterpart of Designations.

## Goals
- Sidebar entry "Employee Functions" under Performance Mngmt, near Work Distribution Plan.
- Scoped overview of employees with core/support counts and core weight total (badge when != 100%).
- Reuse the existing per-employee editor, bulk support assign, and sync; no duplicate rules.
- Non-Teaching catalogue: standard functions applied to people by targeting rules, with preview.
- Help Center article, page guide ("i" button) and tour; update related articles.

## Non-goals / anti-goals
- No change to how Teaching functions sync from Designations.
- No change to IPCR V2 generation, the sync service, or existing `/users/{user}/functions` routes and names.
- No auto-apply for new hires (manual apply only). No seeded catalogue content.
- A head must never reach an employee outside their scope by editing a URL or payload.

## Scope rules (service `EmployeeFunctionAccess`)
| Role | Scope |
|---|---|
| HR, Administrator | all employees |
| Division Chief | `users.division_id` in divisions where `divisions.division_chief_id` = user |
| Unit Head | `users.office_id` in offices where `offices.unit_head` = user |
| Academic Unit Head | `users.academic_unit_id` in academic units where `head_user_id` = user |

Union if a person holds several. A head cannot edit their own functions (HR may). Every endpoint (view, store, update, destroy, sync, previewScope, bulkStore, catalogue apply) checks scope; bulk scope "all" means all in the caller's scope. `User::employees()` and `status <> 'inactive'` apply.

## Catalogue
Table `employee_function_catalog`: `function_type` (core|support), `label`, `output_outcome`, `default_weight_percent` (core only), targeting JSON (`positions`, `office_ids`, `division_ids`, `emp_categories` limited to Plantilla Non-Teaching and COS Non Teaching), `is_active`, `created_by`. Pivot `employee_function_catalog_plan` to `work_distribution_plans`. New nullable `employee_functions.catalog_id` (`->after()`); new `source_type` value `catalog`. Additive migrations only (blue-green safe), each with `down()`.

Apply = copy into ordinary `employee_functions` rows. Preview first: rows to add, skipped (already has same label+type), employees whose core total would not equal 100% (blocked, not silently saved). Re-apply updates label/output on catalogue-sourced rows and leaves a hand-edited weight alone. Deleting a catalogue-sourced row records a dismissal so re-apply does not resurrect it (mirror `EmployeeFunctionSyncDismissal`). Skip anyone with Faculty role or an academic unit (Designation sync owns them).

Manage catalogue (create/edit/retire): HR and Administrator only. Apply: HR everywhere; Division Chiefs and Unit Heads within scope; Academic Unit Heads cannot apply (catalogue is Non-Teaching only). View: HR, Division Chiefs, Unit Heads.

## UI
Inertia `PerformanceManagement/EmployeeFunctions/Index.vue` at `/performance-management/employee-functions` (route names `pm-employee-functions.*`): Employees tab (table, filters office/division/category/"no functions yet", local pagination 15, row opens existing editor, bulk support assign) and Catalogue tab (list, editor, targeting, preview/apply). Editor back link returns to the page the user came from. Permissions: `pm.employee_functions.view`, `pm.employee_functions.manage`, `pm.function_catalog.manage`, `pm.function_catalog.view`, seeded by a new seeder (prod seeds by hand via ECS exec; add to deploy notes). Scope service, not permission alone, decides reach.

## Help
New article `employee-functions` in `resources/help/perf.php` (tasks for scope view, add/edit, bulk assign, weight badge, sync, catalogue create/targeting/preview/apply; problems: weight not 100%, cannot see an employee, deleted function returned, Teaching employee skipped; related `ipcr`, `opcr-and-strategic-plan`). `routes`: `pm-employee-functions.*`, `employee-functions.*`; `page_tasks` per tab; a tour with `data-help` anchors (scope filter, weight badge, bulk assign, catalogue tab). Update `ipcr` (Non-Teaching rows come from the catalogue, link) and `hr.php` `employee-records` (pointer). `HelpCenterTest` must pass.

## Tests
Scope per role incl. out-of-scope 403/404 on every endpoint, self-edit block, HR sees all; bulk dedupe; catalogue targeting, preview, 100% block, dismissal, Teaching skipped, retire; help article shape and access.

## Decisions made by builder-side judgement (marked)
- Heads may edit core weights (per "same function as HR").
- Catalogue stays empty at launch; apply is manual.
- Union of scopes for multi-role users.
