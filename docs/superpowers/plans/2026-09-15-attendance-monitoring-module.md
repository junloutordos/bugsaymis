# Attendance Monitoring Module Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship a role-scoped daily attendance status roster (`/hr/attendance-monitoring`) for HR, Administrator, OCD, and Division Chief, distinct from the existing raw punch-log `/hr/biometric` page.

**Architecture:** A new `AttendanceMonitoringService` builds a roster + summary-count array from `dtr_records`/`users`/`divisions` for a `(divisionId|null, date)` scope. A new `AttendanceMonitoringController` resolves the viewer's scope (campus-wide with optional division filter, or locked to own division) using the same lens pattern `ExecutiveDashboardController` already uses, and renders a new Inertia page that live-updates by reloading its two props when the existing `BiometricPunchRecorded` broadcast fires.

**Tech Stack:** Laravel 12 / PHP 8.4, Vue 3 `<script setup>` + Inertia.js 2, Tailwind CSS 3, Laravel Echo + Soketi (existing `biometric-feed` private channel).

**Spec:** `docs/superpowers/specs/2026-09-15-attendance-monitoring-module-design.md`

## Global Constraints

- Controllers return `Inertia::render(...)` only — never Blade.
- Authorization via `$this->authorize('permission.string')` — this works for any dotted permission name because `AppServiceProvider`'s `Gate::before` checks it against `$user->hasPermission()` globally (confirmed: `BiometricLogController`, `DtrRecordController`, `AllowanceTypeController` already call `$this->authorize()` with plain permission strings, no policy classes involved).
- Query active employees with `User::employees()->where('status', '<>', 'inactive')` (project convention — `status` defaults to `'active'` at the DB level, never `NULL`, so this comparison is always well-defined).
- No `FormData`/multipart uploads — not applicable to this module (no file uploads).
- No TypeScript in Vue files — plain JS only.
- Philippine locale (`en-PH`) for all displayed times/dates.
- Local (client-side) pagination for the roster table, `PER_PAGE = 15`, per the project's documented convention — no server-side pagination for this dataset size.

---

## Existing pieces this plan reuses (do not recreate)

- `DtrRecord` model (`app/Models/HR/DtrRecord.php`) — `attendance_status` values already written by `DTRService`: `present`, `half_day`, `absent`, `on_leave`, `holiday`, `wfh`, `on_official_business`. `late_minutes` is a separate decimal column.
- `User::employees()` scope (`app/Models/User.php`) — excludes Student/Parent accounts.
- `User::division()` / `User::office()` — `belongsTo(Division::class)` / `belongsTo(Office::class)`. `Office` model's display column is `name` (not `office_name`).
- `Division` model — `division_chief_id`, `division_name`, `status` columns; `Division::employees()` is `hasMany(User::class, 'division_id')` (not used directly here, but confirms the FK name).
- `ExecutiveDashboardController::resolveLens()` (`app/Http/Controllers/ExecutiveDashboardController.php:44-58`) — the exact scoping pattern this plan copies: campus-wide lens for `isSuperAdmin()`/`hasRole('OCD')`/no own division, locked-to-own-division otherwise.
- `BiometricPunchRecorded` event (`app/Events/BiometricPunchRecorded.php`) — already broadcasts on private channel `biometric-feed` as `.biometric.punch.recorded` whenever any device (GT200 today, FacePro2 once its own integration ships) records a punch. This plan does not modify the event, only who is allowed to subscribe to it.
- `AppBadge` component (`resources/js/Components/AppBadge.vue`) — `color` prop (`slate|indigo|green|amber|red|orange|blue|purple`), default slot for label text.
- `ExecutiveDashboardPermissionSeeder` (`database/seeders/ExecutiveDashboardPermissionSeeder.php`) — the exact pattern this plan's permission seeder copies: standalone seeder class, not auto-run, run manually via `php artisan db:seed --class=...` after deploy.

## Why a new permission instead of the existing `hr.attendance.view`

