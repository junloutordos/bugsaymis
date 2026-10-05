# Report Center Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the placeholder "Monthly Reports" page with a registry-based Report Center: a searchable catalog plus one generic report page (filters, KPIs, chart, table, PDF/Excel/CSV export) and 14 reports across HR, Attendance, Leave and Payroll.

**Architecture:** Each report is one `ReportDefinition` subclass registered in `config/reports.php`. A `ReportRunner` validates filters and runs the definition for a viewer; `ReportScope` enforces division scoping in one place; `ReportExportService` renders CSV/XLSX/PDF. One thin `ReportCenterController` serves the catalog, the generic `Show` page and exports. Frontend is two Inertia pages plus five small components, driven entirely by the definition's metadata.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 `<script setup>` (plain JS), Tailwind 3, vue-chartjs/Chart.js 4, mPDF 8, PhpSpreadsheet, PHPUnit on MySQL.

**Spec:** `docs/superpowers/specs/2026-10-05-report-center-design.md`

## Deviations from the spec (decided while planning, from what the code showed)

1. **No queued exports.** Largest report is a few hundred rows (about 160 employees; payroll and DTR are aggregated per employee), so the 5,000-row queue threshold would be dead code. Exports are direct streamed downloads.
2. **No separate `data` endpoint.** The Show page refreshes with an Inertia partial reload (`only: ['filters','result','filterErrors']`).
3. **Report 3 is "New Hires & Appointments", not "Employee Movement".** There is no reliable separation-date column, so separations cannot be reported accurately. Hires come from `employee_profiles.date_original_appointment`.
4. **Fifth permission `reports.all-divisions`.** Division scoping needs an explicit grant; inferring "is HR" from roles is fragile. Without it a viewer sees only divisions they chair plus their own.
5. **Report 9 is "WFH & Online-Punch Compliance"** as in the spec, built from `wfh_attendances` and `online_time_punches` counts only (no assumptions about punch enum values).

## Global Constraints

- Laravel controllers return `Inertia::render(...)` for pages; no new Blade pages. The only new Blade view is the PDF body `resources/views/reports/pdf.blade.php` (same pattern as `resources/views/hr/dtr/hazard-report-pdf.blade.php`).
- mPDF `tempDir` is `sys_get_temp_dir()`, never `storage_path()`.
- Never `FormData`/multipart. Favorite toggle is a JSON/Inertia POST with no files.
- Plain JS only: no TypeScript, no `@ts-check`.
- Soft delete = `status` column: active employee queries use `status <> 'inactive'`.
- Locale en-PH for dates/currency: `toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })`; money prefix `₱`.
- Parse Eloquent date attributes with `Carbon::parse($v)->format('Y-m-d')`, never `new DateTime()`.
- Migration is additive only (new tables), blue-green safe, with a `down()`.
- Stage commits by explicit path; never `git add -A` / `git add .`; never `--no-verify`. Check `git status --short` before every commit (shared working tree with other sessions) and confirm `git branch --show-current` is `devoct2026`.
- Commit trailer on every commit:
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp`
- Table/colour conventions: Tailwind classes from `CLAUDE.md`; `TH/TD/TR` from `@/Composables/useTableClasses`; chart colours only from `@/Utils/chartTheme` (`BRAND`, `CHART_COLORS`, `STATUS`). Indigo-dominant; no gradients on text, no glass effects; PDFs have no purple.
- **Test command** (private scratch DB avoids contention on shared `bugsaymis_test`). One-time setup, then per run:

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T mysql mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS bugsaymis_test_reports"
docker compose exec -T -e DB_DATABASE=bugsaymis_test_reports -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=REPLACE_ME"
```

  Below this is abbreviated as `TEST <filter>`.

## Review Focus

Inputs the spec implies but its tasks would not otherwise exercise, most likely first. Each has a pinned test in the owning task.

1. **Division Chief asks for another division's data via `?division_id=`**: must get zero rows, not that division's data (Task 2 `ReportScopeTest`, Task 4 controller test).
2. **Viewer with a report permission but no `reports.export`**: export returns 403 (Task 4).
3. **Report with no rows (empty DB, empty date range)**: runner, summary, chart, CSV/XLSX/PDF all succeed with an empty body (Tasks 2, 3).
4. **Employee with no `employee_profiles` row or null birth date**: Demographics shows "Not recorded"; Birthdays/Retirement skips them without error (Task 6).
5. **CSV cell starting with `=`, `+`, `-`, `@` (formula injection from a user-entered name/position)**: exported as text, not a formula (Task 3).
6. **Invalid/malicious filters** (`date_to` before `date_from`, non-integer `division_id`, unknown `format`): 422/404, never a 500 (Task 4).
7. **Born on 29 Feb**: birthday/retirement date lands on 28 Feb in non-leap years, not 1 Mar (Task 6).

## File Structure

```
config/reports.php                                              list of definition classes
database/migrations/2026_10_05_130000_create_report_center_tables.php
database/seeders/ReportCenterPermissionSeeder.php
app/Models/ReportFavorite.php, ReportRun.php
app/Services/Reports/
  ReportCategory.php         category keys, labels, permission names
  ReportDefinition.php       abstract base class (the contract)
  ReportResult.php           columns + rows + summary + chart value object
  ReportScope.php            division scoping, employee base query
  ReportRegistry.php         resolve/list definitions, visibleTo(user)
  ReportRunner.php           validate filters, run definition
  ReportFormatter.php        server-side value formatting (PDF)
  ReportExportService.php    csv / xlsx / pdf responses
  Definitions/Hr/            EmployeeHeadcountReport, DemographicsReport, NewAppointmentsReport, BirthdaysRetirementReport
  Definitions/Attendance/    DtrReport (abstract helper), DtrSummaryReport, TardinessRankingReport, AbsencesReport, OvertimeReport, WfhComplianceReport
  Definitions/Leave/         LeaveSummaryReport, LeaveBalancesReport, LeaveTurnaroundReport
  Definitions/Payroll/       PayrollCostByDivisionReport, DeductionsSummaryReport
app/Http/Controllers/Reports/ReportCenterController.php
resources/views/reports/pdf.blade.php
resources/js/Utils/reportFormat.js
resources/js/Components/Reports/{ReportFilterBar,ReportKpiRow,ReportChart,ReportTable,ExportMenu}.vue
resources/js/Pages/Reports/{Index,Show}.vue                     (Index.vue is rewritten)
resources/js/Layouts/navigation.js                              Reports group
routes/web.php                                                  replace /reports closure (~line 1292)
tests/Support/CreatesReportViewers.php
tests/Feature/Reports/*.php
```

---

### Task 1: Tables, models, permissions

**Files:**
- Create: `database/migrations/2026_10_05_130000_create_report_center_tables.php`
- Create: `app/Models/ReportFavorite.php`, `app/Models/ReportRun.php`
- Create: `database/seeders/ReportCenterPermissionSeeder.php`
- Create: `tests/Support/CreatesReportViewers.php`
- Test: `tests/Feature/Reports/ReportCenterPermissionSeederTest.php`

**Interfaces:**
- Produces: models `ReportFavorite(user_id, report_key)`, `ReportRun(user_id, report_key, filters:array, format, row_count)`; permissions `reports.view`, `reports.export`, `reports.hr`, `reports.attendance`, `reports.leave`, `reports.payroll`, `reports.all-divisions`; trait `Tests\Support\CreatesReportViewers` with `viewerWith(array $permissions, array $attrs = []): User` and `employee(array $attrs = []): User`.

- [ ] **Step 1: Write the test helper trait**

`tests/Support/CreatesReportViewers.php`:

```php
<?php

namespace Tests\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

trait CreatesReportViewers
{
    /**
     * Viewers get a non-employee account_type so they never appear in the
     * employee lists/counts the reports under test produce.
     */
    protected function viewerWith(array $permissions, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['account_type' => 'report_viewer'], $attrs));
        $role = Role::create(['name' => 'Report Test '.uniqid()]);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                ['module' => 'Reports', 'description' => $name],
            );
            $role->permissions()->attach($permission);
        }
        $user->roles()->attach($role);

        return $user;
    }

    protected function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'status'       => 'active',
            'account_type' => 'employee',
        ], $attrs));
    }
}
```

- [ ] **Step 2: Write the failing seeder test**

`tests/Feature/Reports/ReportCenterPermissionSeederTest.php`:

```php
<?php

namespace Tests\Feature\Reports;

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\ReportCenterPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportCenterPermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_permissions_and_grants_roles_idempotently(): void
    {
        $hr = Role::create(['name' => 'HR']);
        $payroll = Role::create(['name' => 'Payroll Officer']);
        $chief = Role::create(['name' => 'DivisionChief']);

        $this->seed(ReportCenterPermissionSeeder::class);
        $this->seed(ReportCenterPermissionSeeder::class); // idempotent

        foreach (['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave', 'reports.payroll', 'reports.all-divisions'] as $name) {
            $this->assertSame(1, Permission::where('name', $name)->count(), $name);
        }

        $hrPerms = $hr->fresh()->permissions->pluck('name')->all();
        $this->assertContains('reports.hr', $hrPerms);
        $this->assertContains('reports.all-divisions', $hrPerms);
        $this->assertNotContains('reports.payroll', $hrPerms);

        $payrollPerms = $payroll->fresh()->permissions->pluck('name')->all();
        $this->assertContains('reports.payroll', $payrollPerms);
        $this->assertNotContains('reports.hr', $payrollPerms);

        $chiefPerms = $chief->fresh()->permissions->pluck('name')->all();
        $this->assertContains('reports.attendance', $chiefPerms);
        $this->assertNotContains('reports.all-divisions', $chiefPerms);
        $this->assertSame(count($chiefPerms), count(array_unique($chiefPerms)));
    }
}
```

- [ ] **Step 3: Run it, expect FAIL** (`Class ...ReportCenterPermissionSeeder not found`)

Run: `TEST ReportCenterPermissionSeederTest`

- [ ] **Step 4: Migration, models, seeder**

`database/migrations/2026_10_05_130000_create_report_center_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_favorites')) {
            Schema::create('report_favorites', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('report_key', 100);
                $table->timestamps();
                $table->unique(['user_id', 'report_key']);
            });
        }

        if (! Schema::hasTable('report_runs')) {
            Schema::create('report_runs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('report_key', 100);
                $table->json('filters')->nullable();
                $table->string('format', 10)->default('view');
                $table->unsignedInteger('row_count')->default(0);
                $table->timestamps();
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_runs');
        Schema::dropIfExists('report_favorites');
    }
};
```

`app/Models/ReportFavorite.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportFavorite extends Model
{
    protected $fillable = ['user_id', 'report_key'];
}
```

`app/Models/ReportRun.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportRun extends Model
{
    protected $fillable = ['user_id', 'report_key', 'filters', 'format', 'row_count'];

    protected $casts = ['filters' => 'array'];
}
```

`database/seeders/ReportCenterPermissionSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class ReportCenterPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'reports.view'          => 'View the Report Center catalog',
        'reports.export'        => 'Export reports (PDF, Excel, CSV)',
        'reports.hr'            => 'HR & Workforce reports',
        'reports.attendance'    => 'Attendance & DTR reports',
        'reports.leave'         => 'Leave reports',
        'reports.payroll'       => 'Payroll & Finance reports',
        'reports.all-divisions' => 'See report data for all divisions',
    ];

    private const ROLE_GRANTS = [
        'HR'              => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave', 'reports.all-divisions'],
        'DivisionChief'   => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave'],
        'CID Chief'       => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave'],
        'Payroll Officer' => ['reports.view', 'reports.export', 'reports.payroll', 'reports.all-divisions'],
        'Cashier'         => ['reports.view', 'reports.export', 'reports.payroll', 'reports.all-divisions'],
        'OCD'             => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave', 'reports.payroll', 'reports.all-divisions'],
    ];

    public function run(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $name => $description) {
            $ids[$name] = Permission::firstOrCreate(
                ['name' => $name],
                ['module' => 'Reports', 'description' => $description],
            )->id;
        }

        foreach (self::ROLE_GRANTS as $roleName => $grants) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->permissions()->syncWithoutDetaching(array_map(fn ($g) => $ids[$g], $grants));
            }
        }
    }
}
```

- [ ] **Step 5: Run test, expect PASS.** `TEST ReportCenterPermissionSeederTest`

- [ ] **Step 6: Run the migration in dev, verify tables exist**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_10_05_130000_create_report_center_tables.php && php artisan db:seed --class=ReportCenterPermissionSeeder"
```
Expected: migration `DONE`; seeder completes.

- [ ] **Step 7: Commit**

```bash
git status --short && git branch --show-current
git add database/migrations/2026_10_05_130000_create_report_center_tables.php app/Models/ReportFavorite.php app/Models/ReportRun.php database/seeders/ReportCenterPermissionSeeder.php tests/Support/CreatesReportViewers.php tests/Feature/Reports/ReportCenterPermissionSeederTest.php
git commit -m "feat(reports): report center tables, models and permission seeder" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 2: Registry core (definition, scope, registry, runner)

**Files:**
- Create: `app/Services/Reports/{ReportCategory,ReportDefinition,ReportResult,ReportScope,ReportRegistry,ReportRunner}.php`, `config/reports.php`
- Test: `tests/Feature/Reports/ReportScopeTest.php`, `ReportRunnerTest.php`, `ReportRegistryContractTest.php`

**Interfaces:**
- Produces:
  - `ReportCategory::all(): array` → `['hr'=>['label'=>'HR & Workforce','permission'=>'reports.hr'], 'attendance'=>..., 'leave'=>..., 'payroll'=>...]`; constants `HR, ATTENDANCE, LEAVE, PAYROLL`.
  - `abstract class ReportDefinition`: `key(): string`, `title(): string`, `description(): string`, `category(): string` (abstract); `permission(): string` (derived from category); `usesDateRange(): bool` (default true); `filters(): array` (default `[]`, items `['name','label','type'=>'select|number','options'=>[['value','label']],'default','rules'=>[...]]`); `columns(): array` (abstract; items `['key','label','format'=>'text|int|decimal|money|date|minutes','align'=>'left|right']` — `align` optional, defaults right for numeric formats); `rows(array $filters, User $viewer): Collection` (abstract; each row an assoc array containing every column key); `summary(Collection $rows): array` (default `[]`; items `['label','value','format']`); `chart(Collection $rows): ?array` (default `null`; `['type'=>'bar'|'doughnut','labels'=>[...],'datasets'=>[['label'=>..,'data'=>[...]]]]`).
  - `ReportResult(array $columns, Collection $rows, array $summary, ?array $chart)` with `toArray(): array`.
  - `ReportScope::divisionIds(User): ?array` (null = all); `ReportScope::divisionFilter(User, ?int): ?array`; `ReportScope::employees(User, ?int): Builder` (users query, `->employees()` scope applied, division-restricted); `ReportScope::employeeIds(User, ?int): Builder` (same, `select('users.id')`, for `whereIn` subqueries).
  - `ReportRegistry::all(): array<string,ReportDefinition>`, `find(string): ?ReportDefinition`, `visibleTo(User): array`.
  - `ReportRunner::filtersFor(ReportDefinition, array $input): array` (throws `ValidationException`; always returns key `division_id` (int|null), plus `date_from`/`date_to` when `usesDateRange()`, plus each extra filter by name); `ReportRunner::run(ReportDefinition, array $filters, User): ReportResult`.

- [ ] **Step 1: Failing scope test**

`tests/Feature/Reports/ReportScopeTest.php`:

```php
<?php

namespace Tests\Feature\Reports;

use App\Models\Division;
use App\Services\Reports\ReportScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ReportScopeTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function divisions(): array
    {
        return [
            Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']),
            Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']),
        ];
    }

    public function test_all_divisions_permission_sees_everyone(): void
    {
        [$cid, $fad] = $this->divisions();
        $a = $this->employee(['division_id' => $cid->id]);
        $b = $this->employee(['division_id' => $fad->id]);
        $viewer = $this->viewerWith(['reports.hr', 'reports.all-divisions']);

        $ids = ReportScope::employees($viewer, null)->pluck('users.id')->all();

        $this->assertContains($a->id, $ids);
        $this->assertContains($b->id, $ids);
        $this->assertNull(ReportScope::divisionIds($viewer));
    }

    public function test_division_chief_sees_only_chaired_and_own_division(): void
    {
        [$cid, $fad] = $this->divisions();
        $chief = $this->viewerWith(['reports.hr'], ['division_id' => $cid->id]);
        $cid->update(['division_chief_id' => $chief->id]);
        $mine = $this->employee(['division_id' => $cid->id]);
        $other = $this->employee(['division_id' => $fad->id]);

        $ids = ReportScope::employees($chief, null)->pluck('users.id')->all();

        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_requesting_another_division_returns_nothing_for_restricted_viewer(): void
    {
        [$cid, $fad] = $this->divisions();
        $chief = $this->viewerWith(['reports.hr'], ['division_id' => $cid->id]);
        $this->employee(['division_id' => $fad->id]);

        $this->assertSame([], ReportScope::divisionFilter($chief, $fad->id));
        $this->assertCount(0, ReportScope::employees($chief, $fad->id)->get());
    }

    public function test_students_and_parents_are_not_employees(): void
    {
        $viewer = $this->viewerWith(['reports.hr', 'reports.all-divisions']);
        $student = $this->employee(['account_type' => 'student']);

        $this->assertNotContains($student->id, ReportScope::employees($viewer, null)->pluck('users.id')->all());
    }
}
```

- [ ] **Step 2: Run, expect FAIL** (`ReportScope` not found). `TEST ReportScopeTest`

- [ ] **Step 3: Implement category, definition, result, scope**

`app/Services/Reports/ReportCategory.php`:

```php
<?php

namespace App\Services\Reports;

final class ReportCategory
{
    public const HR = 'hr';
    public const ATTENDANCE = 'attendance';
    public const LEAVE = 'leave';
    public const PAYROLL = 'payroll';

    public static function all(): array
    {
        return [
            self::HR         => ['label' => 'HR & Workforce',    'permission' => 'reports.hr'],
            self::ATTENDANCE => ['label' => 'Attendance & DTR',  'permission' => 'reports.attendance'],
            self::LEAVE      => ['label' => 'Leave',             'permission' => 'reports.leave'],
            self::PAYROLL    => ['label' => 'Payroll & Finance', 'permission' => 'reports.payroll'],
        ];
    }
}
```

`app/Services/Reports/ReportDefinition.php`:

```php
<?php

namespace App\Services\Reports;

use App\Models\User;
use Illuminate\Support\Collection;

abstract class ReportDefinition
{
    abstract public function key(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** One of ReportCategory::HR|ATTENDANCE|LEAVE|PAYROLL */
    abstract public function category(): string;

    /** @return array<int,array{key:string,label:string,format:string,align?:string}> */
    abstract public function columns(): array;

    /** @return Collection<int,array<string,mixed>> each row holds every column key */
    abstract public function rows(array $filters, User $viewer): Collection;

    public function permission(): string
    {
        return ReportCategory::all()[$this->category()]['permission'];
    }

    public function usesDateRange(): bool
    {
        return true;
    }

    /** Extra filters: ['name','label','type'=>'select|number','options'=>[['value','label']],'default','rules'=>[]] */
    public function filters(): array
    {
        return [];
    }

    /** @return array<int,array{label:string,value:mixed,format:string}> */
    public function summary(Collection $rows): array
    {
        return [];
    }

    /** @return array{type:string,labels:array,datasets:array}|null */
    public function chart(Collection $rows): ?array
    {
        return null;
    }
}
```

`app/Services/Reports/ReportResult.php`:

```php
<?php

namespace App\Services\Reports;

use Illuminate\Support\Collection;

final class ReportResult
{
    public function __construct(
        public readonly array $columns,
        public readonly Collection $rows,
        public readonly array $summary,
        public readonly ?array $chart,
    ) {}

    public function toArray(): array
    {
        return [
            'columns' => $this->columns,
            'rows'    => $this->rows->values()->all(),
            'summary' => $this->summary,
            'chart'   => $this->chart,
        ];
    }
}
```

`app/Services/Reports/ReportScope.php`:

```php
<?php

namespace App\Services\Reports;

use App\Models\Division;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class ReportScope
{
    /** null = every division; otherwise the division ids the viewer may see. */
    public static function divisionIds(User $viewer): ?array
    {
        if ($viewer->hasPermission('reports.all-divisions')) {
            return null;
        }

        $ids = Division::where('division_chief_id', $viewer->id)->pluck('id')->all();
        if ($viewer->division_id) {
            $ids[] = $viewer->division_id;
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Division ids to apply for a request; [] means "match nothing". */
    public static function divisionFilter(User $viewer, ?int $requested): ?array
    {
        $allowed = self::divisionIds($viewer);

        if ($requested === null) {
            return $allowed;
        }

        return ($allowed === null || in_array($requested, $allowed, true)) ? [$requested] : [];
    }

    public static function employees(User $viewer, ?int $divisionId): Builder
    {
        $query = User::query()->employees();
        $ids = self::divisionFilter($viewer, $divisionId);

        return $ids === null ? $query : $query->whereIn('users.division_id', $ids);
    }

    public static function employeeIds(User $viewer, ?int $divisionId): Builder
    {
        return self::employees($viewer, $divisionId)->select('users.id');
    }
}
```

- [ ] **Step 4: Run scope test, expect PASS.** `TEST ReportScopeTest`

- [ ] **Step 5: Failing runner + registry tests**

`tests/Feature/Reports/ReportRunnerTest.php`:

```php
<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class FakeReport extends ReportDefinition
{
    public function key(): string { return 'fake'; }
    public function title(): string { return 'Fake'; }
    public function description(): string { return 'Fake report'; }
    public function category(): string { return ReportCategory::HR; }
    public function filters(): array
    {
        return [['name' => 'mode', 'label' => 'Mode', 'type' => 'select', 'default' => 'a', 'rules' => ['nullable', 'in:a,b'], 'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]]];
    }
    public function columns(): array { return [['key' => 'n', 'label' => 'N', 'format' => 'int']]; }
    public function rows(array $filters, User $viewer): Collection { return collect([['n' => 1], ['n' => 2]]); }
    public function summary(Collection $rows): array { return [['label' => 'Total', 'value' => $rows->sum('n'), 'format' => 'int']]; }
}

class ReportRunnerTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    public function test_defaults_are_resolved(): void
    {
        $filters = (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, []);

        $this->assertSame(now()->startOfMonth()->toDateString(), $filters['date_from']);
        $this->assertSame(now()->endOfMonth()->toDateString(), $filters['date_to']);
        $this->assertNull($filters['division_id']);
        $this->assertSame('a', $filters['mode']);
    }

    public function test_empty_strings_fall_back_to_defaults(): void
    {
        $filters = (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, ['division_id' => '', 'mode' => '']);

        $this->assertNull($filters['division_id']);
        $this->assertSame('a', $filters['mode']);
    }

    public function test_date_to_before_date_from_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, ['date_from' => '2026-05-10', 'date_to' => '2026-05-01']);
    }

    public function test_unknown_extra_filter_value_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, ['mode' => 'zzz']);
    }

    public function test_run_returns_rows_summary_and_null_chart(): void
    {
        $runner = new ReportRunner(new ReportRegistry);
        $result = $runner->run(new FakeReport, $runner->filtersFor(new FakeReport, []), $this->viewerWith(['reports.hr']));

        $this->assertCount(2, $result->toArray()['rows']);
        $this->assertSame(3, $result->summary[0]['value']);
        $this->assertNull($result->chart);
    }
}
```

`tests/Feature/Reports/ReportRegistryContractTest.php`:

```php
<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ReportRegistryContractTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private const FORMATS = ['text', 'int', 'decimal', 'money', 'date', 'minutes'];

    public function test_every_registered_report_honours_the_contract_on_an_empty_database(): void
    {
        $registry = new ReportRegistry;
        $runner = new ReportRunner($registry);
        $viewer = $this->viewerWith(['reports.hr', 'reports.attendance', 'reports.leave', 'reports.payroll', 'reports.all-divisions']);

        $keys = [];
        foreach ($registry->all() as $key => $definition) {
            $this->assertSame($key, $definition->key());
            $this->assertNotContains($key, $keys, "duplicate key {$key}");
            $keys[] = $key;
            $this->assertArrayHasKey($definition->category(), ReportCategory::all(), $key);
            $this->assertNotSame('', $definition->title());
            $this->assertNotSame('', $definition->description());
            $this->assertNotEmpty($definition->columns(), $key);
            foreach ($definition->columns() as $column) {
                $this->assertArrayHasKey('key', $column);
                $this->assertArrayHasKey('label', $column);
                $this->assertContains($column['format'], self::FORMATS, "{$key}.{$column['key']}");
            }

            $result = $runner->run($definition, $runner->filtersFor($definition, []), $viewer);
            $this->assertCount(0, $result->rows, "{$key} should be empty on an empty database");
            $this->assertIsArray($result->summary);
        }
    }

    public function test_visible_to_filters_by_category_permission(): void
    {
        $registry = new ReportRegistry;
        $leaveOnly = $this->viewerWith(['reports.leave']);

        foreach ($registry->visibleTo($leaveOnly) as $definition) {
            $this->assertSame('leave', $definition->category());
        }
    }
}
```

- [ ] **Step 6: Run both, expect FAIL** (classes missing). `TEST "ReportRunnerTest|ReportRegistryContractTest"`

- [ ] **Step 7: Implement registry, runner, config**

`config/reports.php`:

```php
<?php

// Every report available in the Report Center. One class per report.
// Add a class here and it appears in the catalog for viewers with its category permission.
return [
    'definitions' => [
        // Filled in by Tasks 6-9.
    ],
];
```

`app/Services/Reports/ReportRegistry.php`:

```php
<?php

namespace App\Services\Reports;

use App\Models\User;

final class ReportRegistry
{
    /** @var array<string,ReportDefinition>|null */
    private ?array $map = null;

    /** @return array<string,ReportDefinition> */
    public function all(): array
    {
        if ($this->map === null) {
            $this->map = [];
            foreach (config('reports.definitions', []) as $class) {
                $definition = app($class);
                $this->map[$definition->key()] = $definition;
            }
        }

        return $this->map;
    }

    public function find(string $key): ?ReportDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string,ReportDefinition> */
    public function visibleTo(User $user): array
    {
        return array_filter($this->all(), fn (ReportDefinition $d) => $user->hasPermission($d->permission()));
    }
}
```

`app/Services/Reports/ReportRunner.php`:

```php
<?php

namespace App\Services\Reports;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

final class ReportRunner
{
    public function __construct(private ReportRegistry $registry) {}

    /** @throws \Illuminate\Validation\ValidationException */
    public function filtersFor(ReportDefinition $definition, array $input): array
    {
        $rules = ['division_id' => ['nullable', 'integer', 'exists:divisions,id']];

        if ($definition->usesDateRange()) {
            $rules['date_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['date_to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'];
        }

        foreach ($definition->filters() as $filter) {
            $rules[$filter['name']] = $filter['rules'];
        }

        $valid = Validator::make($input, $rules)->validate();

        $out = [];
        if ($definition->usesDateRange()) {
            $out['date_from'] = filled($valid['date_from'] ?? null) ? $valid['date_from'] : now()->startOfMonth()->toDateString();
            $out['date_to'] = filled($valid['date_to'] ?? null) ? $valid['date_to'] : now()->endOfMonth()->toDateString();
        }
        $out['division_id'] = filled($valid['division_id'] ?? null) ? (int) $valid['division_id'] : null;

        foreach ($definition->filters() as $filter) {
            $out[$filter['name']] = filled($valid[$filter['name']] ?? null) ? $valid[$filter['name']] : ($filter['default'] ?? null);
        }

        return $out;
    }

    public function run(ReportDefinition $definition, array $filters, User $viewer): ReportResult
    {
        $rows = $definition->rows($filters, $viewer)->values();

        return new ReportResult($definition->columns(), $rows, $definition->summary($rows), $definition->chart($rows));
    }
}
```

- [ ] **Step 8: Run all three test files, expect PASS.** `TEST "ReportScopeTest|ReportRunnerTest|ReportRegistryContractTest"`

- [ ] **Step 9: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/Reports config/reports.php tests/Feature/Reports/ReportScopeTest.php tests/Feature/Reports/ReportRunnerTest.php tests/Feature/Reports/ReportRegistryContractTest.php
git commit -m "feat(reports): report registry, runner and division scoping" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 3: Exports (CSV, Excel, PDF)

**Files:**
- Create: `app/Services/Reports/ReportFormatter.php`, `app/Services/Reports/ReportExportService.php`, `resources/views/reports/pdf.blade.php`
- Test: `tests/Feature/Reports/ReportExportServiceTest.php`

**Interfaces:**
- Consumes: `ReportDefinition`, `ReportResult`, filters array, `User` (Task 2).
- Produces: `ReportFormatter::format(mixed $value, string $format): string`; `ReportExportService::csv|xlsx|pdf(ReportDefinition $def, ReportResult $result, array $filters, User $viewer): \Symfony\Component\HttpFoundation\StreamedResponse`; `ReportExportService::filename(ReportDefinition $def, string $ext): string` (`{key}_{Y-m-d}.{ext}`).

- [ ] **Step 1: Failing tests**

`tests/Feature/Reports/ReportExportServiceTest.php`:

```php
<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportFormatter;
use App\Services\Reports\ReportResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ExportFakeReport extends ReportDefinition
{
    public function key(): string { return 'export-fake'; }
    public function title(): string { return 'Export Fake'; }
    public function description(): string { return 'Fake'; }
    public function category(): string { return ReportCategory::HR; }
    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'amount', 'label' => 'Amount', 'format' => 'money'],
            ['key' => 'on', 'label' => 'On', 'format' => 'date'],
        ];
    }
    public function rows(array $filters, User $viewer): Collection { return collect(); }
}

class ReportExportServiceTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function content(\Symfony\Component\HttpFoundation\Response $response): string
    {
        return \Illuminate\Testing\TestResponse::fromBaseResponse($response)->streamedContent();
    }

    private function result(array $rows): ReportResult
    {
        return new ReportResult((new ExportFakeReport)->columns(), collect($rows), [['label' => 'Rows', 'value' => count($rows), 'format' => 'int']], null);
    }

    public function test_formatter_formats_en_ph(): void
    {
        $this->assertSame('₱1,234.50', ReportFormatter::format(1234.5, 'money'));
        $this->assertSame('1,234.50', ReportFormatter::format('1234.5', 'decimal'));
        $this->assertSame('1,234', ReportFormatter::format(1234, 'int'));
        $this->assertSame('March 5, 2026', ReportFormatter::format('2026-03-05', 'date'));
        $this->assertSame('—', ReportFormatter::format(null, 'text'));
    }

    public function test_csv_has_bom_header_and_raw_values(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $response = app(ReportExportService::class)->csv(new ExportFakeReport, $this->result([
            ['name' => 'Ana Cruz', 'amount' => 1500.5, 'on' => '2026-03-05'],
        ]), [], $viewer);

        $body = $this->content($response);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('Name,Amount,On', $body);
        $this->assertStringContainsString('Ana Cruz,1500.5,2026-03-05', $body);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }

    public function test_csv_neutralises_formula_injection(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $response = app(ReportExportService::class)->csv(new ExportFakeReport, $this->result([
            ['name' => '=HYPERLINK("http://evil")', 'amount' => -5, 'on' => '2026-03-05'],
            ['name' => '@SUM(A1)', 'amount' => 1, 'on' => '2026-03-05'],
        ]), [], $viewer);

        $body = $this->content($response);

        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringContainsString("'@SUM(A1)", $body);
        $this->assertStringContainsString(',-5,', $body); // numbers stay numbers
    }

    public function test_exports_work_with_zero_rows(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $service = app(ReportExportService::class);
        $empty = $this->result([]);

        $this->assertStringContainsString('Name,Amount,On', $this->content($service->csv(new ExportFakeReport, $empty, [], $viewer)));
        $this->assertStringStartsWith('PK', $this->content($service->xlsx(new ExportFakeReport, $empty, [], $viewer)));
        $this->assertStringStartsWith('%PDF', $this->content($service->pdf(new ExportFakeReport, $empty, [], $viewer)));
    }

    public function test_pdf_with_rows_and_filters(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $response = app(ReportExportService::class)->pdf(new ExportFakeReport, $this->result([
            ['name' => 'Ana Cruz', 'amount' => 1500.5, 'on' => '2026-03-05'],
        ]), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'division_id' => null], $viewer);

        $this->assertStringStartsWith('%PDF', $this->content($response));
        $this->assertStringContainsString('export-fake_', $response->headers->get('Content-Disposition'));
    }
}
```

- [ ] **Step 2: Run, expect FAIL.** `TEST ReportExportServiceTest`

- [ ] **Step 3: Implement formatter**

`app/Services/Reports/ReportFormatter.php`:

```php
<?php

namespace App\Services\Reports;

use Carbon\Carbon;

final class ReportFormatter
{
    public static function format(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($format) {
            'int', 'minutes' => number_format((int) round((float) $value)),
            'decimal'        => number_format((float) $value, 2),
            'money'          => '₱'.number_format((float) $value, 2),
            'date'           => Carbon::parse($value)->format('F j, Y'),
            default          => (string) $value,
        };
    }
}
```

- [ ] **Step 4: Implement export service**

`app/Services/Reports/ReportExportService.php`:

```php
<?php

namespace App\Services\Reports;

use App\Models\User;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportService
{
    public function filename(ReportDefinition $definition, string $ext): string
    {
        return $definition->key().'_'.now()->format('Y-m-d').'.'.$ext;
    }

    public function csv(ReportDefinition $definition, ReportResult $result, array $filters, User $viewer): StreamedResponse
    {
        $columns = $result->columns;

        return new StreamedResponse(function () use ($columns, $result) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it correctly
            fputcsv($out, array_column($columns, 'label'));
            foreach ($result->rows as $row) {
                fputcsv($out, array_map(fn ($c) => $this->safeCell($row[$c['key']] ?? null), $columns));
            }
            fclose($out);
        }, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($definition, 'csv').'"',
        ]);
    }

    public function xlsx(ReportDefinition $definition, ReportResult $result, array $filters, User $viewer): StreamedResponse
    {
        $columns = $result->columns;

        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->setTitle(mb_substr($definition->title(), 0, 31));
        $ws->fromArray([array_column($columns, 'label')], null, 'A1');

        $r = 2;
        foreach ($result->rows as $row) {
            $values = array_map(fn ($c) => $this->safeCell($row[$c['key']] ?? null), $columns);
            foreach ($values as $i => $value) {
                // setCellValueExplicit keeps strings as strings (no formula evaluation).
                $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1).$r;
                if (is_int($value) || is_float($value)) {
                    $ws->setCellValueExplicit($coord, $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
                } else {
                    $ws->setCellValueExplicit($coord, (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
            $r++;
        }
        $ws->getStyle('A1:'.\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, count($columns))).'1')->getFont()->setBold(true);
        foreach (range(1, max(1, count($columns))) as $i) {
            $ws->getColumnDimensionByColumn($i)->setAutoSize(true);
        }

        return new StreamedResponse(function () use ($sheet) {
            (new Xlsx($sheet))->save('php://output');
        }, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($definition, 'xlsx').'"',
        ]);
    }

    public function pdf(ReportDefinition $definition, ReportResult $result, array $filters, User $viewer): StreamedResponse
    {
        $landscape = count($result->columns) > 6;
        $suffix = $landscape ? '_landscape.jpg' : '.jpeg';
        $headerPath = public_path('images/report_header'.$suffix);
        $footerPath = public_path('images/report_footer'.$suffix);

        $marginX = 15;
        $printableMm = ($landscape ? 297 : 210) - 2 * $marginX;
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * $printableMm) + 3 : 28;
        $footerMm = $fInfo ? round(($fInfo[1] / $fInfo[0]) * $printableMm) + 3 : 28;

        $html = view('reports.pdf', [
            'definition' => $definition,
            'result'     => $result,
            'filters'    => $this->describeFilters($definition, $filters),
            'viewer'     => $viewer,
            'generated'  => now()->format('F j, Y g:i A'),
        ])->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => $landscape ? 'A4-L' : 'A4',
            'margin_left'   => $marginX,
            'margin_right'  => $marginX,
            'margin_top'    => $headerMm,
            'margin_bottom' => $footerMm + 6,
            'margin_header' => 0,
            'margin_footer' => 0,
            'tempDir'       => sys_get_temp_dir(),
        ]);
        if (is_file($headerPath)) {
            $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%;display:block;">');
        }
        $mpdf->SetHTMLFooter(
            '<div style="text-align:right;font-size:8pt;color:#64748b;">Page {PAGENO} of {nbpg}</div>'
            .(is_file($footerPath) ? '<img src="'.$footerPath.'" style="width:100%;display:block;">' : '')
        );
        $mpdf->SetTitle($definition->title());
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->Output('', 'S');

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($definition, 'pdf').'"',
        ]);
    }

    /** Prefix a quote so spreadsheet apps treat text starting with a formula character as text. */
    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }

    /** @return array<int,array{label:string,value:string}> */
    private function describeFilters(ReportDefinition $definition, array $filters): array
    {
        $lines = [];
        if ($definition->usesDateRange() && isset($filters['date_from'], $filters['date_to'])) {
            $lines[] = ['label' => 'Period', 'value' => ReportFormatter::format($filters['date_from'], 'date').' – '.ReportFormatter::format($filters['date_to'], 'date')];
        }
        if (! empty($filters['division_id'])) {
            $lines[] = ['label' => 'Division', 'value' => (string) (\App\Models\Division::find($filters['division_id'])?->division_name ?? $filters['division_id'])];
        }
        foreach ($definition->filters() as $filter) {
            $value = $filters[$filter['name']] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $label = collect($filter['options'] ?? [])->firstWhere('value', $value)['label'] ?? $value;
            $lines[] = ['label' => $filter['label'], 'value' => (string) $label];
        }

        return $lines;
    }
}
```