`hr.attendance.view` already exists and is already granted to `HR`, `Faculty`, `Staff`, `DivisionChief`, and `OCD` (`database/seeders/RolePermissionSeeder.php` — confirmed via grep, zero other code references it, it's an unused/orphaned permission from an earlier module). Because it's already granted to **Faculty and Staff** (self-service, non-management roles), reusing it here would give every teacher and staff member access to a dashboard showing every other employee's attendance status — a real over-exposure bug, not just an unused permission. This plan creates a distinct `hr.attendance.monitor` permission instead, matching the existing convention of keeping `hr.biometric.manage` separate from `hr.biometric.monitor`.

---

### Task 1: Permission + channel authorization

**Files:**
- Create: `database/seeders/AttendanceMonitoringPermissionSeeder.php`
- Modify: `database/seeders/PermissionsSeeder.php` (add the permission row alongside the other HR ones, for environments that run the full `PermissionsSeeder` fresh)
- Modify: `routes/channels.php:38-40`
- Test: `tests/Feature/HR/AttendanceMonitoringChannelAuthTest.php`

**Interfaces:**
- Produces: permission name `hr.attendance.monitor` (module `HR`), granted to roles `Administrator`, `HR`, `OCD`, `DivisionChief`.

- [ ] **Step 1: Write the failing channel-auth test**

```php
<?php

namespace Tests\Feature\HR;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceMonitoringChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    // .env.testing defaults BROADCAST_CONNECTION to 'null', which trivially
    // authorizes every channel — must force the real pusher driver BEFORE
    // the app boots (routes/channels.php registers against whichever driver
    // is active at boot time), same pattern as SosChannelAuthTest.
    protected function setUp(): void
    {
        putenv('BROADCAST_CONNECTION=pusher');
        putenv('PUSHER_APP_KEY=test-key');
        putenv('PUSHER_APP_SECRET=test-secret');
        putenv('PUSHER_APP_ID=test-app-id');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('BROADCAST_CONNECTION');
        putenv('PUSHER_APP_KEY');
        putenv('PUSHER_APP_SECRET');
        putenv('PUSHER_APP_ID');

        parent::tearDown();
    }

    public function test_user_with_attendance_monitor_permission_can_join_biometric_feed(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.attendance.monitor'],
            ['module' => 'HR', 'description' => 'x']
        );
        $role = Role::firstOrCreate(['name' => 'DivisionChief']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $this->actingAs($user);

        $response = $this->postJson('/broadcasting/auth', [
            'channel_name' => 'private-biometric-feed',
            'socket_id'    => '1234.5678',
        ]);

        $response->assertOk();
    }

    public function test_user_without_any_relevant_permission_is_denied(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->postJson('/broadcasting/auth', [
            'channel_name' => 'private-biometric-feed',
            'socket_id'    => '1234.5678',
        ]);

        $response->assertForbidden();
    }
}
```

- [ ] **Step 2: Run the test to verify the first case fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AttendanceMonitoringChannelAuthTest"`
Expected: `test_user_with_attendance_monitor_permission_can_join_biometric_feed` FAILS (403), `test_user_without_any_relevant_permission_is_denied` already PASSES (existing behavior).

- [ ] **Step 3: Update the channel authorization**

In `routes/channels.php`, change:

```php
Broadcast::channel('biometric-feed', function ($user) {
    return $user->isSuperAdmin() || $user->hasAnyPermission(['hr.biometric.monitor', 'hr.biometric.manage']);
});
```

to:

```php
Broadcast::channel('biometric-feed', function ($user) {
    return $user->isSuperAdmin() || $user->hasAnyPermission([
        'hr.biometric.monitor',
        'hr.biometric.manage',
        'hr.attendance.monitor',
    ]);
});
```

- [ ] **Step 4: Run the test to verify both cases pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AttendanceMonitoringChannelAuthTest"`
Expected: both tests PASS.

- [ ] **Step 5: Add the permission definition to `PermissionsSeeder.php`**

In `database/seeders/PermissionsSeeder.php`, in the `// ── HR — DTR & Biometric (new module) ──` block (around line 260-265), add a new row directly after the `hr.biometric.monitor` line:

```php
            ['module' => 'HR',     'name' => 'hr.attendance.monitor', 'description' => 'View the daily attendance status roster (present/late/absent/on leave)'],
```

- [ ] **Step 6: Create the standalone permission seeder**

```php
<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * hr.attendance.monitor — the Attendance Monitoring daily status roster
 * (HR / Administrator / OCD / Division Chief). Prod never auto-seeds: run
 * manually via ECS exec after deploy.
 */
class AttendanceMonitoringPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::updateOrCreate(
            ['name' => 'hr.attendance.monitor'],
            [
                'module'      => 'HR',
                'description' => 'View the daily attendance status roster (present/late/absent/on leave)',
            ]
        );

        foreach (['Administrator', 'HR', 'OCD', 'DivisionChief'] as $roleName) {
            Role::where('name', $roleName)->first()
                ?->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }
}
```

- [ ] **Step 7: Run the seeder in dev**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan db:seed --class=AttendanceMonitoringPermissionSeeder"`
Expected: `INFO  Seeding database.` with no errors.

- [ ] **Step 8: Commit**

```bash
git add database/seeders/AttendanceMonitoringPermissionSeeder.php database/seeders/PermissionsSeeder.php routes/channels.php tests/Feature/HR/AttendanceMonitoringChannelAuthTest.php
git commit -m "feat(attendance-monitoring): add hr.attendance.monitor permission + channel auth"
```

---

### Task 2: `AttendanceMonitoringService` — roster + summary builder

**Files:**
- Create: `app/Services/HR/AttendanceMonitoringService.php`
- Test: `tests/Feature/HR/AttendanceMonitoringServiceTest.php`

**Interfaces:**
- Consumes: `App\Models\User` (`employees()` scope, `division()`, `office()`), `App\Models\HR\DtrRecord` (`user_id`, `work_date`, `attendance_status`, `late_minutes`, `time_in_am`, `time_out_am`, `time_in_pm`, `time_out_pm`, `hours_worked`).
- Produces: `AttendanceMonitoringService::buildRoster(?int $divisionId, string $date): array` returning `['roster' => array<int, array{user_id:int, name:string, division:?string, office:?string, time_in_am:?string, time_out_am:?string, time_in_pm:?string, time_out_pm:?string, hours_worked:?string, late_minutes:?string, status:string, status_label:string}>, 'summary' => array<string,int>]`. `summary` always has one key per known status (including `not_yet_recorded`), value 0 if no employee currently has that status.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\User;
use App\Services\HR\AttendanceMonitoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceMonitoringServiceTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceMonitoringService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(AttendanceMonitoringService::class);
    }

    public function test_employee_with_dtr_record_shows_its_attendance_status(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        DtrRecord::create([
            'user_id'           => $user->id,
            'work_date'         => '2026-01-05',
            'attendance_status' => 'present',
            'late_minutes'      => 0,
        ]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('present', $row['status']);
        $this->assertSame('Present', $row['status_label']);
    }

    public function test_today_with_no_dtr_record_shows_not_yet_recorded(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $today = now()->toDateString();

        $result = $this->service->buildRoster(null, $today);

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('not_yet_recorded', $row['status']);
    }

    public function test_past_date_with_no_dtr_record_shows_absent(): void
    {
        $user = User::factory()->create(['status' => 'active']);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('absent', $row['status']);
    }

    public function test_division_filter_restricts_roster_to_that_division(): void
    {
        $divisionA = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $divisionB = Division::create(['division_name' => 'Division B', 'status' => 'active']);

        $userA = User::factory()->create(['status' => 'active', 'division_id' => $divisionA->id]);
        $userB = User::factory()->create(['status' => 'active', 'division_id' => $divisionB->id]);

        $result = $this->service->buildRoster($divisionA->id, '2026-01-05');

        $ids = collect($result['roster'])->pluck('user_id');
        $this->assertTrue($ids->contains($userA->id));
        $this->assertFalse($ids->contains($userB->id));
    }

    public function test_summary_counts_match_roster_statuses(): void
    {
        $u1 = User::factory()->create(['status' => 'active']);
        $u2 = User::factory()->create(['status' => 'active']);

        DtrRecord::create(['user_id' => $u1->id, 'work_date' => '2026-01-05', 'attendance_status' => 'present', 'late_minutes' => 0]);
        DtrRecord::create(['user_id' => $u2->id, 'work_date' => '2026-01-05', 'attendance_status' => 'on_leave', 'late_minutes' => 0]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $this->assertSame(1, $result['summary']['present']);
        $this->assertSame(1, $result['summary']['on_leave']);
        $this->assertSame(0, $result['summary']['absent']);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AttendanceMonitoringServiceTest"`
Expected: FAIL — `Target class [App\Services\HR\AttendanceMonitoringService] does not exist.`

- [ ] **Step 3: Implement the service**

```php
<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\User;

class AttendanceMonitoringService
{
    private const STATUS_LABELS = [
        'present'               => 'Present',
        'half_day'              => 'Half Day',
        'absent'                => 'Absent',
        'on_leave'              => 'On Leave',
        'holiday'               => 'Holiday',
        'wfh'                   => 'WFH',
        'on_official_business'  => 'Official Business',
        'not_yet_recorded'      => 'Not Yet Recorded',
    ];

    /** @return array{roster: array<int, array<string, mixed>>, summary: array<string, int>} */
    public function buildRoster(?int $divisionId, string $date): array
    {
        $isToday = $date === now()->toDateString();

        $users = User::employees()
            ->where('status', '<>', 'inactive')
            ->when($divisionId, fn ($q) => $q->where('division_id', $divisionId))
            ->with(['division:id,division_name', 'office:id,name'])
            ->orderBy('name')
            ->get();

        $records = DtrRecord::whereIn('user_id', $users->pluck('id'))
            ->where('work_date', $date)
            ->get()
            ->keyBy('user_id');

        $roster = $users->map(function (User $user) use ($records, $isToday) {
            $record = $records->get($user->id);

            $status = $record
                ? $record->attendance_status
                : ($isToday ? 'not_yet_recorded' : 'absent');

            return [
                'user_id'      => $user->id,
                'name'         => $user->name,
                'division'     => $user->division?->division_name,
                'office'       => $user->office?->name,
                'time_in_am'   => $record?->time_in_am,
                'time_out_am'  => $record?->time_out_am,
                'time_in_pm'   => $record?->time_in_pm,
                'time_out_pm'  => $record?->time_out_pm,
                'hours_worked' => $record?->hours_worked,
                'late_minutes' => $record?->late_minutes,
                'status'       => $status,
                'status_label' => self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status)),
            ];
        })->values()->all();

        $summary = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        foreach ($roster as $row) {
            $summary[$row['status']] = ($summary[$row['status']] ?? 0) + 1;
        }

        return ['roster' => $roster, 'summary' => $summary];
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AttendanceMonitoringServiceTest"`
Expected: all 5 tests PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/HR/AttendanceMonitoringService.php tests/Feature/HR/AttendanceMonitoringServiceTest.php
git commit -m "feat(attendance-monitoring): add AttendanceMonitoringService roster builder"
```

---

### Task 3: `AttendanceMonitoringController` + route + role scoping

**Files:**
- Create: `app/Http/Controllers/HR/AttendanceMonitoringController.php`
- Modify: `routes/web.php` (inside the existing `Route::middleware(['auth', 'verified'])->prefix('hr')->name('hr.')->group(...)` block that already contains the `/biometric` and `/dtr` routes, around line 2277-2300)
- Test: `tests/Feature/HR/AttendanceMonitoringControllerTest.php`

**Interfaces:**
- Consumes: `AttendanceMonitoringService::buildRoster(?int $divisionId, string $date): array` (Task 2).
- Produces: route `hr.attendance-monitoring.index` (`GET /hr/attendance-monitoring`), Inertia page `HR/AttendanceMonitoring/Index` with props `roster`, `summary`, `date`, `lens: {campus: bool, divisionId: ?int}`, `divisions: array<{id:int, division_name:string}>`, `canViewDtr: bool`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceMonitoringControllerTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $roleName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.attendance.monitor'],
            ['module' => 'HR', 'description' => 'x']
        );
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_division_chief_only_sees_own_division_and_cannot_override_it(): void
    {
        $divisionA = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $divisionB = Division::create(['division_name' => 'Division B', 'status' => 'active']);

        $chief = $this->userWithRole('DivisionChief');
        $divisionA->update(['division_chief_id' => $chief->id]);

        $employeeA = User::factory()->create(['status' => 'active', 'division_id' => $divisionA->id]);
        $employeeB = User::factory()->create(['status' => 'active', 'division_id' => $divisionB->id]);

        $this->actingAs($chief)
            ->get(route('hr.attendance-monitoring.index', ['division_id' => $divisionB->id, 'date' => '2026-01-05']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/AttendanceMonitoring/Index')
                ->where('lens.campus', false)
                ->where('lens.divisionId', $divisionA->id)
                ->where('roster', fn ($roster) => collect($roster)->pluck('user_id')->contains($employeeA->id)
                    && ! collect($roster)->pluck('user_id')->contains($employeeB->id)));
    }

    public function test_ocd_sees_campus_wide_and_can_filter_by_division(): void
    {
        $division = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $employee = User::factory()->create(['status' => 'active', 'division_id' => $division->id]);

        $this->actingAs($this->userWithRole('OCD'))
            ->get(route('hr.attendance-monitoring.index', ['date' => '2026-01-05']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lens.campus', true)
                ->where('roster', fn ($roster) => collect($roster)->pluck('user_id')->contains($employee->id)));
    }

    public function test_user_without_permission_gets_403(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('hr.attendance-monitoring.index'))
            ->assertForbidden();
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AttendanceMonitoringControllerTest"`
Expected: FAIL — route `hr.attendance-monitoring.index` not defined.

- [ ] **Step 3: Implement the controller**

```php
<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Services\HR\AttendanceMonitoringService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class AttendanceMonitoringController extends Controller
{
    public function __construct(private readonly AttendanceMonitoringService $monitoring)
    {
    }

    public function index(Request $request)
    {
        $this->authorize('hr.attendance.monitor');

        [$divisionId, $isCampusLens] = $this->resolveLens($request);

        $date = $request->filled('date') ? $request->string('date')->toString() : Carbon::today()->toDateString();

        $data = $this->monitoring->buildRoster($divisionId, $date);

        return Inertia::render('HR/AttendanceMonitoring/Index', array_merge($data, [
            'date' => $date,
            'lens' => [
                'campus'     => $isCampusLens,
                'divisionId' => $divisionId,
            ],
            'divisions' => $isCampusLens
                ? Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name'])
                : [],
            'canViewDtr' => $request->user()->hasAnyPermission(['hr.dtr.view', 'hr.dtr.manage']),
        ]));
    }

    /**
     * Administrator / OCD / HR: campus-wide, optionally filtered to one
     * division. A Division Chief is locked to their own division. Mirrors
     * ExecutiveDashboardController::resolveLens().
     *
     * @return array{0: ?int, 1: bool}
     */
    private function resolveLens(Request $request): array
    {
        $user = $request->user();

        $ownDivisionId = Division::where('division_chief_id', $user->id)->value('id');
        $isCampusLens  = $user->isSuperAdmin() || $user->hasRole('OCD') || $user->hasRole('HR') || ! $ownDivisionId;

        $divisionId = $isCampusLens
            ? ($request->integer('division_id') ?: null)
            : $ownDivisionId;

        return [$divisionId, $isCampusLens];
    }
}
```

- [ ] **Step 4: Register the route**

In `routes/web.php`, inside the `Route::middleware(['auth', 'verified'])->prefix('hr')->name('hr.')->group(function () { ... })` block, directly after the `// ── Biometric Logs ──` section (around line 2283), add:

```php
    // ── Attendance Monitoring ─────────────────────────────────────────────────
    Route::middleware('permission:hr.attendance.monitor')->group(function () {
        Route::get('/attendance-monitoring', [\App\Http\Controllers\HR\AttendanceMonitoringController::class, 'index'])
            ->name('attendance-monitoring.index');
    });
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AttendanceMonitoringControllerTest"`
Expected: all 3 tests PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/HR/AttendanceMonitoringController.php routes/web.php tests/Feature/HR/AttendanceMonitoringControllerTest.php
git commit -m "feat(attendance-monitoring): add controller, route, and role-scoped lens"
```

---

### Task 4: Frontend page + navigation entry

**Files:**
- Create: `resources/js/Pages/HR/AttendanceMonitoring/Index.vue`
- Modify: `resources/js/Layouts/navigation.js` (add a nav entry next to the existing "Biometric Logs" entry, around line 545-551)

**Interfaces:**
- Consumes: Inertia props `roster`, `summary`, `date`, `lens`, `divisions`, `canViewDtr` (Task 3). Named route `hr.attendance-monitoring.index` and `hr.dtr.show` (existing, for drill-down).
- Consumes: existing `Echo.private('biometric-feed').listen('.biometric.punch.recorded', ...)` channel (Task 1 grants this permission's holders access to it).

- [ ] **Step 1: Create the Vue page**

```vue
<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'

const props = defineProps({
  roster: { type: Array, default: () => [] },
  summary: { type: Object, default: () => ({}) },
  date: String,
  lens: Object,
  divisions: { type: Array, default: () => [] },
  canViewDtr: Boolean,
})

const STATUS_COLORS = {
  present: 'green',
  half_day: 'amber',
  absent: 'red',
  on_leave: 'blue',
  holiday: 'purple',
  wfh: 'indigo',
  on_official_business: 'orange',
  not_yet_recorded: 'slate',
}

function statusColor(status) {
  return STATUS_COLORS[status] ?? 'slate'
}

function statusLabel(status) {
  return status.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
}

const selectedDate = ref(props.date)
const selectedDivisionId = ref(props.lens.divisionId ?? '')

function applyFilters() {
  router.get(route('hr.attendance-monitoring.index'), {
    date: selectedDate.value,
    division_id: selectedDivisionId.value || undefined,
  }, { preserveState: true, preserveScroll: true })
}

// ── Local pagination (project convention) ───────────────────────────────
const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(props.roster.length / PER_PAGE)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return props.roster.slice(start, start + PER_PAGE)
})

// ── Live updates ─────────────────────────────────────────────────────────
// A punch event only tells us a user/time — not the freshly computed
// attendance_status — so we reload the two server-computed props instead
// of trying to duplicate DTRService's status logic in the browser.
// Debounced because a device backlog replay can fire many punch events in
// a burst.
let reloadTimer = null

function scheduleReload() {
  if (reloadTimer) clearTimeout(reloadTimer)
  reloadTimer = setTimeout(() => {
    router.reload({ only: ['roster', 'summary'], preserveScroll: true, preserveState: true })
  }, 800)
}

function subscribeToLiveUpdates() {
  if (!window.Echo) return
  window.Echo.private('biometric-feed')
    .listen('.biometric.punch.recorded', () => {
      scheduleReload()
    })
}

onMounted(() => {
  subscribeToLiveUpdates()
})

onUnmounted(() => {
  if (reloadTimer) clearTimeout(reloadTimer)
  window.Echo?.leaveChannel('private-biometric-feed')
})

function formatTime(t) {
  if (!t) return '—'
  return new Date(`2000-01-01T${t}`).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}

function dtrRoute(userId) {
  return route('hr.dtr.show', userId)
}
</script>

<template>
  <Head title="Attendance Monitoring" />
  <AdminLayout title="Attendance Monitoring">
    <div class="space-y-6">
      <div class="flex flex-wrap items-end gap-4">
        <div>
          <label class="block text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Date</label>
          <input
            v-model="selectedDate"
            type="date"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            @change="applyFilters"
          />
        </div>
        <div v-if="lens.campus">
          <label class="block text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Division</label>
          <select
            v-model="selectedDivisionId"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            @change="applyFilters"
          >
            <option value="">All Divisions</option>
            <option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.division_name }}</option>
          </select>
        </div>
      </div>

      <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        <div
          v-for="(count, status) in summary"
          :key="status"
          class="rounded-lg border border-slate-200 bg-white p-3"
        >
          <AppBadge :color="statusColor(status)">{{ statusLabel(status) }}</AppBadge>
          <div class="mt-2 text-xl font-semibold text-slate-800">{{ count }}</div>
        </div>
      </div>

      <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-200">
          <thead>
            <tr>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Name</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Division</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Office</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">AM</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">PM</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Late (min)</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="row in displayed" :key="row.user_id">
              <td class="px-4 py-2 text-sm">
                <a v-if="canViewDtr" :href="dtrRoute(row.user_id)" class="text-indigo-600 hover:underline">{{ row.name }}</a>
                <span v-else>{{ row.name }}</span>
              </td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ row.division ?? '—' }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ row.office ?? '—' }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ formatTime(row.time_in_am) }} – {{ formatTime(row.time_out_am) }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ formatTime(row.time_in_pm) }} – {{ formatTime(row.time_out_pm) }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ row.late_minutes ?? 0 }}</td>
              <td class="px-4 py-2 text-sm">
                <AppBadge :color="statusColor(row.status)">{{ row.status_label }}</AppBadge>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="totalPages > 1" class="flex items-center justify-between text-sm text-slate-600">
        <button
          class="px-3 py-1 rounded-lg border border-slate-200 disabled:opacity-40"
          :disabled="currentPage === 1"
          @click="currentPage--"
        >Previous</button>
        <span>Page {{ currentPage }} of {{ totalPages }}</span>
        <button
          class="px-3 py-1 rounded-lg border border-slate-200 disabled:opacity-40"
          :disabled="currentPage === totalPages"
          @click="currentPage++"
        >Next</button>
      </div>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Add the navigation entry**