`resources/views/reports/pdf.blade.php`:

```blade
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #0f172a; }
  h1 { font-size: 14pt; margin: 0 0 2mm 0; color: #0f172a; }
  .meta { font-size: 8.5pt; color: #475569; margin-bottom: 1mm; }
  .kpis { margin: 3mm 0; }
  .kpi { display: inline-block; margin-right: 8mm; }
  .kpi .v { font-size: 12pt; font-weight: bold; }
  .kpi .l { font-size: 7.5pt; color: #64748b; text-transform: uppercase; }
  table { width: 100%; border-collapse: collapse; margin-top: 3mm; }
  th { background: #f1f5f9; text-align: left; font-size: 8pt; text-transform: uppercase; padding: 2mm; border-bottom: 0.4mm solid #94a3b8; }
  td { padding: 1.6mm 2mm; border-bottom: 0.2mm solid #e2e8f0; vertical-align: top; }
  .r { text-align: right; }
  .sign { margin-top: 14mm; width: 100%; }
  .sign td { border: 0; width: 50%; padding-top: 10mm; }
  .line { border-top: 0.3mm solid #0f172a; width: 60mm; padding-top: 1mm; font-size: 8pt; }
</style>
</head>
<body>
<h1>{{ $definition->title() }}</h1>
@foreach ($filters as $f)
  <div class="meta"><strong>{{ $f['label'] }}:</strong> {{ $f['value'] }}</div>
@endforeach
<div class="meta">Generated {{ $generated }} by {{ $viewer->name }}</div>

@if (count($result->summary))
<div class="kpis">
  @foreach ($result->summary as $kpi)
    <span class="kpi"><div class="v">{{ \App\Services\Reports\ReportFormatter::format($kpi['value'], $kpi['format']) }}</div><div class="l">{{ $kpi['label'] }}</div></span>
  @endforeach
</div>
@endif

<table>
  <thead>
    <tr>
      @foreach ($result->columns as $c)
        <th class="{{ in_array($c['format'], ['int','decimal','money','minutes']) ? 'r' : '' }}">{{ $c['label'] }}</th>
      @endforeach
    </tr>
  </thead>
  <tbody>
    @forelse ($result->rows as $row)
      <tr>
        @foreach ($result->columns as $c)
          <td class="{{ in_array($c['format'], ['int','decimal','money','minutes']) ? 'r' : '' }}">{{ \App\Services\Reports\ReportFormatter::format($row[$c['key']] ?? null, $c['format']) }}</td>
        @endforeach
      </tr>
    @empty
      <tr><td colspan="{{ count($result->columns) }}" style="text-align:center;color:#64748b;">No records for the selected filters.</td></tr>
    @endforelse
  </tbody>
</table>

<table class="sign">
  <tr>
    <td><div class="line">Prepared by</div></td>
    <td><div class="line">Noted by</div></td>
  </tr>
</table>
</body>
</html>
```

- [ ] **Step 5: Run, expect PASS.** `TEST ReportExportServiceTest`
  If the landscape header image fails to load the test still passes (guarded with `is_file`); eyeball one real PDF in Task 10.

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/Reports/ReportFormatter.php app/Services/Reports/ReportExportService.php resources/views/reports/pdf.blade.php tests/Feature/Reports/ReportExportServiceTest.php
git commit -m "feat(reports): CSV, Excel and PDF export service" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 4: Controller and routes

**Files:**
- Create: `app/Http/Controllers/Reports/ReportCenterController.php`
- Modify: `routes/web.php:1291-1295` (replace the `/reports` closure group; keep `reports.audit_logs`)
- Test: `tests/Feature/Reports/ReportCenterControllerTest.php`

**Interfaces:**
- Consumes: `ReportRegistry`, `ReportRunner`, `ReportExportService`, `ReportScope`, `ReportFavorite`, `ReportRun`, `AuditLogger::log(array)`.
- Produces: routes `reports.index` (GET `/reports`), `reports.show` (GET `/reports/view/{key}`), `reports.export` (GET `/reports/view/{key}/export/{format}`, `format` ∈ csv|xlsx|pdf), `reports.favorite` (POST `/reports/view/{key}/favorite`). Inertia props for `Reports/Index`: `categories: [{key,label}]`, `reports: [{key,title,description,category,category_label}]`, `favorites: string[]`, `recent: string[]`. For `Reports/Show`: `report: {key,title,description,category,category_label,usesDateRange,filters:[...]}`, `filters: {...}`, `filterErrors: {}`, `result: {columns,rows,summary,chart}`, `divisions: [{id,division_name,acronym}]`, `isFavorite: bool`, `canExport: bool`.

- [ ] **Step 1: Failing feature tests**

These tests register a fake definition through config so they do not depend on Tasks 6–9.

`tests/Feature/Reports/ReportCenterControllerTest.php`:

```php
<?php

namespace Tests\Feature\Reports;

use App\Models\AuditLog;
use App\Models\Division;
use App\Models\ReportFavorite;
use App\Models\ReportRun;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ControllerFakeReport extends ReportDefinition
{
    public function key(): string { return 'ctl-fake'; }
    public function title(): string { return 'Controller Fake'; }
    public function description(): string { return 'Fake'; }
    public function category(): string { return ReportCategory::HR; }
    public function columns(): array { return [['key' => 'name', 'label' => 'Name', 'format' => 'text']]; }
    public function rows(array $filters, User $viewer): Collection
    {
        return ReportScope::employees($viewer, $filters['division_id'])->orderBy('users.name')->get()
            ->map(fn (User $u) => ['name' => $u->name]);
    }
}

class ReportCenterControllerTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['reports.definitions' => [ControllerFakeReport::class]]);
    }

    private function hrViewer(array $extra = []): User
    {
        return $this->viewerWith(array_merge(['reports.view', 'reports.hr', 'reports.all-divisions', 'reports.export'], $extra));
    }

    public function test_catalog_lists_only_permitted_reports(): void
    {
        $this->actingAs($this->hrViewer())->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/Index')->has('reports', 1)->where('reports.0.key', 'ctl-fake'));

        $leaveOnly = $this->viewerWith(['reports.view', 'reports.leave']);
        $this->actingAs($leaveOnly)->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('reports', 0));
    }

    public function test_catalog_requires_a_report_permission(): void
    {
        $this->actingAs($this->employee())->get(route('reports.index'))->assertForbidden();
    }

    public function test_show_renders_result_and_records_a_run(): void
    {
        $viewer = $this->hrViewer();
        $this->employee(['name' => 'Ana Cruz']);

        $this->actingAs($viewer)->get(route('reports.show', 'ctl-fake'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/Show')
                ->where('report.key', 'ctl-fake')
                ->where('canExport', true)
                ->has('result.rows'));

        $this->assertDatabaseHas('report_runs', ['user_id' => $viewer->id, 'report_key' => 'ctl-fake', 'format' => 'view']);
    }

    public function test_show_forbidden_without_category_permission_and_404_for_unknown(): void
    {
        $leaveOnly = $this->viewerWith(['reports.view', 'reports.leave']);

        $this->actingAs($leaveOnly)->get(route('reports.show', 'ctl-fake'))->assertForbidden();
        $this->actingAs($this->hrViewer())->get(route('reports.show', 'nope'))->assertNotFound();
    }

    public function test_invalid_filters_fall_back_to_defaults_with_errors_shown(): void
    {
        $this->actingAs($this->hrViewer())
            ->get(route('reports.show', ['key' => 'ctl-fake', 'date_from' => '2026-05-10', 'date_to' => '2026-05-01']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('filterErrors.date_to'));
    }

    public function test_division_chief_cannot_read_another_division_by_query_string(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']);
        $chief = $this->viewerWith(['reports.view', 'reports.hr'], ['division_id' => $cid->id]);
        $this->employee(['division_id' => $fad->id, 'name' => 'Other Division Person']);

        $this->actingAs($chief)->get(route('reports.show', ['key' => 'ctl-fake', 'division_id' => $fad->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('result.rows', 0));
    }

    public function test_export_requires_export_permission(): void
    {
        $noExport = $this->viewerWith(['reports.view', 'reports.hr']);

        $this->actingAs($noExport)->get(route('reports.export', ['key' => 'ctl-fake', 'format' => 'csv']))->assertForbidden();
    }

    public function test_export_streams_file_writes_audit_log_and_run(): void
    {
        $viewer = $this->hrViewer();
        $this->employee(['name' => 'Ana Cruz']);

        $response = $this->actingAs($viewer)->get(route('reports.export', ['key' => 'ctl-fake', 'format' => 'csv']));

        $response->assertOk();
        $this->assertStringContainsString('Ana Cruz', $response->streamedContent());
        $log = AuditLog::where('action', 'report.exported')->first();
        $this->assertNotNull($log);
        $this->assertSame('ctl-fake', $log->new_values['report']);
        $this->assertSame('csv', $log->new_values['format']);
        $this->assertDatabaseHas('report_runs', ['user_id' => $viewer->id, 'format' => 'csv']);
    }

    public function test_export_rejects_unknown_format_and_bad_filters(): void
    {
        $viewer = $this->hrViewer();

        $this->actingAs($viewer)->get('/reports/view/ctl-fake/export/exe')->assertNotFound();
        $this->actingAs($viewer)->get(route('reports.export', ['key' => 'ctl-fake', 'format' => 'csv', 'division_id' => 'abc']))
            ->assertSessionHasErrors('division_id');
    }

    public function test_favorite_toggles(): void
    {
        $viewer = $this->hrViewer();

        $this->actingAs($viewer)->post(route('reports.favorite', 'ctl-fake'))->assertRedirect();
        $this->assertSame(1, ReportFavorite::where('user_id', $viewer->id)->count());

        $this->actingAs($viewer)->post(route('reports.favorite', 'ctl-fake'))->assertRedirect();
        $this->assertSame(0, ReportFavorite::where('user_id', $viewer->id)->count());
    }

    public function test_audit_logs_route_is_unchanged(): void
    {
        $this->assertSame('/reports/audit-logs', route('reports.audit_logs', [], false));
    }
}
```

- [ ] **Step 2: Run, expect FAIL** (`Route [reports.show] not defined`). `TEST ReportCenterControllerTest`

- [ ] **Step 3: Controller**

`app/Http/Controllers/Reports/ReportCenterController.php`:

```php
<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\ReportFavorite;
use App\Models\ReportRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportScope;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ReportCenterController extends Controller
{
    public function __construct(
        private ReportRegistry $registry,
        private ReportRunner $runner,
        private ReportExportService $exports,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        $recent = ReportRun::where('user_id', $user->id)->where('format', 'view')
            ->latest('id')->limit(30)->pluck('report_key')->unique()->take(6)->values()->all();

        return Inertia::render('Reports/Index', [
            'categories' => collect(ReportCategory::all())->map(fn ($c, $key) => ['key' => $key, 'label' => $c['label']])->values(),
            'reports'    => collect($this->registry->visibleTo($user))->map(fn ($d) => $this->card($d))->values(),
            'favorites'  => ReportFavorite::where('user_id', $user->id)->pluck('report_key')->all(),
            'recent'     => $recent,
        ]);
    }

    public function show(Request $request, string $key)
    {
        $user = $request->user();
        $definition = $this->resolve($user, $key);

        $filterErrors = (object) [];
        try {
            $filters = $this->runner->filtersFor($definition, $request->query());
        } catch (ValidationException $e) {
            $filters = $this->runner->filtersFor($definition, []);
            $filterErrors = $e->errors();
        }

        $result = $this->runner->run($definition, $filters, $user);
        $this->recordRun($user, $definition, $filters, 'view', $result->rows->count());

        $allowed = ReportScope::divisionIds($user);

        return Inertia::render('Reports/Show', [
            'report'       => $this->card($definition) + [
                'usesDateRange' => $definition->usesDateRange(),
                'filters'       => $definition->filters(),
            ],
            'filters'      => $filters,
            'filterErrors' => $filterErrors,
            'result'       => $result->toArray(),
            'divisions'    => Division::query()->where('status', 'active')
                ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
                ->orderBy('division_name')->get(['id', 'division_name', 'acronym']),
            'isFavorite'   => ReportFavorite::where('user_id', $user->id)->where('report_key', $key)->exists(),
            'canExport'    => $user->hasPermission('reports.export'),
        ]);
    }

    public function export(Request $request, string $key, string $format)
    {
        $user = $request->user();
        $definition = $this->resolve($user, $key);
        abort_unless($user->hasPermission('reports.export'), 403);

        $filters = $this->runner->filtersFor($definition, $request->query());
        $result = $this->runner->run($definition, $filters, $user);

        AuditLogger::log([
            'action'         => 'report.exported',
            'auditable_type' => 'Report',
            'new_values'     => ['report' => $key, 'format' => $format, 'filters' => $filters, 'row_count' => $result->rows->count()],
        ]);
        $this->recordRun($user, $definition, $filters, $format, $result->rows->count());

        return $this->exports->{$format}($definition, $result, $filters, $user);
    }

    public function favorite(Request $request, string $key)
    {
        $user = $request->user();
        $this->resolve($user, $key);

        $existing = ReportFavorite::where('user_id', $user->id)->where('report_key', $key);
        if ($existing->exists()) {
            $existing->delete();
        } else {
            ReportFavorite::create(['user_id' => $user->id, 'report_key' => $key]);
        }

        return back();
    }

    private function resolve(User $user, string $key): ReportDefinition
    {
        $definition = $this->registry->find($key);
        abort_if($definition === null, 404);
        abort_unless($user->hasPermission($definition->permission()), 403);

        return $definition;
    }

    private function card(ReportDefinition $definition): array
    {
        return [
            'key'            => $definition->key(),
            'title'          => $definition->title(),
            'description'    => $definition->description(),
            'category'       => $definition->category(),
            'category_label' => ReportCategory::all()[$definition->category()]['label'],
        ];
    }

    private function recordRun(User $user, ReportDefinition $definition, array $filters, string $format, int $rows): void
    {
        ReportRun::create([
            'user_id'    => $user->id,
            'report_key' => $definition->key(),
            'filters'    => $filters,
            'format'     => $format,
            'row_count'  => $rows,
        ]);
    }
}
```

- [ ] **Step 4: Routes.** In `routes/web.php`, replace this block (currently ~lines 1291–1295):

```php
    // Reports — same reason, split out of the users.view group.
    Route::middleware('permission:reports.view')->group(function () {
        Route::get('/reports', fn () => Inertia::render('Reports/Index'))->name('reports.index');
    });
    Route::get('/reports/audit-logs', ...
```

with (keep the existing `reports.audit_logs` line exactly as it is after the new block):

```php
    // Report Center — catalog needs any report permission; each report enforces its own category permission.
    Route::middleware('permission:reports.view|reports.hr|reports.attendance|reports.leave|reports.payroll')->group(function () {
        Route::get('/reports', [\App\Http\Controllers\Reports\ReportCenterController::class, 'index'])->name('reports.index');
        Route::get('/reports/view/{key}', [\App\Http\Controllers\Reports\ReportCenterController::class, 'show'])->name('reports.show');
        Route::get('/reports/view/{key}/export/{format}', [\App\Http\Controllers\Reports\ReportCenterController::class, 'export'])
            ->whereIn('format', ['csv', 'xlsx', 'pdf'])->name('reports.export');
        Route::post('/reports/view/{key}/favorite', [\App\Http\Controllers\Reports\ReportCenterController::class, 'favorite'])->name('reports.favorite');
    });
```

- [ ] **Step 5: Run, expect PASS.** `TEST ReportCenterControllerTest`
  If `test_catalog_requires_a_report_permission` returns a redirect instead of 403, read `app/Http/Middleware/CheckPermission.php::deny()` and assert its real behaviour (it is the project's own denial path); do not change the middleware.

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add app/Http/Controllers/Reports/ReportCenterController.php routes/web.php tests/Feature/Reports/ReportCenterControllerTest.php
git commit -m "feat(reports): report center controller and routes" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 5: Frontend (catalog, report page, components, sidebar)

**Files:**
- Create: `resources/js/Utils/reportFormat.js`
- Create: `resources/js/Components/Reports/{ReportFilterBar,ReportKpiRow,ReportChart,ReportTable,ExportMenu}.vue`
- Create: `resources/js/Pages/Reports/Show.vue`
- Rewrite: `resources/js/Pages/Reports/Index.vue`
- Modify: `resources/js/Layouts/navigation.js:2352-2377`
- Regenerate: `resources/js/ziggy.js`

**Interfaces:**
- Consumes: Inertia props from Task 4; routes `reports.index|show|export|favorite`; `TH, TD, TR` from `@/Composables/useTableClasses`; `BRAND, CHART_COLORS` from `@/Utils/chartTheme`; `AppPageHeader`, `AppTable`, `AppCard`, `EmptyState`, `PaginationControl`, `AppButton` (existing components).
- Produces: `formatReportValue(value, format): string` in `reportFormat.js`.

No automated Vue tests exist for pages in this repo; verification is the Vite build plus the manual checklist in Task 10.

- [ ] **Step 1: Format util** — `resources/js/Utils/reportFormat.js`

```js
const MONEY = { minimumFractionDigits: 2, maximumFractionDigits: 2 }

export const NUMERIC_FORMATS = ['int', 'decimal', 'money', 'minutes']

export function formatReportValue(value, format) {
  if (value === null || value === undefined || value === '') return '—'
  switch (format) {
    case 'int':
    case 'minutes':
      return Math.round(Number(value)).toLocaleString('en-PH')
    case 'decimal':
      return Number(value).toLocaleString('en-PH', MONEY)
    case 'money':
      return '₱' + Number(value).toLocaleString('en-PH', MONEY)
    case 'date': {
      const v = String(value)
      const d = new Date(v.length === 10 ? v + 'T00:00:00' : v)
      return isNaN(d) ? v : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
    }
    default:
      return String(value)
  }
}
```

- [ ] **Step 2: `ReportKpiRow.vue`**

```vue
<script setup>
import { formatReportValue } from '@/Utils/reportFormat'

defineProps({ items: { type: Array, default: () => [] } })
</script>

<template>
  <div v-if="items.length" class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
    <div v-for="kpi in items" :key="kpi.label" class="rounded-2xl bg-white px-4 py-3 shadow-sm ring-1 ring-slate-200/70">
      <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ kpi.label }}</p>
      <p class="mt-1 font-heading text-2xl font-semibold text-slate-900">{{ formatReportValue(kpi.value, kpi.format) }}</p>
    </div>
  </div>
</template>
```

- [ ] **Step 3: `ReportChart.vue`**

```vue
<script setup>
import { computed } from 'vue'
import { Bar, Doughnut } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend } from 'chart.js'
import { BRAND, CHART_COLORS, seriesColor } from '@/Utils/chartTheme'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend)

const props = defineProps({ chart: { type: Object, required: true } })

const isDoughnut = computed(() => props.chart.type === 'doughnut')

const data = computed(() => ({
  labels: props.chart.labels,
  datasets: props.chart.datasets.map((ds, i) => ({
    label: ds.label,
    data: ds.data,
    backgroundColor: isDoughnut.value ? ds.data.map((_, j) => seriesColor(j)) : (i === 0 ? BRAND : CHART_COLORS[i % CHART_COLORS.length]),
    borderRadius: isDoughnut.value ? 0 : 6,
    maxBarThickness: 36,
  })),
}))

const options = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  plugins: { legend: { display: isDoughnut.value || props.chart.datasets.length > 1, position: 'bottom' } },
  scales: isDoughnut.value ? {} : { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false } } },
}))
</script>

<template>
  <div class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
    <div class="h-64">
      <Doughnut v-if="isDoughnut" :data="data" :options="options" />
      <Bar v-else :data="data" :options="options" />
    </div>
  </div>
</template>
```

- [ ] **Step 4: `ReportTable.vue`** (local pagination, per CLAUDE.md pattern)

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { TH, TH_END, TD, TR } from '@/Composables/useTableClasses'
import { formatReportValue, NUMERIC_FORMATS } from '@/Utils/reportFormat'

const props = defineProps({
  columns: { type: Array, required: true },
  rows: { type: Array, required: true },
})

const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(props.rows.length / PER_PAGE)))
const displayed = computed(() => props.rows.slice((currentPage.value - 1) * PER_PAGE, currentPage.value * PER_PAGE))

watch(() => props.rows, () => { currentPage.value = 1 })

const isNumeric = (col) => (col.align ? col.align === 'right' : NUMERIC_FORMATS.includes(col.format))
</script>

<template>
  <AppTable :is-empty="!rows.length" :skeleton-cols="columns.length">
    <template #head>
      <th v-for="col in columns" :key="col.key" :class="isNumeric(col) ? TH_END : TH">{{ col.label }}</th>
    </template>
    <tr v-for="(row, i) in displayed" :key="i" :class="TR">
      <td v-for="col in columns" :key="col.key" :class="[TD, isNumeric(col) ? 'text-right tabular-nums' : '']">
        {{ formatReportValue(row[col.key], col.format) }}
      </td>
    </tr>
    <template #empty>
      <EmptyState title="No records for the selected filters" subtitle="Try widening the date range or clearing a filter." />
    </template>
    <template #footer>
      <div class="flex items-center justify-between px-4 py-3">
        <span class="text-xs text-slate-500">{{ rows.length.toLocaleString('en-PH') }} record{{ rows.length === 1 ? '' : 's' }}</span>
        <PaginationControl v-if="totalPages > 1" :current-page="currentPage" :total-pages="totalPages" @prev="currentPage--" @next="currentPage++" />
      </div>
    </template>
  </AppTable>
</template>
```

- [ ] **Step 5: `ExportMenu.vue`** (plain links so downloads are normal browser navigations)

```vue
<script setup>
import { computed } from 'vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  reportKey: { type: String, required: true },
  filters: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})

const query = computed(() => {
  const params = {}
  Object.entries(props.filters).forEach(([k, v]) => { if (v !== null && v !== '') params[k] = v })
  return params
})
const href = (format) => route('reports.export', { key: props.reportKey, format, ...query.value })
const BTN = 'inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50'
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <template v-for="f in [{ k: 'pdf', l: 'PDF' }, { k: 'xlsx', l: 'Excel' }, { k: 'csv', l: 'CSV' }]" :key="f.k">
      <span v-if="disabled" :class="[BTN, 'cursor-not-allowed opacity-50']"><ArrowDownTrayIcon class="h-4 w-4" />{{ f.l }}</span>
      <a v-else :href="href(f.k)" :class="BTN" :target="f.k === 'pdf' ? '_blank' : undefined"><ArrowDownTrayIcon class="h-4 w-4" />{{ f.l }}</a>
    </template>
  </div>
</template>
```

- [ ] **Step 6: `ReportFilterBar.vue`**

```vue
<script setup>
import { reactive, watch } from 'vue'

const props = defineProps({
  report: { type: Object, required: true },
  filters: { type: Object, required: true },
  divisions: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['apply'])

const form = reactive({ ...props.filters })
// Extra filters default to null server-side; selects need '' to match the blank option.
const normalise = () => (props.report.filters || []).forEach((f) => { if (form[f.name] === null || form[f.name] === undefined) form[f.name] = '' })
normalise()
watch(() => props.filters, (f) => { Object.assign(form, f); normalise() })

const INPUT = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const iso = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10)

function preset(kind) {
  const now = new Date()
  const y = now.getFullYear(), m = now.getMonth()
  let from, to
  if (kind === 'this-month') { from = new Date(y, m, 1); to = new Date(y, m + 1, 0) }
  else if (kind === 'last-month') { from = new Date(y, m - 1, 1); to = new Date(y, m, 0) }
  else if (kind === 'this-quarter') { const q = Math.floor(m / 3) * 3; from = new Date(y, q, 1); to = new Date(y, q + 3, 0) }
  else { from = new Date(y, 0, 1); to = new Date(y, 11, 31) }
  form.date_from = iso(from)
  form.date_to = iso(to)
  emit('apply', { ...form })
}

const firstError = (name) => (props.errors?.[name] || [])[0]
</script>

<template>
  <form class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70" @submit.prevent="emit('apply', { ...form })">
    <div v-if="report.usesDateRange" class="mb-3 flex flex-wrap gap-2">
      <button v-for="p in [['this-month','This month'],['last-month','Last month'],['this-quarter','This quarter'],['this-year','This year']]" :key="p[0]"
        type="button" class="rounded-full border border-slate-200 px-3 py-1 text-xs font-medium text-slate-600 hover:border-indigo-300 hover:text-indigo-700" @click="preset(p[0])">{{ p[1] }}</button>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <template v-if="report.usesDateRange">
        <label class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">From</span>
          <input v-model="form.date_from" type="date" :class="INPUT" />
          <span v-if="firstError('date_from')" class="text-xs text-red-600">{{ firstError('date_from') }}</span></label>
        <label class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">To</span>
          <input v-model="form.date_to" type="date" :class="INPUT" />
          <span v-if="firstError('date_to')" class="text-xs text-red-600">{{ firstError('date_to') }}</span></label>
      </template>

      <label class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Division</span>
        <select v-model="form.division_id" :class="INPUT">
          <option :value="null">All divisions</option>
          <option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.acronym || d.division_name }} — {{ d.division_name }}</option>
        </select></label>

      <label v-for="f in report.filters" :key="f.name" class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">{{ f.label }}</span>
        <select v-if="f.type === 'select'" v-model="form[f.name]" :class="INPUT">
          <option v-for="o in f.options" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
        <input v-else v-model="form[f.name]" type="number" :class="INPUT" />
        <span v-if="firstError(f.name)" class="text-xs text-red-600">{{ firstError(f.name) }}</span></label>
    </div>

    <div class="mt-4 flex justify-end">
      <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Apply filters</button>
    </div>
  </form>
</template>
```

Note: `<select v-model>` with `:value="null"` yields `null` for "All divisions" and numbers for ids, matching the backend's integer validation. Select option `value`s for extra filters are sent as-is (strings), which the backend `in:` rules accept.

- [ ] **Step 7: `Show.vue`**

```vue
<script setup>
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import ReportFilterBar from '@/Components/Reports/ReportFilterBar.vue'
import ReportKpiRow from '@/Components/Reports/ReportKpiRow.vue'
import ReportChart from '@/Components/Reports/ReportChart.vue'
import ReportTable from '@/Components/Reports/ReportTable.vue'
import ExportMenu from '@/Components/Reports/ExportMenu.vue'
import { StarIcon } from '@heroicons/vue/24/outline'
import { StarIcon as StarSolid } from '@heroicons/vue/24/solid'

const props = defineProps({
  report: Object, filters: Object, filterErrors: { type: [Object, Array], default: () => ({}) },
  result: Object, divisions: Array, isFavorite: Boolean, canExport: Boolean,
})

function apply(f) {
  const params = {}
  Object.entries(f).forEach(([k, v]) => { if (v !== null && v !== '') params[k] = v })
  router.get(route('reports.show', props.report.key), params, {
    preserveState: true, preserveScroll: true, only: ['filters', 'result', 'filterErrors'],
  })
}

const toggleFavorite = () => router.post(route('reports.favorite', props.report.key), {}, { preserveScroll: true, only: ['isFavorite'] })
</script>

<template>
  <Head :title="report.title" />
  <AdminLayout :title="report.title">
    <div>
      <AppPageHeader
        :title="report.title"
        :subtitle="report.description"
        :breadcrumb="[{ label: 'Report Center', href: route('reports.index') }, { label: report.category_label }]"
      >
        <template #actions>
          <button type="button" class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-amber-500" :title="isFavorite ? 'Remove from favorites' : 'Add to favorites'" @click="toggleFavorite">
            <component :is="isFavorite ? StarSolid : StarIcon" class="h-5 w-5" :class="isFavorite ? 'text-amber-500' : ''" />
          </button>
          <ExportMenu :report-key="report.key" :filters="filters" :disabled="!canExport || !result.rows.length" />
        </template>
      </AppPageHeader>

      <ReportFilterBar :report="report" :filters="filters" :divisions="divisions" :errors="filterErrors" @apply="apply" />
      <ReportKpiRow :items="result.summary" />
      <ReportChart v-if="result.chart && result.rows.length" :chart="result.chart" />
      <ReportTable :columns="result.columns" :rows="result.rows" />
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 8: Rewrite `Index.vue`** (catalog)

```vue
<script setup>
import { ref, computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { MagnifyingGlassIcon, ChartBarIcon, StarIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  categories: { type: Array, default: () => [] },
  reports: { type: Array, default: () => [] },
  favorites: { type: Array, default: () => [] },
  recent: { type: Array, default: () => [] },
})

const search = ref('')
const category = ref('all')

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.reports.filter((r) =>
    (category.value === 'all' || r.category === category.value) &&
    (!q || r.title.toLowerCase().includes(q) || r.description.toLowerCase().includes(q)))
})
const grouped = computed(() => props.categories
  .map((c) => ({ ...c, items: filtered.value.filter((r) => r.category === c.key) }))
  .filter((c) => c.items.length))
const byKey = computed(() => Object.fromEntries(props.reports.map((r) => [r.key, r])))
const pinned = computed(() => props.favorites.map((k) => byKey.value[k]).filter(Boolean))
const recents = computed(() => props.recent.map((k) => byKey.value[k]).filter(Boolean))
const showShortcuts = computed(() => !search.value && category.value === 'all')
</script>

<template>
  <Head title="Report Center" />
  <AdminLayout title="Report Center">
    <div>
      <AppPageHeader title="Report Center" subtitle="Generate, review and export reports across HR, attendance, leave and payroll" />

      <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center">
        <div class="relative flex-1">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="search" type="text" placeholder="Search reports…"
            class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
        <div class="flex flex-wrap gap-2">
          <button v-for="c in [{ key: 'all', label: 'All' }, ...categories]" :key="c.key" type="button"
            :class="['rounded-full border px-3 py-1.5 text-xs font-medium', category === c.key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-indigo-300']"
            @click="category = c.key">{{ c.label }}</button>
        </div>
      </div>

      <template v-if="showShortcuts">
        <section v-if="pinned.length" class="mb-6">
          <h2 class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500"><StarIcon class="h-4 w-4" /> Favorites</h2>
          <div class="flex flex-wrap gap-2">
            <Link v-for="r in pinned" :key="r.key" :href="route('reports.show', r.key)" class="rounded-lg bg-white px-3 py-2 text-sm text-slate-700 shadow-sm ring-1 ring-slate-200/70 hover:ring-indigo-300">{{ r.title }}</Link>
          </div>
        </section>
        <section v-if="recents.length" class="mb-6">
          <h2 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Recently viewed</h2>
          <div class="flex flex-wrap gap-2">
            <Link v-for="r in recents" :key="r.key" :href="route('reports.show', r.key)" class="rounded-lg bg-white px-3 py-2 text-sm text-slate-700 shadow-sm ring-1 ring-slate-200/70 hover:ring-indigo-300">{{ r.title }}</Link>
          </div>
        </section>
      </template>

      <div v-if="!grouped.length" class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <EmptyState title="No reports match" subtitle="Try a different search or category." />
      </div>

      <section v-for="c in grouped" :key="c.key" class="mb-8">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ c.label }}</h2>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <Link v-for="r in c.items" :key="r.key" :href="route('reports.show', r.key)"
            class="group rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70 transition hover:ring-indigo-300">
            <div class="flex items-start gap-3">
              <span class="rounded-lg bg-indigo-50 p-2 text-indigo-600"><ChartBarIcon class="h-5 w-5" /></span>
              <div>
                <p class="text-sm font-semibold text-slate-900">{{ r.title }}</p>
                <p class="mt-0.5 text-sm text-slate-500">{{ r.description }}</p>
              </div>
            </div>
          </Link>
        </div>
      </section>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 9: Sidebar.** In `resources/js/Layouts/navigation.js` change the Reports section/group (currently `roles: ["Administrator","Faculty","Staff"]` and child "Monthly Reports"):

```js
  {
    type: "section",
    label: "Reports",
    permissions: ["reports.view", "reports.hr", "reports.attendance", "reports.leave", "reports.payroll", "roles.assign"],
  },
  {
    label: "Reports",
    icon: DocumentTextIcon,
    permissions: ["reports.view", "reports.hr", "reports.attendance", "reports.leave", "reports.payroll", "roles.assign"],
    children: [
      {
        label: "Report Center",
        routeName: "reports.index",
        href: route("reports.index"),
        icon: ChartBarIcon,
        permissions: ["reports.view", "reports.hr", "reports.attendance", "reports.leave", "reports.payroll"],
      },
      {
        label: "Audit Logs",
        routeName: "reports.audit_logs",
        href: route("reports.audit_logs"),
        icon: DocumentTextIcon,
        permissions: ["roles.assign"],
      },
    ],
  },