In `resources/js/Layouts/navigation.js`, directly after the existing "Biometric Logs" entry (around line 545-551), add:

```js
      {
        label: "Attendance Monitoring",
        routeName: "hr.attendance-monitoring.index",
        href: route('hr.attendance-monitoring.index'),
        icon: ClipboardDocumentCheckIcon,
        permissions: ["hr.attendance.monitor"],
      },
```

(`ClipboardDocumentCheckIcon` is already imported at the top of this file — no new import needed.)

- [ ] **Step 3: Build the frontend and verify no compile errors**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && npm run build"`
Expected: build completes with no errors.

- [ ] **Step 4: Manual verification**

Log in as a seeded `DivisionChief` user (must have run Task 1's seeder) and visit `/hr/attendance-monitoring`:
- Confirm the roster shows only that division's active employees.
- Confirm no division filter dropdown is shown.
- Confirm today's employees with no punch yet show "Not Yet Recorded", not "Absent".
- Log in as `OCD` or `Administrator` and confirm the division filter dropdown appears and campus-wide roster loads.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Pages/HR/AttendanceMonitoring/Index.vue resources/js/Layouts/navigation.js
git commit -m "feat(attendance-monitoring): add roster page with live updates and nav entry"
```

---

## Self-Review Notes

- **Spec coverage:** role scoping (Task 3), daily roster + status classification + "Not Yet Recorded" rule (Task 2), summary cards (Task 4/Vue), live updates via existing broadcast (Task 1 channel fix + Task 4 subscription), drill-down respecting `hr.dtr.*` access (Task 3 `canViewDtr` prop + Task 4 conditional link), new distinct permission with rationale documented (Task 1). All spec sections have a corresponding task.
- **Drill-down simplification:** the spec allowed either a link to `/dtr/{user}/show` or "an inline expand" as a fallback for viewers without `hr.dtr.*` access. This plan implements the simpler of the two (plain, non-clickable name) rather than building a second inline detail view — it satisfies the spec's actual requirement (no broken/403 link) without extra UI surface for a fallback case. Flagged here rather than silently deviating.
- **Type consistency:** `AttendanceMonitoringService::buildRoster()`'s return shape (`user_id`, `name`, `division`, `office`, `time_in_am`, `time_out_am`, `time_in_pm`, `time_out_pm`, `hours_worked`, `late_minutes`, `status`, `status_label`) is used identically by the controller (Task 3, passed straight through via `array_merge`) and the Vue page (Task 4, `row.*` accessors) — no renaming between tasks.
- **No placeholders:** every step has complete, runnable code — no TBD/TODO, no "add appropriate validation" prose steps.