```
Per the file header, `permissions` wins over `roles` when both exist, so removing `roles` is sufficient.

- [ ] **Step 10: Regenerate Ziggy and build**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && php artisan ziggy:generate resources/js/ziggy.js"
cd src/bugsaymis && git diff --stat resources/js/ziggy.js
```
Expected: only the four `reports.*` routes added/changed in the diff. If the diff is large and unrelated (other sessions' routes), regenerate anyway only if `git stash`-free; otherwise hand-add the four route entries in the same format as neighbours.

Build: use the `build` skill (`/build`). Expected: Vite build succeeds with no errors.

- [ ] **Step 11: Commit**

```bash
git status --short && git branch --show-current
git add resources/js/Utils/reportFormat.js resources/js/Components/Reports resources/js/Pages/Reports/Index.vue resources/js/Pages/Reports/Show.vue resources/js/Layouts/navigation.js resources/js/ziggy.js
git commit -m "feat(reports): report center catalog, report page and sidebar" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 6: HR & Workforce reports (reports 1-4)

**Files:**
- Create: `app/Services/Reports/Definitions/Hr/{EmployeeHeadcountReport,DemographicsReport,NewAppointmentsReport,BirthdaysRetirementReport}.php`
- Modify: `config/reports.php`
- Test: `tests/Feature/Reports/Definitions/HrReportsTest.php`

**Interfaces:**
- Consumes: `ReportDefinition`, `ReportCategory::HR`, `ReportScope::employees|employeeIds`, `ReportRunner::filtersFor|run`; models `User` (`division()` relation, columns `employee_no, position, emp_category, status, sex`), `EmployeeProfile` (`date_of_birth, civil_status, date_original_appointment`).
- Produces: keys `hr-employee-headcount`, `hr-demographics`, `hr-new-appointments`, `hr-birthdays-retirement`.

- [ ] **Step 1: Failing tests**

`tests/Feature/Reports/Definitions/HrReportsTest.php`:

```php
<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\Division;
use App\Models\HR\EmployeeProfile;
use App\Models\User;
use App\Services\Reports\Definitions\Hr\BirthdaysRetirementReport;
use App\Services\Reports\Definitions\Hr\DemographicsReport;
use App\Services\Reports\Definitions\Hr\EmployeeHeadcountReport;
use App\Services\Reports\Definitions\Hr\NewAppointmentsReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class HrReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function run(ReportDefinition $definition, array $input = [], ?User $viewer = null): ReportResult
    {
        $viewer ??= $this->viewerWith(['reports.hr', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, $input), $viewer);
    }

    private function division(string $name): Division
    {
        return Division::create(['division_name' => $name, 'acronym' => strtoupper(substr($name, 0, 3)), 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── 1. Headcount ─────────────────────────────────────────────────────────

    public function test_headcount_lists_active_employees_with_summary_and_chart(): void
    {
        $cid = $this->division('CID');
        $fad = $this->division('FAD');
        $this->employee(['name' => 'Ana', 'division_id' => $cid->id, 'emp_category' => 'Plantilla Teaching']);
        $this->employee(['name' => 'Ben', 'division_id' => $cid->id, 'emp_category' => 'COS Teaching']);
        $this->employee(['name' => 'Cara', 'division_id' => $fad->id, 'emp_category' => 'Plantilla Non-Teaching']);
        $this->employee(['name' => 'Gone', 'status' => 'inactive', 'division_id' => $fad->id]);
        $this->employee(['name' => 'Student', 'account_type' => 'student', 'division_id' => $fad->id]);

        $result = $this->run(app(EmployeeHeadcountReport::class));

        $this->assertSame(['Ana', 'Ben', 'Cara'], $result->rows->pluck('name')->all());
        $this->assertSame(3, $result->summary[0]['value']);
        $this->assertSame(['CID', 'FAD'], array_map(fn ($l) => $l, $result->chart['labels']));
        $this->assertSame([2, 1], $result->chart['datasets'][0]['data']);
    }

    public function test_headcount_status_and_category_filters(): void
    {
        $this->employee(['name' => 'Active One', 'emp_category' => 'COS Teaching']);
        $this->employee(['name' => 'Gone', 'status' => 'inactive', 'emp_category' => 'COS Teaching']);

        $all = $this->run(app(EmployeeHeadcountReport::class), ['status' => 'all']);
        $inactive = $this->run(app(EmployeeHeadcountReport::class), ['status' => 'inactive']);
        $plantilla = $this->run(app(EmployeeHeadcountReport::class), ['emp_category' => 'Plantilla Teaching']);

        $this->assertCount(2, $all->rows);
        $this->assertSame(['Gone'], $inactive->rows->pluck('name')->all());
        $this->assertCount(0, $plantilla->rows);
    }

    public function test_headcount_unassigned_division_and_missing_category_are_labelled(): void
    {
        $this->employee(['name' => 'Loose End', 'division_id' => null, 'emp_category' => null]);

        $row = $this->run(app(EmployeeHeadcountReport::class))->rows->first();

        $this->assertSame('Unassigned', $row['division']);
        $this->assertSame('Uncategorized', $row['category']);
    }

    // ── 2. Demographics ──────────────────────────────────────────────────────

    public function test_demographics_buckets_and_not_recorded(): void
    {
        Carbon::setTestNow('2026-10-05');
        $a = $this->employee(['sex' => 'Female']);
        EmployeeProfile::create(['user_id' => $a->id, 'date_of_birth' => '1990-03-01', 'civil_status' => 'Married', 'date_original_appointment' => '2012-01-10']);
        $b = $this->employee(['sex' => 'Male']);
        EmployeeProfile::create(['user_id' => $b->id, 'date_of_birth' => '1960-01-01', 'civil_status' => 'Single', 'date_original_appointment' => '2025-06-01']);
        $this->employee(['sex' => null]); // no profile at all

        $rows = $this->run(app(DemographicsReport::class))->rows;
        $find = fn (string $dim, string $group) => $rows->first(fn ($r) => $r['dimension'] === $dim && $r['group'] === $group);

        $this->assertSame(1, $find('Sex', 'Female')['count']);
        $this->assertSame(1, $find('Sex', 'Not recorded')['count']);
        $this->assertSame(1, $find('Age band', '30–39')['count']);   // born 1990 → 36
        $this->assertSame(1, $find('Age band', '60 and above')['count']); // born 1960 → 65
        $this->assertSame(1, $find('Age band', 'Not recorded')['count']);
        $this->assertSame(1, $find('Civil status', 'Married')['count']);
        $this->assertSame(1, $find('Years of service', '10–19')['count']); // 2012 → 14y
        $this->assertSame(1, $find('Years of service', 'Under 5')['count']);
        $this->assertEqualsWithDelta(33.3, $find('Sex', 'Male')['percent'], 0.1);
    }

    public function test_demographics_with_no_employees_is_empty(): void
    {
        $this->assertCount(0, $this->run(app(DemographicsReport::class))->rows);
    }

    // ── 3. New Hires & Appointments ──────────────────────────────────────────

    public function test_new_appointments_filters_by_date_range_and_scope(): void
    {
        $cid = $this->division('CID');
        $in = $this->employee(['name' => 'In Range', 'division_id' => $cid->id]);
        EmployeeProfile::create(['user_id' => $in->id, 'date_original_appointment' => '2026-03-10']);
        $out = $this->employee(['name' => 'Out Of Range']);
        EmployeeProfile::create(['user_id' => $out->id, 'date_original_appointment' => '2025-03-10']);

        $result = $this->run(app(NewAppointmentsReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);

        $this->assertSame(['In Range'], $result->rows->pluck('name')->all());
        $this->assertSame('2026-03-10', $result->rows->first()['appointed_on']);
        $this->assertSame(1, $result->summary[0]['value']);
    }

    // ── 4. Birthdays & Retirement ────────────────────────────────────────────

    public function test_birthdays_and_retirement_forecast(): void
    {
        Carbon::setTestNow('2026-10-05');
        $bday = $this->employee(['name' => 'October Baby']);
        EmployeeProfile::create(['user_id' => $bday->id, 'date_of_birth' => '1995-10-20']);
        $retiring = $this->employee(['name' => 'Almost Retired']);
        EmployeeProfile::create(['user_id' => $retiring->id, 'date_of_birth' => '1961-12-15']); // turns 65 on 2026-12-15
        $far = $this->employee(['name' => 'Far Off']);
        EmployeeProfile::create(['user_id' => $far->id, 'date_of_birth' => '1985-06-01']);
        $this->employee(['name' => 'No Profile']);
        $nodob = $this->employee(['name' => 'No Birthdate']);
        EmployeeProfile::create(['user_id' => $nodob->id, 'date_of_birth' => null]);

        $rows = $this->run(app(BirthdaysRetirementReport::class), ['month' => 10, 'retire_months' => 24])->rows;

        $this->assertSame(['October Baby', 'Almost Retired'], $rows->pluck('name')->all());
        $this->assertSame('Birthday', $rows[0]['event']);
        $this->assertSame('2026-10-20', $rows[0]['event_date']);
        $this->assertSame(31, $rows[0]['age']);
        $this->assertSame('Turns 65 (compulsory retirement)', $rows[1]['event']);
        $this->assertSame('2026-12-15', $rows[1]['event_date']);
    }

    public function test_leap_day_birthday_lands_on_feb_28_in_a_non_leap_year(): void
    {
        Carbon::setTestNow('2027-01-10');
        $u = $this->employee(['name' => 'Leap Baby']);
        EmployeeProfile::create(['user_id' => $u->id, 'date_of_birth' => '2000-02-29']);

        $rows = $this->run(app(BirthdaysRetirementReport::class), ['month' => 2, 'retire_months' => 6])->rows;

        $this->assertSame('2027-02-28', $rows->first()['event_date']);
    }
}
```

- [ ] **Step 2: Run, expect FAIL** (classes missing). `TEST HrReportsTest`

- [ ] **Step 3: `EmployeeHeadcountReport`**

`app/Services/Reports/Definitions/Hr/EmployeeHeadcountReport.php`:

```php
<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class EmployeeHeadcountReport extends ReportDefinition
{
    private const CATEGORIES = ['Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching', 'COS Non Teaching'];

    public function key(): string { return 'hr-employee-headcount'; }
    public function title(): string { return 'Employee Master & Headcount'; }
    public function description(): string { return 'Employee list with headcount by division, category and status.'; }
    public function category(): string { return ReportCategory::HR; }
    public function usesDateRange(): bool { return false; }

    public function filters(): array
    {
        return [
            [
                'name' => 'status', 'label' => 'Status', 'type' => 'select', 'default' => 'active',
                'rules' => ['nullable', 'in:active,inactive,all'],
                'options' => [['value' => 'active', 'label' => 'Active'], ['value' => 'inactive', 'label' => 'Inactive'], ['value' => 'all', 'label' => 'All']],
            ],
            [
                'name' => 'emp_category', 'label' => 'Category', 'type' => 'select', 'default' => null,
                'rules' => ['nullable', 'in:'.implode(',', self::CATEGORIES)],
                'options' => array_merge([['value' => '', 'label' => 'All categories']], array_map(fn ($c) => ['value' => $c, 'label' => $c], self::CATEGORIES)),
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'employee_no', 'label' => 'Employee No.', 'format' => 'text'],
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'position', 'label' => 'Position', 'format' => 'text'],
            ['key' => 'category', 'label' => 'Category', 'format' => 'text'],
            ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $query = ReportScope::employees($viewer, $filters['division_id'])->with('division:id,division_name,acronym');

        if ($filters['status'] !== 'all') {
            $query->where('users.status', $filters['status']);
        }
        if ($filters['emp_category']) {
            $query->where('users.emp_category', $filters['emp_category']);
        }

        return $query->orderBy('users.name')->get()->map(fn (User $u) => [
            'employee_no' => $u->employee_no,
            'name'        => $u->name,
            'division'    => $u->division?->acronym ?: ($u->division?->division_name ?? 'Unassigned'),
            'position'    => $u->position,
            'category'    => $u->emp_category ?: 'Uncategorized',
            'status'      => ucfirst((string) $u->status),
        ]);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Total headcount', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Plantilla', 'value' => $rows->filter(fn ($r) => str_starts_with($r['category'], 'Plantilla'))->count(), 'format' => 'int'],
            ['label' => 'Contract of service', 'value' => $rows->filter(fn ($r) => str_starts_with($r['category'], 'COS'))->count(), 'format' => 'int'],
            ['label' => 'Divisions', 'value' => $rows->pluck('division')->unique()->count(), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byDivision = $rows->countBy('division')->sortDesc();

        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $byDivision->keys()->all(),
            'datasets' => [['label' => 'Headcount', 'data' => $byDivision->values()->all()]],
        ];
    }
}
```

Note the test asserts chart labels `['CID','FAD']` and counts `[2,1]` — `countBy` + `sortDesc` yields CID(2) before FAD(1); the division acronym is `CID`/`FAD` from `division()->acronym` (test divisions use `strtoupper(substr(name,0,3))`).

- [ ] **Step 4: `DemographicsReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DemographicsReport extends ReportDefinition
{
    public function key(): string { return 'hr-demographics'; }
    public function title(): string { return 'Workforce Demographics'; }
    public function description(): string { return 'Active employees by sex, age band, civil status and years of service.'; }
    public function category(): string { return ReportCategory::HR; }
    public function usesDateRange(): bool { return false; }

    public function columns(): array
    {
        return [
            ['key' => 'dimension', 'label' => 'Dimension', 'format' => 'text'],
            ['key' => 'group', 'label' => 'Group', 'format' => 'text'],
            ['key' => 'count', 'label' => 'Employees', 'format' => 'int'],
            ['key' => 'percent', 'label' => '% of workforce', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $people = User::query()
            ->whereIn('users.id', ReportScope::employeeIds($viewer, $filters['division_id'])->where('users.status', '<>', 'inactive'))
            ->leftJoin('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->get(['users.id', 'users.sex', 'employee_profiles.date_of_birth', 'employee_profiles.civil_status', 'employee_profiles.date_original_appointment']);

        if ($people->isEmpty()) {
            return collect();
        }

        $total = $people->count();
        $rows = collect();

        $dimensions = [
            'Sex' => [fn ($p) => $p->sex ?: 'Not recorded', ['Male', 'Female', 'Not recorded']],
            'Age band' => [fn ($p) => $this->ageBand($p->date_of_birth), ['Under 30', '30–39', '40–49', '50–59', '60 and above', 'Not recorded']],
            'Civil status' => [fn ($p) => $p->civil_status ?: 'Not recorded', null],
            'Years of service' => [fn ($p) => $this->serviceBand($p->date_original_appointment), ['Under 5', '5–9', '10–19', '20 and above', 'Not recorded']],
        ];

        foreach ($dimensions as $dimension => [$bucket, $order]) {
            $counts = $people->countBy($bucket);
            $groups = $order ? array_values(array_filter($order, fn ($g) => $counts->has($g))) : $counts->keys()->sort()->values()->all();
            foreach ($groups as $group) {
                $rows->push([
                    'dimension' => $dimension,
                    'group'     => $group,
                    'count'     => $counts[$group],
                    'percent'   => round($counts[$group] / $total * 100, 1),
                ]);
            }
        }

        return $rows;
    }

    public function summary(Collection $rows): array
    {
        $total = $rows->where('dimension', 'Sex')->sum('count');

        return $rows->isEmpty() ? [] : [['label' => 'Active employees', 'value' => $total, 'format' => 'int']];
    }

    public function chart(Collection $rows): ?array
    {
        $age = $rows->where('dimension', 'Age band');

        return $age->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $age->pluck('group')->all(),
            'datasets' => [['label' => 'Employees by age band', 'data' => $age->pluck('count')->all()]],
        ];
    }

    private function ageBand(?string $dob): string
    {
        if (! $dob) {
            return 'Not recorded';
        }
        $age = Carbon::parse($dob)->age;

        return match (true) {
            $age < 30 => 'Under 30',
            $age < 40 => '30–39',
            $age < 50 => '40–49',
            $age < 60 => '50–59',
            default   => '60 and above',
        };
    }

    private function serviceBand(?string $appointed): string
    {
        if (! $appointed) {
            return 'Not recorded';
        }
        $years = (int) Carbon::parse($appointed)->diffInYears(now());

        return match (true) {
            $years < 5  => 'Under 5',
            $years < 10 => '5–9',
            $years < 20 => '10–19',
            default     => '20 and above',
        };
    }
}
```

- [ ] **Step 5: `NewAppointmentsReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class NewAppointmentsReport extends ReportDefinition
{
    public function key(): string { return 'hr-new-appointments'; }
    public function title(): string { return 'New Hires & Appointments'; }
    public function description(): string { return 'Employees whose original appointment falls within the period.'; }
    public function category(): string { return ReportCategory::HR; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'position', 'label' => 'Position', 'format' => 'text'],
            ['key' => 'category', 'label' => 'Category', 'format' => 'text'],
            ['key' => 'appointed_on', 'label' => 'Date appointed', 'format' => 'date'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return User::query()
            ->whereIn('users.id', ReportScope::employeeIds($viewer, $filters['division_id']))
            ->join('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->whereBetween('employee_profiles.date_original_appointment', [$filters['date_from'], $filters['date_to']])
            ->with('division:id,division_name,acronym')
            ->orderBy('employee_profiles.date_original_appointment')
            ->orderBy('users.name')
            ->get(['users.*', 'employee_profiles.date_original_appointment as appointed_on'])
            ->map(fn (User $u) => [
                'name'         => $u->name,
                'division'     => $u->division?->acronym ?: ($u->division?->division_name ?? 'Unassigned'),
                'position'     => $u->position,
                'category'     => $u->emp_category ?: 'Uncategorized',
                'appointed_on' => Carbon::parse($u->appointed_on)->format('Y-m-d'),
            ]);
    }

    public function summary(Collection $rows): array
    {
        return [['label' => 'New appointments', 'value' => $rows->count(), 'format' => 'int']];
    }

    public function chart(Collection $rows): ?array
    {
        if ($rows->isEmpty()) {
            return null;
        }
        $byMonth = $rows->countBy(fn ($r) => Carbon::parse($r['appointed_on'])->format('M Y'));

        return ['type' => 'bar', 'labels' => $byMonth->keys()->all(), 'datasets' => [['label' => 'Appointments', 'data' => $byMonth->values()->all()]]];
    }
}
```

- [ ] **Step 6: `BirthdaysRetirementReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class BirthdaysRetirementReport extends ReportDefinition
{
    private const RETIREMENT_AGE = 65;

    public function key(): string { return 'hr-birthdays-retirement'; }
    public function title(): string { return 'Birthdays & Retirement Forecast'; }
    public function description(): string { return 'Birthdays in a chosen month and employees reaching age 65 soon.'; }
    public function category(): string { return ReportCategory::HR; }
    public function usesDateRange(): bool { return false; }

    public function filters(): array
    {
        $months = array_map(fn ($m) => ['value' => $m, 'label' => Carbon::create(2026, $m, 1)->format('F')], range(1, 12));

        return [
            ['name' => 'month', 'label' => 'Birthday month', 'type' => 'select', 'default' => (int) now()->format('n'),
                'rules' => ['nullable', 'integer', 'between:1,12'], 'options' => $months],
            ['name' => 'retire_months', 'label' => 'Retiring within', 'type' => 'select', 'default' => 24,
                'rules' => ['nullable', 'integer', 'in:6,12,24,36'],
                'options' => [['value' => 6, 'label' => '6 months'], ['value' => 12, 'label' => '12 months'], ['value' => 24, 'label' => '24 months'], ['value' => 36, 'label' => '36 months']]],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'event', 'label' => 'Event', 'format' => 'text'],
            ['key' => 'event_date', 'label' => 'Date', 'format' => 'date'],
            ['key' => 'age', 'label' => 'Age', 'format' => 'int'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $month = (int) $filters['month'];
        $today = now()->startOfDay();
        $horizon = $today->copy()->addMonths((int) $filters['retire_months']);

        $people = User::query()
            ->whereIn('users.id', ReportScope::employeeIds($viewer, $filters['division_id'])->where('users.status', '<>', 'inactive'))
            ->join('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->whereNotNull('employee_profiles.date_of_birth')
            ->with('division:id,division_name,acronym')
            ->get(['users.*', 'employee_profiles.date_of_birth as dob']);

        $rows = collect();
        foreach ($people as $u) {
            $dob = Carbon::parse($u->dob);
            $division = $u->division?->acronym ?: ($u->division?->division_name ?? 'Unassigned');

            if ((int) $dob->format('n') === $month) {
                $date = $this->onYear($dob, (int) $today->format('Y'));
                $rows->push(['name' => $u->name, 'division' => $division, 'event' => 'Birthday',
                    'event_date' => $date->format('Y-m-d'), 'age' => $date->year - $dob->year]);
            }

            $retires = $this->onYear($dob, $dob->year + self::RETIREMENT_AGE);
            if ($retires->betweenIncluded($today, $horizon)) {
                $rows->push(['name' => $u->name, 'division' => $division, 'event' => 'Turns '.self::RETIREMENT_AGE.' (compulsory retirement)',
                    'event_date' => $retires->format('Y-m-d'), 'age' => self::RETIREMENT_AGE]);
            }
        }

        return $rows->sortBy('event_date')->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Birthdays', 'value' => $rows->where('event', 'Birthday')->count(), 'format' => 'int'],
            ['label' => 'Reaching 65', 'value' => $rows->where('event', '!=', 'Birthday')->count(), 'format' => 'int'],
        ];
    }

    /** The dob's month/day in the given year; 29 Feb becomes 28 Feb in non-leap years. */
    private function onYear(Carbon $dob, int $year): Carbon
    {
        $first = Carbon::create($year, $dob->month, 1)->startOfDay();

        return $first->day(min($dob->day, $first->daysInMonth));
    }
}
```

- [ ] **Step 7: Register in `config/reports.php`**

```php
    'definitions' => [
        \App\Services\Reports\Definitions\Hr\EmployeeHeadcountReport::class,
        \App\Services\Reports\Definitions\Hr\DemographicsReport::class,
        \App\Services\Reports\Definitions\Hr\NewAppointmentsReport::class,
        \App\Services\Reports\Definitions\Hr\BirthdaysRetirementReport::class,
    ],
```

- [ ] **Step 8: Run HR tests and the contract test, expect PASS.** `TEST "HrReportsTest|ReportRegistryContractTest"`
  If a failure shows a column mismatch (e.g. `users.sex` null handling or `employee_profiles` unique constraint), fix the report, not the test, unless the test's own factory data is wrong.

- [ ] **Step 9: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/Reports/Definitions/Hr config/reports.php tests/Feature/Reports/Definitions/HrReportsTest.php
git commit -m "feat(reports): HR & workforce reports (headcount, demographics, appointments, birthdays)" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 7: Attendance & DTR reports (reports 5-9)

**Files:**
- Create: `app/Services/Reports/Definitions/Attendance/{DtrReport,DtrSummaryReport,TardinessRankingReport,AbsencesReport,OvertimeReport,WfhComplianceReport}.php`
- Modify: `config/reports.php`
- Test: `tests/Feature/Reports/Definitions/AttendanceReportsTest.php`

**Interfaces:**
- Consumes: `ReportDefinition`, `ReportScope::employeeIds`, `DtrRecord` (`user_id, work_date, attendance_status, late_minutes, undertime_minutes, overtime_minutes`; statuses `present, absent, on_leave, half_day, wfh, holiday, on_official_business`), `WFHAttendance` (`user_id, date, time_in, time_out`), `OnlineTimePunch` (`user_id, work_date`).
- Produces: abstract `DtrReport` with `protected function dtr(array $filters, User $viewer): \Illuminate\Database\Eloquent\Builder` (DTR rows in range for scoped employees) and `protected function people(Collection $userIds): Collection` (id → `User` with division). Keys `attendance-dtr-summary`, `attendance-tardiness-ranking`, `attendance-absences`, `attendance-overtime`, `attendance-wfh-compliance`.

- [ ] **Step 1: Failing tests**

`tests/Feature/Reports/Definitions/AttendanceReportsTest.php`:

```php
<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\Reports\Definitions\Attendance\AbsencesReport;
use App\Services\Reports\Definitions\Attendance\DtrSummaryReport;
use App\Services\Reports\Definitions\Attendance\OvertimeReport;
use App\Services\Reports\Definitions\Attendance\TardinessRankingReport;
use App\Services\Reports\Definitions\Attendance\WfhComplianceReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class AttendanceReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private const RANGE = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'];

    private function run(ReportDefinition $definition, array $input = [], ?User $viewer = null): ReportResult
    {
        $viewer ??= $this->viewerWith(['reports.attendance', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, array_merge(self::RANGE, $input)), $viewer);
    }

    private function dtr(User $u, string $date, string $status, array $extra = []): void
    {
        DtrRecord::create(array_merge(['user_id' => $u->id, 'work_date' => $date, 'attendance_status' => $status], $extra));
    }

    public function test_dtr_summary_aggregates_per_employee_within_range(): void
    {
        $ana = $this->employee(['name' => 'Ana']);
        $this->dtr($ana, '2026-03-02', 'present', ['late_minutes' => 10, 'undertime_minutes' => 5]);
        $this->dtr($ana, '2026-03-03', 'wfh', ['overtime_minutes' => 60]);
        $this->dtr($ana, '2026-03-04', 'half_day');
        $this->dtr($ana, '2026-03-05', 'absent');
        $this->dtr($ana, '2026-03-06', 'on_leave');
        $this->dtr($ana, '2026-04-01', 'absent'); // outside range
        $inactive = $this->employee(['name' => 'Ghost', 'account_type' => 'student']);
        $this->dtr($inactive, '2026-03-02', 'present');

        $result = $this->run(app(DtrSummaryReport::class));
        $row = $result->rows->first();

        $this->assertCount(1, $result->rows);
        $this->assertSame('Ana', $row['name']);
        $this->assertEquals(2.5, $row['days_present']);
        $this->assertEquals(1, $row['days_absent']);
        $this->assertEquals(1, $row['days_on_leave']);
        $this->assertEquals(10, $row['late_minutes']);
        $this->assertEquals(5, $row['undertime_minutes']);
        $this->assertEquals(60, $row['overtime_minutes']);
    }

    public function test_dtr_summary_respects_division_scope(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']);
        $chief = $this->viewerWith(['reports.attendance'], ['division_id' => $cid->id]);
        $mine = $this->employee(['name' => 'Mine', 'division_id' => $cid->id]);
        $theirs = $this->employee(['name' => 'Theirs', 'division_id' => $fad->id]);
        $this->dtr($mine, '2026-03-02', 'present');
        $this->dtr($theirs, '2026-03-02', 'present');

        $this->assertSame(['Mine'], $this->run(app(DtrSummaryReport::class), [], $chief)->rows->pluck('name')->all());
        $this->assertCount(0, $this->run(app(DtrSummaryReport::class), ['division_id' => $fad->id], $chief)->rows);
    }

    public function test_tardiness_ranking_orders_by_total_minutes_and_limits(): void
    {
        $a = $this->employee(['name' => 'Low']);
        $b = $this->employee(['name' => 'High']);
        $c = $this->employee(['name' => 'None']);
        $this->dtr($a, '2026-03-02', 'present', ['late_minutes' => 5]);
        $this->dtr($b, '2026-03-02', 'present', ['late_minutes' => 30, 'undertime_minutes' => 15]);
        $this->dtr($b, '2026-03-03', 'present', ['late_minutes' => 10]);
        $this->dtr($c, '2026-03-02', 'present');

        $result = $this->run(app(TardinessRankingReport::class), ['top' => 10]);

        $this->assertSame(['High', 'Low'], $result->rows->pluck('name')->all());
        $this->assertEquals(55, $result->rows->first()['total_minutes']);
        $this->assertEquals(2, $result->rows->first()['late_days']);

        $this->assertSame([1, 2], $result->rows->pluck('rank')->all());
    }

    public function test_absences_lists_dates(): void
    {
        $a = $this->employee(['name' => 'Ana']);
        $this->dtr($a, '2026-03-04', 'absent');
        $this->dtr($a, '2026-03-09', 'absent');
        $this->dtr($a, '2026-03-10', 'present');

        $row = $this->run(app(AbsencesReport::class))->rows->first();

        $this->assertEquals(2, $row['absent_days']);
        $this->assertSame('Mar 4, Mar 9', $row['dates']);
    }

    public function test_overtime_converts_minutes_to_hours(): void
    {
        $a = $this->employee(['name' => 'Ana']);
        $this->dtr($a, '2026-03-04', 'present', ['overtime_minutes' => 90]);
        $this->dtr($a, '2026-03-05', 'present', ['overtime_minutes' => 30]);

        $row = $this->run(app(OvertimeReport::class))->rows->first();

        $this->assertEquals(120, $row['overtime_minutes']);
        $this->assertEquals(2.0, $row['overtime_hours']);
    }

    public function test_wfh_compliance_counts_complete_and_incomplete_logs(): void
    {
        $a = $this->employee(['name' => 'Ana']);
        WFHAttendance::create(['user_id' => $a->id, 'date' => '2026-03-02', 'time_in' => '2026-03-02 08:00:00', 'time_out' => '2026-03-02 17:00:00']);
        WFHAttendance::create(['user_id' => $a->id, 'date' => '2026-03-03', 'time_in' => '2026-03-03 08:00:00']);
        OnlineTimePunch::forceCreate(['user_id' => $a->id, 'work_date' => '2026-03-04', 'punch_type' => 'time_in', 'punched_at' => '2026-03-04 08:00:00']);

        $row = $this->run(app(WfhComplianceReport::class))->rows->first();

        $this->assertEquals(2, $row['wfh_logs']);
        $this->assertEquals(1, $row['wfh_complete']);
        $this->assertEquals(1, $row['wfh_incomplete']);
        $this->assertEquals(1, $row['online_punch_days']);
    }
}
```

- [ ] **Step 2: Run, expect FAIL.** `TEST AttendanceReportsTest`

- [ ] **Step 3: Abstract `DtrReport`**

`app/Services/Reports/Definitions/Attendance/DtrReport.php`:

```php
<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\HR\DtrRecord;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

abstract class DtrReport extends ReportDefinition
{
    public function category(): string
    {
        return ReportCategory::ATTENDANCE;
    }

    /** DTR rows inside the filter's date range for employees the viewer may see. */
    protected function dtr(array $filters, User $viewer): Builder
    {
        return DtrRecord::query()
            ->whereBetween('dtr_records.work_date', [$filters['date_from'], $filters['date_to']])
            ->whereIn('dtr_records.user_id', ReportScope::employeeIds($viewer, $filters['division_id']));
    }

    /** @param Collection<int,int|string> $userIds  @return Collection<int,User> keyed by id */
    protected function people(Collection $userIds): Collection
    {
        return User::query()->whereIn('id', $userIds)->with('division:id,division_name,acronym')->get()->keyBy('id');
    }

    protected function divisionLabel(?User $user): string
    {
        return $user?->division?->acronym ?: ($user?->division?->division_name ?? 'Unassigned');
    }
}
```

- [ ] **Step 4: `DtrSummaryReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Illuminate\Support\Collection;

class DtrSummaryReport extends DtrReport
{
    public function key(): string { return 'attendance-dtr-summary'; }
    public function title(): string { return 'Monthly DTR Summary'; }
    public function description(): string { return 'Days present, absent and on leave, with late, undertime and overtime minutes per employee.'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'days_present', 'label' => 'Days present', 'format' => 'decimal'],
            ['key' => 'days_absent', 'label' => 'Days absent', 'format' => 'int'],
            ['key' => 'days_on_leave', 'label' => 'Days on leave', 'format' => 'int'],
            ['key' => 'late_minutes', 'label' => 'Late (min)', 'format' => 'minutes'],
            ['key' => 'undertime_minutes', 'label' => 'Undertime (min)', 'format' => 'minutes'],
            ['key' => 'overtime_minutes', 'label' => 'Overtime (min)', 'format' => 'minutes'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $agg = $this->dtr($filters, $viewer)
            ->selectRaw("dtr_records.user_id,
                SUM(CASE WHEN attendance_status IN ('present','wfh','on_official_business') THEN 1 WHEN attendance_status = 'half_day' THEN 0.5 ELSE 0 END) AS days_present,
                SUM(attendance_status = 'absent') AS days_absent,
                SUM(attendance_status = 'on_leave') AS days_on_leave,
                COALESCE(SUM(late_minutes), 0) AS late_minutes,
                COALESCE(SUM(undertime_minutes), 0) AS undertime_minutes,
                COALESCE(SUM(overtime_minutes), 0) AS overtime_minutes")
            ->groupBy('dtr_records.user_id')
            ->get();

        $people = $this->people($agg->pluck('user_id'));

        return $agg->map(fn ($r) => [
            'name'              => $people[$r->user_id]->name,
            'division'          => $this->divisionLabel($people[$r->user_id]),
            'days_present'      => (float) $r->days_present,
            'days_absent'       => (int) $r->days_absent,
            'days_on_leave'     => (int) $r->days_on_leave,
            'late_minutes'      => (int) $r->late_minutes,
            'undertime_minutes' => (int) $r->undertime_minutes,
            'overtime_minutes'  => (int) $r->overtime_minutes,
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Absent days', 'value' => $rows->sum('days_absent'), 'format' => 'int'],
            ['label' => 'Late (min)', 'value' => $rows->sum('late_minutes'), 'format' => 'minutes'],
            ['label' => 'Overtime (min)', 'value' => $rows->sum('overtime_minutes'), 'format' => 'minutes'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->sortByDesc('late_minutes')->take(10)->filter(fn ($r) => $r['late_minutes'] > 0);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('name')->values()->all(),
            'datasets' => [['label' => 'Late minutes (top 10)', 'data' => $top->pluck('late_minutes')->values()->all()]],
        ];
    }
}
```

- [ ] **Step 5: `TardinessRankingReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Illuminate\Support\Collection;

class TardinessRankingReport extends DtrReport
{
    public function key(): string { return 'attendance-tardiness-ranking'; }
    public function title(): string { return 'Tardiness & Undertime Ranking'; }
    public function description(): string { return 'Employees ranked by total late and undertime minutes in the period.'; }

    public function filters(): array
    {
        return [[
            'name' => 'top', 'label' => 'Show top', 'type' => 'select', 'default' => 25,
            'rules' => ['nullable', 'integer', 'in:10,25,50,100'],
            'options' => [['value' => 10, 'label' => '10'], ['value' => 25, 'label' => '25'], ['value' => 50, 'label' => '50'], ['value' => 100, 'label' => '100']],
        ]];
    }

    public function columns(): array
    {
        return [
            ['key' => 'rank', 'label' => '#', 'format' => 'int'],
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'late_days', 'label' => 'Days late', 'format' => 'int'],
            ['key' => 'late_minutes', 'label' => 'Late (min)', 'format' => 'minutes'],
            ['key' => 'undertime_minutes', 'label' => 'Undertime (min)', 'format' => 'minutes'],
            ['key' => 'total_minutes', 'label' => 'Total (min)', 'format' => 'minutes'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $agg = $this->dtr($filters, $viewer)
            ->selectRaw('dtr_records.user_id,
                SUM(late_minutes > 0) AS late_days,
                COALESCE(SUM(late_minutes), 0) AS late_minutes,
                COALESCE(SUM(undertime_minutes), 0) AS undertime_minutes')
            ->groupBy('dtr_records.user_id')
            ->get()
            ->filter(fn ($r) => ($r->late_minutes + $r->undertime_minutes) > 0);

        $people = $this->people($agg->pluck('user_id'));

        return $agg->map(fn ($r) => [
            'name'              => $people[$r->user_id]->name,
            'division'          => $this->divisionLabel($people[$r->user_id]),
            'late_days'         => (int) $r->late_days,
            'late_minutes'      => (int) $r->late_minutes,
            'undertime_minutes' => (int) $r->undertime_minutes,
            'total_minutes'     => (int) $r->late_minutes + (int) $r->undertime_minutes,
        ])
            ->sortByDesc('total_minutes')->take((int) $filters['top'])->values()
            ->map(fn ($r, $i) => ['rank' => $i + 1] + $r);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees listed', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total minutes', 'value' => $rows->sum('total_minutes'), 'format' => 'minutes'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->take(10);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('name')->all(),
            'datasets' => [['label' => 'Total late + undertime minutes', 'data' => $top->pluck('total_minutes')->all()]],
        ];
    }
}
```

- [ ] **Step 6: `AbsencesReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AbsencesReport extends DtrReport
{
    public function key(): string { return 'attendance-absences'; }
    public function title(): string { return 'Absences'; }
    public function description(): string { return 'Employees with days marked absent (leave days are excluded).'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'absent_days', 'label' => 'Days absent', 'format' => 'int'],
            ['key' => 'dates', 'label' => 'Dates', 'format' => 'text'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $absences = $this->dtr($filters, $viewer)
            ->where('dtr_records.attendance_status', 'absent')
            ->orderBy('dtr_records.work_date')
            ->get(['dtr_records.user_id', 'dtr_records.work_date'])
            ->groupBy('user_id');

        $people = $this->people($absences->keys());

        return $absences->map(fn ($days, $userId) => [
            'name'        => $people[$userId]->name,
            'division'    => $this->divisionLabel($people[$userId]),
            'absent_days' => $days->count(),
            'dates'       => $days->map(fn ($d) => Carbon::parse($d->work_date)->format('M j'))->implode(', '),
        ])->sortByDesc('absent_days')->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees with absences', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total absent days', 'value' => $rows->sum('absent_days'), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byDivision = $rows->groupBy('division')->map(fn ($g) => $g->sum('absent_days'))->sortDesc();

        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $byDivision->keys()->all(),
            'datasets' => [['label' => 'Absent days by division', 'data' => $byDivision->values()->all()]],
        ];
    }
}
```

- [ ] **Step 7: `OvertimeReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Illuminate\Support\Collection;

class OvertimeReport extends DtrReport
{
    public function key(): string { return 'attendance-overtime'; }
    public function title(): string { return 'Overtime'; }
    public function description(): string { return 'Overtime minutes and hours per employee in the period.'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'days_with_overtime', 'label' => 'Days with overtime', 'format' => 'int'],
            ['key' => 'overtime_minutes', 'label' => 'Minutes', 'format' => 'minutes'],
            ['key' => 'overtime_hours', 'label' => 'Hours', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $agg = $this->dtr($filters, $viewer)
            ->where('dtr_records.overtime_minutes', '>', 0)
            ->selectRaw('dtr_records.user_id, COUNT(*) AS days_with_overtime, SUM(overtime_minutes) AS overtime_minutes')
            ->groupBy('dtr_records.user_id')
            ->get();

        $people = $this->people($agg->pluck('user_id'));

        return $agg->map(fn ($r) => [
            'name'               => $people[$r->user_id]->name,
            'division'           => $this->divisionLabel($people[$r->user_id]),
            'days_with_overtime' => (int) $r->days_with_overtime,
            'overtime_minutes'   => (int) $r->overtime_minutes,
            'overtime_hours'     => round($r->overtime_minutes / 60, 2),
        ])->sortByDesc('overtime_minutes')->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total hours', 'value' => $rows->sum('overtime_hours'), 'format' => 'decimal'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byDivision = $rows->groupBy('division')->map(fn ($g) => round($g->sum('overtime_hours'), 2))->sortDesc();

        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $byDivision->keys()->all(),
            'datasets' => [['label' => 'Overtime hours by division', 'data' => $byDivision->values()->all()]],
        ];
    }
}
```

- [ ] **Step 8: `WfhComplianceReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class WfhComplianceReport extends DtrReport
{
    public function key(): string { return 'attendance-wfh-compliance'; }
    public function title(): string { return 'WFH & Online-Punch Compliance'; }
    public function description(): string { return 'WFH logs (complete vs missing time-out) and online-punch days per employee.'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'wfh_logs', 'label' => 'WFH logs', 'format' => 'int'],
            ['key' => 'wfh_complete', 'label' => 'Complete', 'format' => 'int'],
            ['key' => 'wfh_incomplete', 'label' => 'Missing time-out', 'format' => 'int'],
            ['key' => 'online_punch_days', 'label' => 'Online-punch days', 'format' => 'int'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $ids = ReportScope::employeeIds($viewer, $filters['division_id']);
        $range = [$filters['date_from'], $filters['date_to']];

        $wfh = WFHAttendance::query()
            ->whereIn('user_id', $ids)->whereBetween('date', $range)
            ->selectRaw('user_id, COUNT(*) AS logs, SUM(time_in IS NOT NULL AND time_out IS NOT NULL) AS complete')
            ->groupBy('user_id')->get()->keyBy('user_id');

        $punch = OnlineTimePunch::query()
            ->whereIn('user_id', $ids)->whereBetween('work_date', $range)
            ->selectRaw('user_id, COUNT(DISTINCT work_date) AS days')
            ->groupBy('user_id')->get()->keyBy('user_id');

        $userIds = $wfh->keys()->merge($punch->keys())->unique()->values();
        $people = $this->people($userIds);

        return $userIds->map(function ($id) use ($wfh, $punch, $people) {
            $logs = (int) ($wfh[$id]->logs ?? 0);
            $complete = (int) ($wfh[$id]->complete ?? 0);

            return [
                'name'              => $people[$id]->name,
                'division'          => $this->divisionLabel($people[$id]),
                'wfh_logs'          => $logs,
                'wfh_complete'      => $complete,
                'wfh_incomplete'    => $logs - $complete,
                'online_punch_days' => (int) ($punch[$id]->days ?? 0),
            ];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'WFH logs', 'value' => $rows->sum('wfh_logs'), 'format' => 'int'],
            ['label' => 'Missing time-out', 'value' => $rows->sum('wfh_incomplete'), 'format' => 'int'],
        ];
    }
}
```

- [ ] **Step 9: Register** — append to `config/reports.php` `definitions`:

```php
        \App\Services\Reports\Definitions\Attendance\DtrSummaryReport::class,
        \App\Services\Reports\Definitions\Attendance\TardinessRankingReport::class,
        \App\Services\Reports\Definitions\Attendance\AbsencesReport::class,
        \App\Services\Reports\Definitions\Attendance\OvertimeReport::class,
        \App\Services\Reports\Definitions\Attendance\WfhComplianceReport::class,
```

- [ ] **Step 10: Run, expect PASS.** `TEST "AttendanceReportsTest|ReportRegistryContractTest"`
  If `OnlineTimePunch::forceCreate` fails on a NOT NULL column other than the four given, supply it in the test (read the failing column name from the SQL error) — do not loosen the report.

- [ ] **Step 11: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/Reports/Definitions/Attendance config/reports.php tests/Feature/Reports/Definitions/AttendanceReportsTest.php
git commit -m "feat(reports): attendance and DTR reports" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 8: Leave reports (reports 10-12)

**Files:**
- Create: `app/Services/Reports/Definitions/Leave/{LeaveSummaryReport,LeaveBalancesReport,LeaveTurnaroundReport}.php`
- Modify: `config/reports.php`
- Test: `tests/Feature/Reports/Definitions/LeaveReportsTest.php`

**Interfaces:**
- Consumes: `ReportScope::employeeIds`; `LeaveApplication` (`user_id, leave_type_id, date_from, date_to, days_applied, status, control_no, created_at, hr_officer_at, approved_at`; statuses `pending, hr_verified, auh_verified, forwarded, approved, rejected, cancelled`); `LeaveType` (`code, name`); `LeaveCredit` (`user_id, leave_type_id, year`, generated `balance`).
- Produces: keys `leave-summary`, `leave-balances`, `leave-turnaround`.

- [ ] **Step 1: Failing tests**

`tests/Feature/Reports/Definitions/LeaveReportsTest.php`:

```php
<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\Reports\Definitions\Leave\LeaveBalancesReport;
use App\Services\Reports\Definitions\Leave\LeaveSummaryReport;
use App\Services\Reports\Definitions\Leave\LeaveTurnaroundReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class LeaveReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function run(ReportDefinition $definition, array $input = []): ReportResult
    {
        $viewer = $this->viewerWith(['reports.leave', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, $input), $viewer);
    }

    private function type(string $code, string $name): LeaveType
    {
        return LeaveType::create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }

    private function leave(User $u, LeaveType $t, string $from, float $days, string $status, array $extra = []): LeaveApplication
    {
        return LeaveApplication::create(array_merge([
            'user_id' => $u->id, 'leave_type_id' => $t->id, 'date_from' => $from, 'date_to' => $from,
            'days_applied' => $days, 'status' => $status,
        ], $extra));
    }

    public function test_leave_summary_groups_by_type_and_status(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $sl = $this->type('SL', 'Sick Leave');
        $u = $this->employee();
        $this->leave($u, $vl, '2026-03-02', 2, 'approved');
        $this->leave($u, $vl, '2026-03-10', 1, 'pending');
        $this->leave($u, $vl, '2026-03-12', 1, 'rejected');
        $this->leave($u, $sl, '2026-03-15', 3, 'approved');
        $this->leave($u, $sl, '2026-05-15', 9, 'approved'); // outside range

        $result = $this->run(app(LeaveSummaryReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $vlRow = $result->rows->firstWhere('leave_type', 'Vacation Leave');

        $this->assertEquals(3, $vlRow['applications']);
        $this->assertEquals(1, $vlRow['approved']);
        $this->assertEquals(1, $vlRow['pending']);
        $this->assertEquals(1, $vlRow['rejected']);
        $this->assertEquals(2.0, $vlRow['days_approved']);
        $this->assertEquals(3.0, $result->rows->firstWhere('leave_type', 'Sick Leave')['days_approved']);
    }

    public function test_leave_summary_excludes_non_employees(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $student = $this->employee(['account_type' => 'student']);
        $this->leave($student, $vl, '2026-03-02', 1, 'approved');

        $this->assertCount(0, $this->run(app(LeaveSummaryReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])->rows);
    }

    public function test_leave_balances_show_vl_and_sl_for_plantilla_only(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $sl = $this->type('SL', 'Sick Leave');
        $plantilla = $this->employee(['name' => 'Plantilla Pat', 'emp_category' => 'Plantilla Teaching']);
        $cos = $this->employee(['name' => 'Cos Carl', 'emp_category' => 'COS Teaching']);
        LeaveCredit::create(['user_id' => $plantilla->id, 'leave_type_id' => $vl->id, 'year' => 2026, 'earned' => 10, 'used' => 2]);
        LeaveCredit::create(['user_id' => $plantilla->id, 'leave_type_id' => $sl->id, 'year' => 2026, 'earned' => 5, 'used' => 0]);
        LeaveCredit::create(['user_id' => $cos->id, 'leave_type_id' => $vl->id, 'year' => 2026, 'earned' => 99]);
        LeaveCredit::create(['user_id' => $plantilla->id, 'leave_type_id' => $vl->id, 'year' => 2025, 'earned' => 77]);

        $result = $this->run(app(LeaveBalancesReport::class), ['year' => 2026]);

        $this->assertSame(['Plantilla Pat'], $result->rows->pluck('name')->all());
        $this->assertEquals(8.0, $result->rows->first()['vl_balance']);
        $this->assertEquals(5.0, $result->rows->first()['sl_balance']);
    }

    public function test_leave_turnaround_measures_days_to_decision(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $u = $this->employee(['name' => 'Ana']);
        $done = $this->leave($u, $vl, '2026-03-02', 1, 'approved', ['control_no' => 'LV-1', 'approved_at' => '2026-03-05 12:00:00']);
        $done->forceFill(['created_at' => '2026-03-01 12:00:00'])->save();
        $open = $this->leave($u, $vl, '2026-03-10', 1, 'pending', ['control_no' => 'LV-2']);
        $open->forceFill(['created_at' => '2026-03-08 12:00:00'])->save();

        $result = $this->run(app(LeaveTurnaroundReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $approved = $result->rows->firstWhere('control_no', 'LV-1');
        $pending = $result->rows->firstWhere('control_no', 'LV-2');

        $this->assertEquals(4.0, $approved['days_to_decision']);
        $this->assertNull($pending['days_to_decision']);
        $this->assertSame(1, $result->summary[0]['value']); // pending count
        $this->assertEquals(4.0, $result->summary[1]['value']); // average days to decision
        $this->assertSame('doughnut', $result->chart['type']);
    }

    public function test_leave_turnaround_with_nothing_decided_has_zero_average(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $this->leave($this->employee(), $vl, '2026-03-10', 1, 'pending', ['control_no' => 'LV-9']);

        $result = $this->run(app(LeaveTurnaroundReport::class), ['date_from' => '2026-01-01', 'date_to' => '2026-12-31']);

        $this->assertEquals(0, $result->summary[1]['value']);
    }
}
```

- [ ] **Step 2: Run, expect FAIL.** `TEST LeaveReportsTest`

- [ ] **Step 3: `LeaveSummaryReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Leave;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class LeaveSummaryReport extends ReportDefinition
{
    public function key(): string { return 'leave-summary'; }
    public function title(): string { return 'Leave Summary'; }
    public function description(): string { return 'Applications and approved days by leave type for leave starting in the period.'; }
    public function category(): string { return ReportCategory::LEAVE; }

    public function columns(): array
    {
        return [
            ['key' => 'leave_type', 'label' => 'Leave type', 'format' => 'text'],
            ['key' => 'applications', 'label' => 'Applications', 'format' => 'int'],
            ['key' => 'approved', 'label' => 'Approved', 'format' => 'int'],
            ['key' => 'pending', 'label' => 'In process', 'format' => 'int'],
            ['key' => 'rejected', 'label' => 'Rejected', 'format' => 'int'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'format' => 'int'],
            ['key' => 'days_approved', 'label' => 'Approved days', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return LeaveApplication::query()
            ->join('leave_types', 'leave_types.id', '=', 'leave_applications.leave_type_id')
            ->whereIn('leave_applications.user_id', ReportScope::employeeIds($viewer, $filters['division_id']))
            ->whereBetween('leave_applications.date_from', [$filters['date_from'], $filters['date_to']])
            ->selectRaw("leave_types.name AS leave_type,
                COUNT(*) AS applications,
                SUM(leave_applications.status = 'approved') AS approved,
                SUM(leave_applications.status IN ('pending','hr_verified','auh_verified','forwarded')) AS pending,
                SUM(leave_applications.status = 'rejected') AS rejected,
                SUM(leave_applications.status = 'cancelled') AS cancelled,
                COALESCE(SUM(CASE WHEN leave_applications.status = 'approved' THEN leave_applications.days_applied ELSE 0 END), 0) AS days_approved")
            ->groupBy('leave_types.id', 'leave_types.name')
            ->orderByDesc('applications')
            ->get()
            ->map(fn ($r) => [
                'leave_type'    => $r->leave_type,
                'applications'  => (int) $r->applications,
                'approved'      => (int) $r->approved,
                'pending'       => (int) $r->pending,
                'rejected'      => (int) $r->rejected,
                'cancelled'     => (int) $r->cancelled,
                'days_approved' => (float) $r->days_approved,
            ]);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Applications', 'value' => $rows->sum('applications'), 'format' => 'int'],
            ['label' => 'Approved days', 'value' => $rows->sum('days_approved'), 'format' => 'decimal'],
            ['label' => 'In process', 'value' => $rows->sum('pending'), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->where('days_approved', '>', 0);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('leave_type')->values()->all(),
            'datasets' => [['label' => 'Approved days', 'data' => $top->pluck('days_approved')->values()->all()]],
        ];
    }
}
```

- [ ] **Step 4: `LeaveBalancesReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Leave;

use App\Models\HR\LeaveCredit;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class LeaveBalancesReport extends ReportDefinition
{
    public function key(): string { return 'leave-balances'; }
    public function title(): string { return 'Leave Balances'; }
    public function description(): string { return 'Vacation and sick leave balances of Plantilla employees for a year.'; }
    public function category(): string { return ReportCategory::LEAVE; }
    public function usesDateRange(): bool { return false; }

    public function filters(): array
    {
        $year = (int) now()->format('Y');

        return [[
            'name' => 'year', 'label' => 'Year', 'type' => 'select', 'default' => $year,
            'rules' => ['nullable', 'integer', 'between:2000,2100'],
            'options' => array_map(fn ($y) => ['value' => $y, 'label' => (string) $y], range($year, $year - 5)),
        ]];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'vl_balance', 'label' => 'Vacation Leave', 'format' => 'decimal'],
            ['key' => 'sl_balance', 'label' => 'Sick Leave', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $plantilla = ReportScope::employeeIds($viewer, $filters['division_id'])->where('users.emp_category', 'like', 'Plantilla%');

        $credits = LeaveCredit::query()
            ->join('leave_types', 'leave_types.id', '=', 'leave_credits.leave_type_id')
            ->whereIn('leave_types.code', ['VL', 'SL'])
            ->where('leave_credits.year', (int) $filters['year'])
            ->whereIn('leave_credits.user_id', $plantilla)
            ->get(['leave_credits.user_id', 'leave_types.code', 'leave_credits.balance'])
            ->groupBy('user_id');

        $people = User::query()->whereIn('id', $credits->keys())->with('division:id,division_name,acronym')->get()->keyBy('id');

        return $credits->map(function ($lines, $userId) use ($people) {
            $user = $people[$userId];

            return [
                'name'       => $user->name,
                'division'   => $user->division?->acronym ?: ($user->division?->division_name ?? 'Unassigned'),
                'vl_balance' => (float) ($lines->firstWhere('code', 'VL')->balance ?? 0),
                'sl_balance' => (float) ($lines->firstWhere('code', 'SL')->balance ?? 0),
            ];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total VL days', 'value' => $rows->sum('vl_balance'), 'format' => 'decimal'],
            ['label' => 'Total SL days', 'value' => $rows->sum('sl_balance'), 'format' => 'decimal'],
        ];
    }
}
```

- [ ] **Step 5: `LeaveTurnaroundReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Leave;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class LeaveTurnaroundReport extends ReportDefinition
{
    private const IN_PROCESS = ['pending', 'hr_verified', 'auh_verified', 'forwarded'];

    public function key(): string { return 'leave-turnaround'; }
    public function title(): string { return 'Leave Approval Turnaround'; }
    public function description(): string { return 'Applications filed in the period, their status, and days taken to a final decision.'; }
    public function category(): string { return ReportCategory::LEAVE; }

    public function columns(): array
    {
        return [
            ['key' => 'control_no', 'label' => 'Control No.', 'format' => 'text'],
            ['key' => 'employee', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'leave_type', 'label' => 'Leave type', 'format' => 'text'],
            ['key' => 'filed_on', 'label' => 'Filed', 'format' => 'date'],
            ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
            ['key' => 'decided_on', 'label' => 'Final decision', 'format' => 'date'],
            ['key' => 'days_to_decision', 'label' => 'Days to decision', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return LeaveApplication::query()
            ->with(['user:id,name', 'leaveType:id,name'])
            ->whereIn('leave_applications.user_id', ReportScope::employeeIds($viewer, $filters['division_id']))
            ->whereBetween('leave_applications.created_at', [$filters['date_from'].' 00:00:00', $filters['date_to'].' 23:59:59'])
            ->orderByDesc('leave_applications.created_at')
            ->get()
            ->map(function (LeaveApplication $l) {
                $filed = Carbon::parse($l->created_at);
                $decided = $l->approved_at ? Carbon::parse($l->approved_at) : null;

                return [
                    'control_no'       => $l->control_no,
                    'employee'         => $l->user?->name,
                    'leave_type'       => $l->leaveType?->name,
                    'filed_on'         => $filed->format('Y-m-d'),
                    'status'           => ucfirst(str_replace('_', ' ', $l->status)),
                    'decided_on'       => $decided?->format('Y-m-d'),
                    'days_to_decision' => $decided ? round(abs($decided->floatDiffInDays($filed)), 1) : null,
                    '_raw_status'      => $l->status,
                ];
            });
    }

    public function summary(Collection $rows): array
    {
        $decided = $rows->whereNotNull('days_to_decision');

        return [
            ['label' => 'In process', 'value' => $rows->filter(fn ($r) => in_array($r['_raw_status'], self::IN_PROCESS, true))->count(), 'format' => 'int'],
            ['label' => 'Avg. days to decision', 'value' => $decided->isEmpty() ? 0 : round($decided->avg('days_to_decision'), 1), 'format' => 'decimal'],
            ['label' => 'Applications filed', 'value' => $rows->count(), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byStatus = $rows->countBy('status');

        return $rows->isEmpty() ? null : [
            'type' => 'doughnut',
            'labels' => $byStatus->keys()->all(),
            'datasets' => [['label' => 'Applications', 'data' => $byStatus->values()->all()]],
        ];
    }
}
```

`_raw_status` is an extra key beyond the declared columns; it is ignored by the table, CSV, Excel and PDF (all iterate `columns()` only) and the contract test only requires that rows contain every column key.

- [ ] **Step 6: Register**

```php
        \App\Services\Reports\Definitions\Leave\LeaveSummaryReport::class,
        \App\Services\Reports\Definitions\Leave\LeaveBalancesReport::class,
        \App\Services\Reports\Definitions\Leave\LeaveTurnaroundReport::class,
```

- [ ] **Step 7: Run, expect PASS.** `TEST "LeaveReportsTest|ReportRegistryContractTest"`
  If a leave type needs more NOT NULL columns, add them in the test's `type()` helper. If `LeaveCredit::create` rejects `earned`/`used` defaults, supply the missing columns in the test; `balance` is a generated column and must not be set.

- [ ] **Step 8: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/Reports/Definitions/Leave config/reports.php tests/Feature/Reports/Definitions/LeaveReportsTest.php
git commit -m "feat(reports): leave summary, balances and turnaround reports" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 9: Payroll & Finance reports (reports 13-14)

**Files:**
- Create: `app/Services/Reports/Definitions/Payroll/{PayrollReport,PayrollCostByDivisionReport,DeductionsSummaryReport}.php`
- Modify: `config/reports.php`
- Test: `tests/Feature/Reports/Definitions/PayrollReportsTest.php`

**Interfaces:**
- Consumes: `PayrollItem` (`batch_id, month, year, matched_user_id, employee_name_raw, office_division, gross_earnings, total_deductions, net_pay`, deduction columns), `PayrollBatch`, `ReportScope::divisionFilter`.
- Produces: abstract `PayrollReport` with `protected function items(array $filters, User $viewer): \Illuminate\Database\Eloquent\Builder` (payroll lines for the year/month, joined to `users` and `divisions`, division-scoped); keys `payroll-cost-by-division`, `payroll-deductions-summary`.
- Salary data comes only from `payroll_items` (never `users.salary_grade`, which is empty in prod).

- [ ] **Step 1: Failing tests**

`tests/Feature/Reports/Definitions/PayrollReportsTest.php`:

```php
<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\Division;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\Reports\Definitions\Payroll\DeductionsSummaryReport;
use App\Services\Reports\Definitions\Payroll\PayrollCostByDivisionReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class PayrollReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function run(ReportDefinition $definition, array $input = [], ?User $viewer = null): ReportResult
    {
        $viewer ??= $this->viewerWith(['reports.payroll', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, $input), $viewer);
    }

    private function batch(int $year, int $month): PayrollBatch
    {
        $uploader = User::factory()->create();

        return PayrollBatch::create([
            'payroll_no' => 'PR-'.$year.'-'.$month.'-'.uniqid(), 'disbursement_type' => ['payroll'],
            'period_start' => sprintf('%d-%02d-01', $year, $month), 'period_end' => sprintf('%d-%02d-28', $year, $month),
            'month' => $month, 'year' => $year, 'uploaded_by' => $uploader->id,
        ]);
    }

    private function item(PayrollBatch $b, ?User $u, array $amounts, string $raw = 'Someone', ?string $officeDivision = null): PayrollItem
    {
        return PayrollItem::create(array_merge([
            'batch_id' => $b->id, 'month' => $b->month, 'year' => $b->year,
            'matched_user_id' => $u?->id, 'employee_name_raw' => $raw, 'office_division' => $officeDivision,
        ], $amounts));
    }

    public function test_cost_by_division_totals_per_division_with_unmatched_bucket(): void
    {
        $cid = Division::create(['division_name' => 'Curriculum and Instruction', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'Finance and Administrative', 'acronym' => 'FAD', 'status' => 'active']);
        $a = $this->employee(['division_id' => $cid->id]);
        $b = $this->employee(['division_id' => $fad->id]);
        $batch = $this->batch(2026, 3);
        $this->item($batch, $a, ['gross_earnings' => 50000, 'total_deductions' => 10000, 'net_pay' => 40000], 'A');
        $this->item($batch, $b, ['gross_earnings' => 30000, 'total_deductions' => 5000, 'net_pay' => 25000], 'B');
        $this->item($batch, null, ['gross_earnings' => 20000, 'total_deductions' => 2000, 'net_pay' => 18000], 'C', 'Cashier Office');
        $this->item($this->batch(2026, 4), $a, ['gross_earnings' => 99999, 'total_deductions' => 0, 'net_pay' => 99999], 'A');

        $result = $this->run(app(PayrollCostByDivisionReport::class), ['year' => 2026, 'month' => 3]);
        $byDivision = $result->rows->keyBy('division');

        $this->assertEquals(50000, $byDivision['Curriculum and Instruction']['gross']);
        $this->assertEquals(25000, $byDivision['Finance and Administrative']['net']);
        $this->assertEquals(20000, $byDivision['Cashier Office']['gross']);
        $this->assertEquals(100000, $result->summary[0]['value']);
        $this->assertEquals(17000, $result->summary[1]['value']);
    }

    public function test_cost_report_without_all_divisions_only_shows_own_division(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']);
        $viewer = $this->viewerWith(['reports.payroll'], ['division_id' => $cid->id]);
        $batch = $this->batch(2026, 3);
        $this->item($batch, $this->employee(['division_id' => $cid->id]), ['gross_earnings' => 1000, 'total_deductions' => 0, 'net_pay' => 1000]);
        $this->item($batch, $this->employee(['division_id' => $fad->id]), ['gross_earnings' => 9000, 'total_deductions' => 0, 'net_pay' => 9000]);
        $this->item($batch, null, ['gross_earnings' => 5000, 'total_deductions' => 0, 'net_pay' => 5000], 'Unmatched');

        $rows = $this->run(app(PayrollCostByDivisionReport::class), ['year' => 2026, 'month' => 3], $viewer)->rows;

        $this->assertSame(['CID'], $rows->pluck('division')->all());
    }

    public function test_deductions_summary_sums_each_deduction_type(): void
    {
        $u1 = $this->employee();
        $u2 = $this->employee();
        $batch = $this->batch(2026, 3);
        $this->item($batch, $u1, ['gross_earnings' => 1, 'total_deductions' => 0, 'net_pay' => 0, 'gsis_contribution' => 1800, 'bir_tax' => 2500, 'philhealth_contribution' => 0]);
        $this->item($batch, $u2, ['gross_earnings' => 1, 'total_deductions' => 0, 'net_pay' => 0, 'gsis_contribution' => 1200, 'credit_union' => 500]);

        $result = $this->run(app(DeductionsSummaryReport::class), ['year' => 2026, 'month' => 3]);
        $by = $result->rows->keyBy('deduction');

        $this->assertEquals(3000, $by['GSIS Contribution']['total']);
        $this->assertEquals(2, $by['GSIS Contribution']['employees']);
        $this->assertEquals(2500, $by['Withholding Tax']['total']);
        $this->assertEquals(500, $by['Credit Union']['total']);
        $this->assertFalse($by->has('PhilHealth Contribution'), 'zero-total deductions are omitted');
        $this->assertSame('GSIS Contribution', $result->rows->first()['deduction'], 'largest first');
        $this->assertEquals(6000, $result->summary[0]['value']);
    }

    public function test_payroll_reports_are_empty_with_no_payroll_data(): void
    {
        $this->assertCount(0, $this->run(app(PayrollCostByDivisionReport::class))->rows);
        $this->assertCount(0, $this->run(app(DeductionsSummaryReport::class))->rows);
    }
}
```

- [ ] **Step 2: Run, expect FAIL.** `TEST PayrollReportsTest`

- [ ] **Step 3: Abstract `PayrollReport`**

`app/Services/Reports/Definitions/Payroll/PayrollReport.php`:

```php
<?php

namespace App\Services\Reports\Definitions\Payroll;

use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Database\Eloquent\Builder;

abstract class PayrollReport extends ReportDefinition
{
    public function category(): string
    {
        return ReportCategory::PAYROLL;
    }

    public function usesDateRange(): bool
    {
        return false;
    }

    public function filters(): array
    {
        $year = (int) now()->format('Y');
        $months = [['value' => '', 'label' => 'Whole year']];
        foreach (range(1, 12) as $m) {
            $months[] = ['value' => $m, 'label' => date('F', mktime(0, 0, 0, $m, 1))];
        }

        return [
            ['name' => 'year', 'label' => 'Year', 'type' => 'select', 'default' => $year,
                'rules' => ['nullable', 'integer', 'between:2000,2100'],
                'options' => array_map(fn ($y) => ['value' => $y, 'label' => (string) $y], range($year, $year - 5))],
            ['name' => 'month', 'label' => 'Month', 'type' => 'select', 'default' => null,
                'rules' => ['nullable', 'integer', 'between:1,12'], 'options' => $months],
        ];
    }

    /** Payroll lines for the chosen year/month the viewer may see, joined to users and divisions. */
    protected function items(array $filters, User $viewer): Builder
    {
        $query = PayrollItem::query()
            ->leftJoin('users', 'users.id', '=', 'payroll_items.matched_user_id')
            ->leftJoin('divisions', 'divisions.id', '=', 'users.division_id')
            ->where('payroll_items.year', (int) $filters['year'])
            ->when($filters['month'], fn ($q, $month) => $q->where('payroll_items.month', (int) $month));

        $ids = ReportScope::divisionFilter($viewer, $filters['division_id']);
        if ($ids !== null) {
            $query->whereIn('users.division_id', $ids);
        }

        return $query;
    }
}
```

- [ ] **Step 4: `PayrollCostByDivisionReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Payroll;

use App\Models\User;
use Illuminate\Support\Collection;

class PayrollCostByDivisionReport extends PayrollReport
{
    public function key(): string { return 'payroll-cost-by-division'; }
    public function title(): string { return 'Payroll Cost by Division'; }
    public function description(): string { return 'Gross earnings, deductions and net pay per division from uploaded payroll.'; }

    public function columns(): array
    {
        return [
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'employees', 'label' => 'Employees', 'format' => 'int'],
            ['key' => 'gross', 'label' => 'Gross earnings', 'format' => 'money'],
            ['key' => 'deductions', 'label' => 'Deductions', 'format' => 'money'],
            ['key' => 'net', 'label' => 'Net pay', 'format' => 'money'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return $this->items($filters, $viewer)
            ->selectRaw("COALESCE(divisions.division_name, NULLIF(payroll_items.office_division, ''), 'Unmatched') AS division_label,
                COUNT(DISTINCT COALESCE(CAST(payroll_items.matched_user_id AS CHAR), payroll_items.employee_name_raw)) AS employees,
                COALESCE(SUM(payroll_items.gross_earnings), 0) AS gross,
                COALESCE(SUM(payroll_items.total_deductions), 0) AS deductions,
                COALESCE(SUM(payroll_items.net_pay), 0) AS net")
            ->groupBy('division_label')
            ->orderByDesc('gross')
            ->get()
            ->map(fn ($r) => [
                'division'   => $r->division_label,
                'employees'  => (int) $r->employees,
                'gross'      => (float) $r->gross,
                'deductions' => (float) $r->deductions,
                'net'        => (float) $r->net,
            ]);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Gross earnings', 'value' => $rows->sum('gross'), 'format' => 'money'],
            ['label' => 'Deductions', 'value' => $rows->sum('deductions'), 'format' => 'money'],
            ['label' => 'Net pay', 'value' => $rows->sum('net'), 'format' => 'money'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $rows->pluck('division')->all(),
            'datasets' => [['label' => 'Gross earnings', 'data' => $rows->pluck('gross')->all()]],
        ];
    }
}
```

- [ ] **Step 5: `DeductionsSummaryReport`**

```php
<?php

namespace App\Services\Reports\Definitions\Payroll;

use App\Models\User;
use Illuminate\Support\Collection;

class DeductionsSummaryReport extends PayrollReport
{
    /** payroll_items column => label. Constants only, so safe to interpolate into SQL below. */
    private const TYPES = [
        'bir_tax'                 => 'Withholding Tax',
        'gsis_contribution'       => 'GSIS Contribution',
        'philhealth_contribution' => 'PhilHealth Contribution',
        'hdmf_contribution'       => 'Pag-IBIG Contribution',
        'lawop'                   => 'Leave Without Pay (LAWOP)',
        'gsis_salary_loan'        => 'GSIS Salary Loan',
        'gsis_policy_loan'        => 'GSIS Policy Loan',
        'gsis_consolidated_loan'  => 'GSIS Consolidated Loan',
        'gsis_emergency_loan'     => 'GSIS Emergency Loan',
        'gsis_mpl'                => 'GSIS MPL',
        'gsis_gfal'               => 'GSIS GFAL',
        'gsis_cpl'                => 'GSIS CPL',
        'gsis_mpl_lite'           => 'GSIS MPL Lite',
        'hdmf_salary_loan'        => 'Pag-IBIG Salary Loan',
        'hdmf_calamity'           => 'Pag-IBIG Calamity Loan',
        'hdmf_housing'            => 'Pag-IBIG Housing Loan',
        'hdmf_multipurpose'       => 'Pag-IBIG Multipurpose Loan',
        'hdmf_mp2'                => 'Pag-IBIG MP2',
        'landbank_loan'           => 'Landbank Loan',
        'credit_union'            => 'Credit Union',
    ];

    public function key(): string { return 'payroll-deductions-summary'; }
    public function title(): string { return 'Deductions Summary'; }
    public function description(): string { return 'Total withheld per deduction type and how many employees were affected.'; }

    public function columns(): array
    {
        return [
            ['key' => 'deduction', 'label' => 'Deduction', 'format' => 'text'],
            ['key' => 'employees', 'label' => 'Employees', 'format' => 'int'],
            ['key' => 'total', 'label' => 'Total amount', 'format' => 'money'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $selects = [];
        foreach (array_keys(self::TYPES) as $column) {
            $selects[] = "COALESCE(SUM(payroll_items.{$column}), 0) AS {$column}_total";
            $selects[] = "COALESCE(SUM(payroll_items.{$column} > 0), 0) AS {$column}_count";
        }

        $totals = $this->items($filters, $viewer)->selectRaw(implode(', ', $selects))->first();

        return collect(self::TYPES)
            ->map(fn ($label, $column) => [
                'deduction' => $label,
                'employees' => (int) ($totals->{$column.'_count'} ?? 0),
                'total'     => (float) ($totals->{$column.'_total'} ?? 0),
            ])
            ->filter(fn ($r) => $r['total'] > 0)
            ->sortByDesc('total')
            ->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Total deductions', 'value' => $rows->sum('total'), 'format' => 'money'],
            ['label' => 'Deduction types', 'value' => $rows->count(), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->take(8);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('deduction')->all(),
            'datasets' => [['label' => 'Total amount', 'data' => $top->pluck('total')->all()]],
        ];
    }
}
```

- [ ] **Step 6: Register**

```php
        \App\Services\Reports\Definitions\Payroll\PayrollCostByDivisionReport::class,
        \App\Services\Reports\Definitions\Payroll\DeductionsSummaryReport::class,
```

- [ ] **Step 7: Run, expect PASS.** `TEST "PayrollReportsTest|ReportRegistryContractTest"`
  If a deduction column listed in `TYPES` does not exist in `payroll_items`, the query fails with `Unknown column`; drop that one entry from `TYPES` (verify with `SHOW COLUMNS FROM payroll_items`) rather than guessing.

- [ ] **Step 8: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/Reports/Definitions/Payroll config/reports.php tests/Feature/Reports/Definitions/PayrollReportsTest.php
git commit -m "feat(reports): payroll cost by division and deductions summary" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp"
```

---

### Task 10: Whole-feature verification

**Files:** none new (fixes only if something fails).

- [ ] **Step 1: Full report test suite**

`TEST "Reports"` (matches the `tests/Feature/Reports` namespace). Expected: all green. Also run the pre-existing audit-log-related tests so the Reports group change did not break them: `TEST "AuditLog"`.

- [ ] **Step 2: PHP lint of changed files** — use the `/lint` skill. Expected: no syntax errors.

- [ ] **Step 3: Production build** — use the `/build` skill. Expected: success, no warnings about missing imports from `Pages/Reports/*` or `Components/Reports/*`.

- [ ] **Step 4: Seed dev permissions for the owner's account**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan db:seed --class=ReportCenterPermissionSeeder"
```
The owner is an Administrator, who bypasses permission checks, so the sidebar and reports show immediately.

- [ ] **Step 5: Manual checklist for the owner** (dev login is Google-only; do not forge a session). Present this list in the final message:
  1. Sidebar → Reports → **Report Center** opens the catalog with four category groups and 14 cards; search "leave" narrows to 3; category chips filter.
  2. Open **Employee Master & Headcount**: KPI tiles, bar chart by division, table with pagination (15/page); switch Status to "All"; pick a Division.
  3. Open **Monthly DTR Summary**: date presets update the range and re-run without a full page reload; an end date before the start date shows an inline error and keeps the previous results.
  4. Export **PDF**, **Excel**, **CSV** from a report with rows: PDF has the letterhead, filters, KPIs, table and signature lines; the landscape letterhead is used for reports with more than 6 columns (DTR Summary, Leave Turnaround).
  5. Star a report: it appears under Favorites on the catalog; recently viewed shows after visiting a few.
  6. Reports → Audit Logs still opens, and a `report.exported` row appears there after an export.
  7. Log in as an HR-role account and a Division Chief account (via the normal Google flow): the chief sees only their own division in the Division dropdown and the data.

- [ ] **Step 6: Update the Help Center / docs?** Not in scope. Do not create README or doc files.

- [ ] **Step 7: Final commit only if fixes were needed**, staged by path as in previous tasks. Do **not** merge to `main` or push: deploy only when the owner says so. On deploy the new seeder must be run once in production (`php artisan db:seed --class=ReportCenterPermissionSeeder` via ECS exec) because permission seeders are not run automatically; the migration is additive and runs in the pre-deploy task.
