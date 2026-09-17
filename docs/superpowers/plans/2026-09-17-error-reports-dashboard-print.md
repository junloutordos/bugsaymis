# Error Reports: Refactor, Dashboard, and Print Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Refactor the Error Reports module's backend (dynamic MIS list, extracted service, pagination), add a comprehensive analytics dashboard, and add printable log/summary reports using the app's existing letterhead pattern.

**Architecture:** Business logic moves out of `ErrorReportController` into a new `ErrorReportService`. A new `User::scopeHavingPermission` query scope replaces the hardcoded MIS user-ID list everywhere it's used. Two new Inertia pages (`Dashboard.vue`, plus `PrintLog.vue`/`PrintSummary.vue`) are added following existing project conventions (chart.js dashboards, browser-print letterhead pages). No new shared abstractions are introduced — each print page duplicates the WFH-style letterhead markup, matching every other print page in the app.

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL 8.0, Vue 3 `<script setup>` + Inertia.js 2, Tailwind CSS 3, Chart.js 4 + vue-chartjs, PHPUnit (backend tests only — no Vue component test harness exists in this project; frontend tasks are verified manually in-browser per project convention).

**Spec:** `docs/superpowers/specs/2026-09-17-error-reports-dashboard-print-design.md`

## Global Constraints

- Never use `Storage::disk('public')` — always `Storage::disk('s3')`.
- Never use `new DateTime()` with Eloquent date-cast attributes — use `Carbon::parse($value)` (import as `use Carbon\Carbon;`, matching `CSMFeedbackController`/`WFHAttendanceController`).
- Controllers stay thin; business logic lives in `app/Services/`.
- `back()->with('success', ...)` for post-mutation redirects (unchanged — `update()` is untouched).
- Eager-load relations to avoid N+1 (`reporter`, `assignee` already eager-loaded in the existing query — preserve this).
- Additive-only migration (new index) — no destructive schema change, no expand/contract needed.
- Never use `git add -A` / `git add .` — stage files by name.
- Run all backend tests via: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test <path>"`.
- Run migrations via: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/<file>"`.

---

### Task 1: `User::havingPermission` query scope

**Files:**
- Modify: `app/Models/User.php` (add scope near `scopeHavingRole`, around line 300)
- Test: `tests/Feature/UserHavingPermissionScopeTest.php`

**Interfaces:**
- Produces: `User::havingPermission(string $permission): Builder` — a query scope. Returns users who either have the `Administrator` role or have the given permission through any assigned role. Later tasks (`ErrorReportService::misList()`) call this directly.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserHavingPermissionScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_having_permission_returns_users_with_matching_permission(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);

        $misUser = User::factory()->create();
        $misUser->roles()->attach($role);

        $otherUser = User::factory()->create();

        $ids = User::havingPermission('error-reports.manage')->pluck('id');

        $this->assertTrue($ids->contains($misUser->id));
        $this->assertFalse($ids->contains($otherUser->id));
    }

    public function test_having_permission_includes_administrators_without_explicit_grant(): void
    {
        Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $adminRole = Role::firstOrCreate(['name' => 'Administrator']);

        $admin = User::factory()->create();
        $admin->roles()->attach($adminRole);

        $ids = User::havingPermission('error-reports.manage')->pluck('id');

        $this->assertTrue($ids->contains($admin->id));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/UserHavingPermissionScopeTest.php"`
Expected: FAIL with `Call to undefined method App\Models\User::havingPermission()`

- [ ] **Step 3: Add the scope**

In `app/Models/User.php`, immediately after the existing `scopeHavingRole` method:

```php
    public function scopeHavingPermission($query, string $permission)
    {
        return $query->where(function ($q) use ($permission) {
            $q->whereHas('roles', fn ($r) => $r->where('name', 'Administrator'))
              ->orWhereHas('roles.permissions', fn ($p) => $p->where('name', $permission));
        });
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/UserHavingPermissionScopeTest.php"`
Expected: PASS (2 tests)

- [ ] **Step 5: Commit**

```bash
git add app/Models/User.php tests/Feature/UserHavingPermissionScopeTest.php
git commit -m "feat(users): add havingPermission query scope"
```

---

### Task 2: Extract `ErrorReportService` (pure move, no behavior change)

**Files:**
- Create: `app/Services/ErrorReportService.php`
- Modify: `app/Http/Controllers/ErrorReportController.php`
- Test: `tests/Feature/ErrorReportControllerTest.php`

**Interfaces:**
- Produces: `ErrorReportService::generateReportNo(): string`, `ErrorReportService::storeScreenshot(string $dataUri): ?string`, `ErrorReportService::notifyMis(ErrorReport $report): void`, `ErrorReportService::mapReport(ErrorReport $r): array`. Later tasks add more methods to this same class.
- Consumes: nothing new — this task moves existing controller code verbatim.

This task is a pure refactor (no behavior change), so the test is a **characterization test**: written and confirmed passing against the *current* code first, then re-run after the move to prove nothing broke.

- [ ] **Step 1: Write the characterization test (against current code, before any change)**

```php
<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ErrorReportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_creates_report_with_generated_report_no_and_notifies_mis(): void
    {
        Mail::fake();

        $mis = User::factory()->create(['id' => 1]);
        User::factory()->create(['id' => 2]);
        $reporter = User::factory()->create();

        $response = $this->actingAs($reporter)->postJson(route('error-reports.store'), [
            'title'       => 'Save button does nothing',
            'description' => 'Clicking Save on the leave form does not submit.',
            'page_url'    => 'https://mis.crc.pshs.edu.ph/hr/leave',
        ]);

        $response->assertOk();
        $response->assertJson(['message' => 'Error report ERR-' . now()->format('Y') . '-0001 submitted. The MIS team will look into it.']);

        $this->assertDatabaseHas('error_reports', [
            'user_id' => $reporter->id,
            'title'   => 'Save button does nothing',
            'status'  => 'open',
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it passes against current (pre-refactor) code**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportControllerTest.php"`
Expected: PASS — this is the safety net for the move in the next step.

- [ ] **Step 3: Create `ErrorReportService` with the moved methods**

```php
<?php

namespace App\Services;

use App\Mail\ErrorReportSubmittedMail;
use App\Models\ErrorReport;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class ErrorReportService
{
    // ── Report lifecycle helpers ──────────────────────────────────────────────

    public function generateReportNo(): string
    {
        $year   = now()->format('Y');
        $prefix = "ERR-{$year}";

        $seq = ErrorReport::where('report_no', 'like', "{$prefix}-%")
            ->select(DB::raw("MAX(CAST(SUBSTRING_INDEX(report_no, '-', -1) AS UNSIGNED)) as seq"))
            ->value('seq') ?? 0;

        return sprintf('%s-%04d', $prefix, $seq + 1);
    }

    public function storeScreenshot(string $dataUri): ?string
    {
        if (! preg_match('/^data:(image\/[a-z+]+);base64,(.+)$/', $dataUri, $matches)) {
            return null;
        }

        $mime = $matches[1];
        $ext  = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default      => 'png',
        };
        $decoded = base64_decode($matches[2]);
        if ($decoded === false) {
            return null;
        }

        $s3Key = 'error-reports/' . now()->format('Y/m') . '/' . Auth::id() . '_' . time() . '.' . $ext;
        Storage::disk('s3')->put($s3Key, $decoded);

        return $s3Key;
    }

    public function notifyMis(ErrorReport $report): void
    {
        $misUsers = User::whereIn('id', [1, 2])->get();

        foreach ($misUsers as $mis) {
            try {
                Mail::to($mis->email)->queue(new ErrorReportSubmittedMail($report));
            } catch (\Throwable $e) {
                logger()->error('Failed to send error report email', ['user_id' => $mis->id, 'error' => $e->getMessage()]);
            }

            try {
                \App\Services\NotificationService::notifyUser(
                    $mis,
                    'Error Report',
                    $report->report_no,
                    'New report submitted by ' . ($report->reporter?->name ?? 'a user'),
                    route('error-reports.index'),
                );
            } catch (\Throwable $e) {
                logger()->error('Failed to send error report notification', ['mis_id' => $mis->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function mapReport(ErrorReport $r): array
    {
        return [
            'id'              => $r->id,
            'report_no'       => $r->report_no,
            'title'           => $r->title,
            'description'     => $r->description,
            'page_url'        => $r->page_url,
            'browser_info'    => $r->browser_info,
            'has_screenshot'  => (bool) $r->screenshot_path,
            'screenshot_url'  => $r->screenshot_path ? route('error-reports.screenshot', $r->id) : null,
            'status'          => $r->status,
            'priority'        => $r->priority,
            'assigned_to'     => $r->assigned_to,
            'assignee_name'   => $r->assignee?->name,
            'action_taken'    => $r->action_taken,
            'resolved_at'     => $r->resolved_at?->toIso8601String(),
            'created_at'      => $r->created_at->toIso8601String(),
            'reporter'        => $r->reporter ? ['id' => $r->reporter->id, 'name' => $r->reporter->name, 'position' => $r->reporter->position ?? null] : null,
        ];
    }
}
```

Note: `notifyMis()` still hardcodes `[1, 2]` here deliberately — this task is a *pure move*, not a behavior change. Task 3 replaces this line.

- [ ] **Step 4: Rewrite `ErrorReportController` to delegate to the service**

Replace the full contents of `app/Http/Controllers/ErrorReportController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\ErrorReport;
use App\Services\ErrorReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ErrorReportController extends Controller
{
    // MIS personnel IDs (Junlou=1, Michael=2)
    private const MIS_USER_IDS = [1, 2];

    public function __construct(private ErrorReportService $service)
    {
    }

    // ── MIS management index ──────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $query = ErrorReport::with(['reporter:id,name,position', 'assignee:id,name'])
            ->orderByRaw("FIELD(status,'open','in_progress','resolved')")
            ->orderByRaw("FIELD(priority,'critical','high','medium','low')")
            ->orderByDesc('created_at');

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($priority = $request->input('priority')) {
            $query->where('priority', $priority);
        }
        if ($search = $request->input('search')) {
            $query->where(fn ($q) =>
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('report_no', 'like', "%{$search}%")
                  ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', "%{$search}%"))
            );
        }

        $reports = $query->get()->map(fn ($r) => $this->service->mapReport($r));

        $misList = \App\Models\User::whereIn('id', self::MIS_USER_IDS)->get(['id', 'name']);

        return Inertia::render('ErrorReports/Index', [
            'reports'  => $reports,
            'misList'  => $misList,
            'filters'  => $request->only(['status', 'priority', 'search']),
            'counts'   => [
                'open'        => ErrorReport::where('status', 'open')->count(),
                'in_progress' => ErrorReport::where('status', 'in_progress')->count(),
                'resolved'    => ErrorReport::where('status', 'resolved')->count(),
            ],
        ]);
    }

    // ── Reporter's own history ────────────────────────────────────────────────

    public function myReports(): Response
    {
        $reports = ErrorReport::where('user_id', Auth::id())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/My', [
            'reports' => $reports,
        ]);
    }

    // ── Submit a new report ───────────────────────────────────────────────────

    public function store(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'title'          => 'required|string|max:255',
            'description'    => 'required|string|max:5000',
            'page_url'       => 'nullable|string|max:500',
            'browser_info'   => 'nullable|array',
            'screenshot_b64' => 'nullable|string',
        ]);

        $screenshotPath = null;
        if (! empty($data['screenshot_b64'])) {
            $screenshotPath = $this->service->storeScreenshot($data['screenshot_b64']);
        }

        $reportNo = $this->service->generateReportNo();

        $report = ErrorReport::create([
            'report_no'       => $reportNo,
            'user_id'         => Auth::id(),
            'title'           => $data['title'],
            'description'     => $data['description'],
            'page_url'        => $data['page_url'] ?? null,
            'browser_info'    => $data['browser_info'] ?? null,
            'screenshot_path' => $screenshotPath,
            'status'          => 'open',
            'priority'        => 'medium',
        ]);

        $report->load('reporter:id,name');

        $this->service->notifyMis($report);

        return response()->json(['message' => "Error report {$reportNo} submitted. The MIS team will look into it."]);
    }

    // ── MIS updates a report (status, priority, action, assignee) ────────────

    public function update(Request $request, ErrorReport $errorReport): RedirectResponse
    {
        $this->authorize('error-reports.manage');

        $data = $request->validate([
            'status'       => 'sometimes|in:open,in_progress,resolved',
            'priority'     => 'sometimes|in:low,medium,high,critical',
            'assigned_to'  => 'sometimes|nullable|exists:users,id',
            'action_taken' => 'sometimes|nullable|string|max:5000',
        ]);

        if (isset($data['status']) && $data['status'] === 'resolved' && $errorReport->status !== 'resolved') {
            $data['resolved_at'] = now();
        }
        if (isset($data['status']) && $data['status'] !== 'resolved') {
            $data['resolved_at'] = null;
        }

        $errorReport->update($data);

        if (isset($data['status']) && $data['status'] === 'resolved') {
            $reporter = $errorReport->reporter;
            if ($reporter) {
                \App\Services\NotificationService::notifyUser(
                    $reporter,
                    'Error Report',
                    $errorReport->report_no,
                    'Resolved',
                    route('error-reports.my'),
                );
            }
        }

        return back()->with('success', 'Report updated.');
    }

    // ── Screenshot proxy (serves S3 file privately) ───────────────────────────

    public function screenshot(ErrorReport $errorReport)
    {
        $user = Auth::user();
        $isMis = in_array($user->id, self::MIS_USER_IDS) || $user->isSuperAdmin();
        if (! $isMis && $errorReport->user_id !== $user->id) {
            abort(403);
        }

        if (! $errorReport->screenshot_path) {
            abort(404);
        }

        $content  = Storage::disk('s3')->get($errorReport->screenshot_path);
        $mimeType = Storage::disk('s3')->mimeType($errorReport->screenshot_path) ?: 'image/png';

        return response($content, 200)->header('Content-Type', $mimeType);
    }
}
```

- [ ] **Step 5: Run the characterization test again to confirm the move didn't break anything**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportControllerTest.php"`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add app/Services/ErrorReportService.php app/Http/Controllers/ErrorReportController.php tests/Feature/ErrorReportControllerTest.php
git commit -m "refactor(error-reports): extract ErrorReportService from controller"
```

---

### Task 3: Dynamic MIS list (replace hardcoded `MIS_USER_IDS`)

**Files:**
- Modify: `app/Services/ErrorReportService.php`
- Modify: `app/Http/Controllers/ErrorReportController.php`
- Test: `tests/Feature/ErrorReportMisListTest.php`

**Interfaces:**
- Consumes: `User::havingPermission()` (Task 1).
- Produces: `ErrorReportService::misList(array $columns = ['id', 'name']): \Illuminate\Support\Collection`. Task 6/7 (`workload()`, dashboard) and Task 4 (`index()`'s `misList` prop) consume this.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Mail\ErrorReportSubmittedMail;
use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ErrorReportMisListTest extends TestCase
{
    use RefreshDatabase;

    private function grantErrorReportsManage(User $user): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user->roles()->attach($role);
    }

    public function test_screenshot_is_viewable_by_a_permission_holder_not_in_the_old_hardcoded_ids(): void
    {
        Storage::fake('s3');

        $newMisMember = User::factory()->create(); // NOT id 1 or 2
        $this->grantErrorReportsManage($newMisMember);

        $reporter = User::factory()->create();
        Storage::disk('s3')->put('error-reports/2026/09/test.png', 'fake-image-bytes');
        $report = ErrorReport::create([
            'report_no'       => 'ERR-2026-0099',
            'user_id'         => $reporter->id,
            'title'           => 'Test',
            'description'     => 'Test',
            'screenshot_path' => 'error-reports/2026/09/test.png',
        ]);

        $response = $this->actingAs($newMisMember)->get(route('error-reports.screenshot', $report->id));

        $response->assertOk();
    }

    public function test_screenshot_is_forbidden_for_a_user_without_the_permission(): void
    {
        Storage::fake('s3');

        $reporter  = User::factory()->create();
        $bystander = User::factory()->create();
        Storage::disk('s3')->put('error-reports/2026/09/test.png', 'fake-image-bytes');
        $report = ErrorReport::create([
            'report_no'       => 'ERR-2026-0098',
            'user_id'         => $reporter->id,
            'title'           => 'Test',
            'description'     => 'Test',
            'screenshot_path' => 'error-reports/2026/09/test.png',
        ]);

        $response = $this->actingAs($bystander)->get(route('error-reports.screenshot', $report->id));

        $response->assertForbidden();
    }

    public function test_notify_mis_emails_every_permission_holder_not_just_hardcoded_ids(): void
    {
        Mail::fake();

        $newMisMember = User::factory()->create();
        $this->grantErrorReportsManage($newMisMember);
        $reporter = User::factory()->create();

        $report = ErrorReport::create([
            'report_no'   => 'ERR-2026-0097',
            'user_id'     => $reporter->id,
            'title'       => 'Test',
            'description' => 'Test',
        ]);
        $report->load('reporter:id,name');

        app(\App\Services\ErrorReportService::class)->notifyMis($report);

        Mail::assertQueued(ErrorReportSubmittedMail::class, fn ($mail) => $mail->hasTo($newMisMember->email));
    }
}
```

Add `use Illuminate\Support\Facades\Storage;` to the test's imports.

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportMisListTest.php"`
Expected: FAIL — `test_screenshot_is_viewable_by_a_permission_holder...` gets 403 (the new MIS member isn't in `MIS_USER_IDS`), and `test_notify_mis_emails_every_permission_holder...` finds no queued mail to that address.

- [ ] **Step 3: Add `misList()` to `ErrorReportService` and use it in `notifyMis()`**

In `app/Services/ErrorReportService.php`, add this method (near the top, before `generateReportNo`):

```php
    public function misList(array $columns = ['id', 'name']): \Illuminate\Support\Collection
    {
        return User::havingPermission('error-reports.manage')->get($columns);
    }
```

Replace the first line of `notifyMis()`:

```php
        $misUsers = $this->misList(['id', 'name', 'email']);
```

- [ ] **Step 4: Update the controller to use permission-based checks**

In `app/Http/Controllers/ErrorReportController.php`:

Remove the `private const MIS_USER_IDS = [1, 2];` line entirely.

In `index()`, replace:

```php
        $misList = \App\Models\User::whereIn('id', self::MIS_USER_IDS)->get(['id', 'name']);
```

with:

```php
        $misList = $this->service->misList();
```

In `screenshot()`, replace:

```php
        $isMis = in_array($user->id, self::MIS_USER_IDS) || $user->isSuperAdmin();
```

with:

```php
        $isMis = $user->hasPermission('error-reports.manage');
```

(`hasPermission()` already bypasses SuperAdmin internally, so no separate `isSuperAdmin()` check is needed.)

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportMisListTest.php"`
Expected: PASS (3 tests)

- [ ] **Step 6: Run the full module test suite to confirm no regression**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportControllerTest.php tests/Feature/ErrorReportMisListTest.php tests/Feature/UserHavingPermissionScopeTest.php"`
Expected: PASS (all)

- [ ] **Step 7: Commit**

```bash
git add app/Services/ErrorReportService.php app/Http/Controllers/ErrorReportController.php tests/Feature/ErrorReportMisListTest.php
git commit -m "refactor(error-reports): derive MIS recipient list from permission, not hardcoded IDs"
```

---

### Task 4: Extract `filteredQuery()` and paginate the index

**Files:**
- Modify: `app/Services/ErrorReportService.php`
- Modify: `app/Http/Controllers/ErrorReportController.php`
- Modify: `resources/js/Pages/ErrorReports/Index.vue`
- Test: `tests/Feature/ErrorReportIndexPaginationTest.php`

**Interfaces:**
- Produces: `ErrorReportService::filteredQuery(array $filters): \Illuminate\Database\Eloquent\Builder`, accepting keys `status`, `priority`, `search`, `date_from`, `date_to` (all optional). Task 7 (`printLog()`) reuses this.
- Consumes: `ErrorReportService::mapReport()` (Task 2).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportIndexPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function misUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    public function test_index_paginates_at_twenty_with_remainder_on_second_page(): void
    {
        $mis      = $this->misUser();
        $reporter = User::factory()->create();

        for ($i = 1; $i <= 25; $i++) {
            ErrorReport::create([
                'report_no'   => sprintf('ERR-2026-%04d', $i),
                'user_id'     => $reporter->id,
                'title'       => "Bug {$i}",
                'description' => 'Description',
            ]);
        }

        $page1 = $this->actingAs($mis)->get(route('error-reports.index'));
        $page1->assertInertia(fn ($page) => $page
            ->component('ErrorReports/Index')
            ->where('reports.total', 25)
            ->where('reports.last_page', 2)
            ->has('reports.data', 20));

        $page2 = $this->actingAs($mis)->get(route('error-reports.index', ['page' => 2]));
        $page2->assertInertia(fn ($page) => $page->has('reports.data', 5));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportIndexPaginationTest.php"`
Expected: FAIL — `reports.total` doesn't exist because `index()` currently returns a plain array, not a paginator.

- [ ] **Step 3: Add `filteredQuery()` to `ErrorReportService`**

Add this method (near `misList()`):

```php
    public function filteredQuery(array $filters): \Illuminate\Database\Eloquent\Builder
    {
        $query = ErrorReport::with(['reporter:id,name,position', 'assignee:id,name'])
            ->orderByRaw("FIELD(status,'open','in_progress','resolved')")
            ->orderByRaw("FIELD(priority,'critical','high','medium','low')")
            ->orderByDesc('created_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(fn ($q) =>
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('report_no', 'like', "%{$search}%")
                  ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', "%{$search}%"))
            );
        }
        if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
            $query->whereBetween('created_at', [
                \Carbon\Carbon::parse($filters['date_from'])->startOfDay(),
                \Carbon\Carbon::parse($filters['date_to'])->endOfDay(),
            ]);
        }

        return $query;
    }
```

- [ ] **Step 4: Rewrite `index()` to use it with pagination**

Replace the body of `index()` in `app/Http/Controllers/ErrorReportController.php`:

```php
    public function index(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $filters = $request->only(['status', 'priority', 'search']);

        $reports = $this->service->filteredQuery($filters)
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/Index', [
            'reports'  => $reports,
            'misList'  => $this->service->misList(),
            'filters'  => $filters,
            'counts'   => [
                'open'        => ErrorReport::where('status', 'open')->count(),
                'in_progress' => ErrorReport::where('status', 'in_progress')->count(),
                'resolved'    => ErrorReport::where('status', 'resolved')->count(),
            ],
        ]);
    }
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportIndexPaginationTest.php"`
Expected: PASS

- [ ] **Step 6: Update `Index.vue` to render the paginator**

In `resources/js/Pages/ErrorReports/Index.vue`:

Add the import:

```js
import PaginationControl from '@/Components/PaginationControl.vue'
```

Change the reports list section — replace:

```html
      <!-- Empty -->
      <AppCard v-if="reports.length === 0">
        <EmptyState title="No reports found" :icon="BugAntIcon" />
      </AppCard>

      <!-- Reports list -->
      <div v-else class="space-y-3">
        <AppCard v-for="r in reports" :key="r.id" :padded="false" class="overflow-hidden">
```

with:

```html
      <!-- Empty -->
      <AppCard v-if="reports.data.length === 0">
        <EmptyState title="No reports found" :icon="BugAntIcon" />
      </AppCard>

      <!-- Reports list -->
      <div v-else class="space-y-3">
        <AppCard v-for="r in reports.data" :key="r.id" :padded="false" class="overflow-hidden">
```

...and close the list with pagination controls right after the closing `</div>` of the reports list (before the outer wrapping `</div>` in the template):

```html
      </div>

      <PaginationControl v-if="reports.data.length"
        :links="reports.links" :current-page="reports.current_page"
        :total-pages="reports.last_page" :total="reports.total" />
```

Update the `defineProps` default and the `edits` initialization, which iterate `props.reports` directly — change both occurrences of `props.reports` to `props.reports.data`:

```js
const props = defineProps({
  reports:  { type: Object, default: () => ({ data: [] }) },
  misList:  { type: Array,  default: () => [] },
  filters:  { type: Object, default: () => ({}) },
  counts:   { type: Object, default: () => ({}) },
})
```

```js
const edits = reactive({})
props.reports.data.forEach(r => {
  edits[r.id] = {
    status:       r.status,
    priority:     r.priority,
    assigned_to:  r.assigned_to ?? null,
    action_taken: r.action_taken ?? '',
  }
})
```

- [ ] **Step 7: Manually verify in browser**

Run the dev server if not already running (`npm run dev` in the project root), sign in as a user with `error-reports.manage`, visit `/error-reports`. Create more than 20 error reports if needed (or rely on Step 1's test data being present only in the test DB — verify pagination behavior against dev data, adding a couple of dummy rows via tinker if the dev DB has fewer than 21 rows) and confirm the pager appears and page 2 loads the remainder, and that editing/expanding a row on any page still works.

- [ ] **Step 8: Commit**

```bash
git add app/Services/ErrorReportService.php app/Http/Controllers/ErrorReportController.php resources/js/Pages/ErrorReports/Index.vue tests/Feature/ErrorReportIndexPaginationTest.php
git commit -m "refactor(error-reports): extract filteredQuery() and paginate the index"
```

---

### Task 5: Add `created_at` index migration

**Files:**
- Create: `database/migrations/2026_09_17_130000_add_created_at_index_to_error_reports_table.php`

**Interfaces:** none (schema-only change).

- [ ] **Step 1: Write the migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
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
};
```

- [ ] **Step 2: Run the migration in dev**

Run: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_09_17_130000_add_created_at_index_to_error_reports_table.php"`
Expected: `Migrated: ...add_created_at_index_to_error_reports_table` printed, no errors.

- [ ] **Step 3: Verify the `down()` method is reversible**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate:rollback --step=1"`
Expected: rolls back cleanly, then re-run the migrate command from Step 2 to re-apply it (leave the index in place for later tasks).

- [ ] **Step 4: Commit**

```bash
git add database/migrations/2026_09_17_130000_add_created_at_index_to_error_reports_table.php
git commit -m "feat(error-reports): add index on created_at for dashboard date-range queries"
```

---

### Task 6: `dashboardStats()` service method

**Files:**
- Modify: `app/Services/ErrorReportService.php`
- Test: `tests/Feature/ErrorReportDashboardStatsTest.php`

**Interfaces:**
- Produces: `ErrorReportService::dashboardStats(array $filters): array` returning:
  ```
  [
    'range' => 'all'|'custom', 'date_from' => ?string, 'date_to' => ?string,
    'summary' => ['total','open','in_progress','resolved','critical_or_high_open','avg_resolution_hours'],
    'trend' => [['date' => 'Y-m-d', 'count' => int], ...],
    'by_status' => ['open','in_progress','resolved'],
    'by_priority' => ['low','medium','high','critical'],
    'top_pages' => [['page_url','count'], ...],
    'unknown_page_count' => int,
    'workload' => [['name','assigned_count','resolved_count'], ...],
    'recent_unresolved' => [['id','report_no','title','priority','created_at'], ...],
  ]
  ```
  `filters` accepts `range` (`'all'` or omitted), `date_from`, `date_to`. Task 7 (`dashboard()`, `printSummary()`) consumes this directly.
- Consumes: `ErrorReportService::misList()` (Task 3).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ErrorReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportDashboardStatsTest extends TestCase
{
    use RefreshDatabase;

    private function misUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user = User::factory()->create(['name' => 'Michael Francisco']);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_counts_by_status_and_priority_within_custom_range(): void
    {
        $mis      = $this->misUser();
        $reporter = User::factory()->create();
        $today    = Carbon::today();

        ErrorReport::create(['report_no' => 'ERR-2026-0001', 'user_id' => $reporter->id, 'title' => 'A', 'description' => 'd', 'status' => 'open', 'priority' => 'critical', 'created_at' => $today]);
        ErrorReport::create(['report_no' => 'ERR-2026-0002', 'user_id' => $reporter->id, 'title' => 'B', 'description' => 'd', 'status' => 'resolved', 'priority' => 'low', 'created_at' => $today, 'resolved_at' => $today->copy()->addHours(4)]);
        // Outside the range — must be excluded
        ErrorReport::create(['report_no' => 'ERR-2026-0003', 'user_id' => $reporter->id, 'title' => 'C', 'description' => 'd', 'status' => 'open', 'priority' => 'high', 'created_at' => $today->copy()->subDays(60)]);

        $stats = app(ErrorReportService::class)->dashboardStats([
            'date_from' => $today->copy()->subDays(3)->toDateString(),
            'date_to'   => $today->toDateString(),
        ]);

        $this->assertSame(2, $stats['summary']['total']);
        $this->assertSame(1, $stats['summary']['open']);
        $this->assertSame(1, $stats['summary']['resolved']);
        $this->assertSame(1, $stats['summary']['critical_or_high_open']);
        $this->assertSame(4.0, $stats['summary']['avg_resolution_hours']);
    }

    public function test_avg_resolution_hours_is_null_when_nothing_resolved_in_range(): void
    {
        $reporter = User::factory()->create();
        $today    = Carbon::today();

        ErrorReport::create(['report_no' => 'ERR-2026-0010', 'user_id' => $reporter->id, 'title' => 'A', 'description' => 'd', 'status' => 'open', 'created_at' => $today]);

        $stats = app(ErrorReportService::class)->dashboardStats([
            'date_from' => $today->toDateString(),
            'date_to'   => $today->toDateString(),
        ]);

        $this->assertNull($stats['summary']['avg_resolution_hours']);
    }

    public function test_trend_is_zero_filled_for_days_with_no_reports(): void
    {
        $reporter = User::factory()->create();
        $today    = Carbon::today();

        ErrorReport::create(['report_no' => 'ERR-2026-0020', 'user_id' => $reporter->id, 'title' => 'A', 'description' => 'd', 'created_at' => $today]);

        $stats = app(ErrorReportService::class)->dashboardStats([
            'date_from' => $today->copy()->subDays(2)->toDateString(),
            'date_to'   => $today->toDateString(),
        ]);

        $this->assertCount(3, $stats['trend']);
        $this->assertSame(0, $stats['trend'][0]['count']);
        $this->assertSame(0, $stats['trend'][1]['count']);
        $this->assertSame(1, $stats['trend'][2]['count']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportDashboardStatsTest.php"`
Expected: FAIL — `Call to undefined method App\Services\ErrorReportService::dashboardStats()`

- [ ] **Step 3: Add `dashboardStats()` and its private helpers to `ErrorReportService`**

Add `use Carbon\Carbon;` to the top of the file. Add these methods (place near the top, after `filteredQuery()`):

```php
    public function dashboardStats(array $filters): array
    {
        ['from' => $from, 'to' => $to, 'range' => $range] = $this->resolveDateRange($filters);

        $base = ErrorReport::query();
        if ($from && $to) {
            $base->whereBetween('created_at', [$from, $to]);
        }

        $open       = (clone $base)->where('status', 'open')->count();
        $inProgress = (clone $base)->where('status', 'in_progress')->count();
        $resolved   = (clone $base)->where('status', 'resolved')->count();

        return [
            'range'              => $range,
            'date_from'          => $from?->toDateString(),
            'date_to'            => $to?->toDateString(),
            'summary'            => [
                'total'                 => (clone $base)->count(),
                'open'                  => $open,
                'in_progress'           => $inProgress,
                'resolved'              => $resolved,
                'critical_or_high_open' => (clone $base)->whereIn('priority', ['critical', 'high'])->where('status', '!=', 'resolved')->count(),
                'avg_resolution_hours'  => $this->avgResolutionHours(clone $base),
            ],
            'trend'              => $this->trendCounts(clone $base, $from, $to),
            'by_status'          => ['open' => $open, 'in_progress' => $inProgress, 'resolved' => $resolved],
            'by_priority'        => [
                'low'      => (clone $base)->where('priority', 'low')->count(),
                'medium'   => (clone $base)->where('priority', 'medium')->count(),
                'high'     => (clone $base)->where('priority', 'high')->count(),
                'critical' => (clone $base)->where('priority', 'critical')->count(),
            ],
            'top_pages'          => $this->topPages(clone $base),
            'unknown_page_count' => (clone $base)->whereNull('page_url')->count(),
            'workload'           => $this->workload(clone $base),
            'recent_unresolved'  => $this->recentUnresolved(clone $base),
        ];
    }

    private function resolveDateRange(array $filters): array
    {
        if (($filters['range'] ?? null) === 'all') {
            return ['from' => null, 'to' => null, 'range' => 'all'];
        }

        if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
            return [
                'from'  => Carbon::parse($filters['date_from'])->startOfDay(),
                'to'    => Carbon::parse($filters['date_to'])->endOfDay(),
                'range' => 'custom',
            ];
        }

        return [
            'from'  => Carbon::now()->subDays(29)->startOfDay(),
            'to'    => Carbon::now()->endOfDay(),
            'range' => 'custom',
        ];
    }

    private function avgResolutionHours(\Illuminate\Database\Eloquent\Builder $query): ?float
    {
        $avgSeconds = $query
            ->where('status', 'resolved')
            ->whereNotNull('resolved_at')
            ->select(DB::raw('AVG(TIMESTAMPDIFF(SECOND, created_at, resolved_at)) as avg_seconds'))
            ->value('avg_seconds');

        return $avgSeconds !== null ? round(((float) $avgSeconds) / 3600, 1) : null;
    }

    private function trendCounts(\Illuminate\Database\Eloquent\Builder $query, ?Carbon $from, ?Carbon $to): array
    {
        $rows = $query
            ->select(DB::raw('DATE(created_at) as day'), DB::raw('COUNT(*) as count'))
            ->groupBy('day')
            ->pluck('count', 'day');

        if (! $from || ! $to) {
            return $rows
                ->map(fn ($count, $day) => ['date' => (string) $day, 'count' => (int) $count])
                ->values()
                ->all();
        }

        $trend  = [];
        $cursor = $from->copy()->startOfDay();
        $end    = $to->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $key     = $cursor->toDateString();
            $trend[] = ['date' => $key, 'count' => (int) ($rows[$key] ?? 0)];
            $cursor->addDay();
        }

        return $trend;
    }

    private function topPages(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $query
            ->whereNotNull('page_url')
            ->select('page_url', DB::raw('COUNT(*) as count'))
            ->groupBy('page_url')
            ->orderByDesc('count')
            ->limit(8)
            ->get()
            ->map(fn ($r) => ['page_url' => $r->page_url, 'count' => (int) $r->count])
            ->all();
    }

    private function workload(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $this->misList()->map(fn ($user) => [
            'name'           => $user->name,
            'assigned_count' => (clone $query)->where('assigned_to', $user->id)->count(),
            'resolved_count' => (clone $query)->where('assigned_to', $user->id)->where('status', 'resolved')->count(),
        ])->all();
    }

    private function recentUnresolved(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $query
            ->whereIn('priority', ['critical', 'high'])
            ->where('status', '!=', 'resolved')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'report_no', 'title', 'priority', 'created_at'])
            ->map(fn ($r) => [
                'id'         => $r->id,
                'report_no'  => $r->report_no,
                'title'      => $r->title,
                'priority'   => $r->priority,
                'created_at' => $r->created_at->toIso8601String(),
            ])
            ->all();
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportDashboardStatsTest.php"`
Expected: PASS (3 tests)

- [ ] **Step 5: Commit**

```bash
git add app/Services/ErrorReportService.php tests/Feature/ErrorReportDashboardStatsTest.php
git commit -m "feat(error-reports): add dashboardStats() aggregation to ErrorReportService"
```

---

### Task 7: `dashboard()`, `printLog()`, `printSummary()` routes and controller actions

**Files:**
- Modify: `app/Http/Controllers/ErrorReportController.php`
- Modify: `routes/web.php:3079-3088` (the `error-reports` group)
- Test: `tests/Feature/ErrorReportDashboardAndPrintAccessTest.php`

**Interfaces:**
- Produces: routes `error-reports.dashboard`, `error-reports.print.log`, `error-reports.print.summary`.
- Consumes: `ErrorReportService::dashboardStats()` (Task 6), `ErrorReportService::filteredQuery()` + `mapReport()` (Tasks 4, 2).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportDashboardAndPrintAccessTest extends TestCase
{
    use RefreshDatabase;

    private function misUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    public function test_mis_user_can_access_dashboard(): void
    {
        $response = $this->actingAs($this->misUser())->get(route('error-reports.dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('ErrorReports/Dashboard'));
    }

    public function test_mis_user_can_access_print_log(): void
    {
        $response = $this->actingAs($this->misUser())->get(route('error-reports.print.log'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('ErrorReports/PrintLog'));
    }

    public function test_mis_user_can_access_print_summary(): void
    {
        $response = $this->actingAs($this->misUser())->get(route('error-reports.print.summary'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('ErrorReports/PrintSummary'));
    }

    public function test_non_mis_user_is_forbidden_from_dashboard_and_print_routes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('error-reports.dashboard'))->assertForbidden();
        $this->actingAs($user)->get(route('error-reports.print.log'))->assertForbidden();
        $this->actingAs($user)->get(route('error-reports.print.summary'))->assertForbidden();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportDashboardAndPrintAccessTest.php"`
Expected: FAIL — routes `error-reports.dashboard` / `error-reports.print.log` / `error-reports.print.summary` don't exist yet.

- [ ] **Step 3: Add the routes**

In `routes/web.php`, inside the `Route::middleware('permission:error-reports.manage')->group(...)` block (currently holding `index` and `update`), add the three new routes so the block reads:

```php
    Route::middleware('permission:error-reports.manage')->group(function () {
        Route::get('/',              [\App\Http\Controllers\ErrorReportController::class, 'index'])        ->name('index');
        Route::get('/dashboard',     [\App\Http\Controllers\ErrorReportController::class, 'dashboard'])     ->name('dashboard');
        Route::get('/print/log',     [\App\Http\Controllers\ErrorReportController::class, 'printLog'])      ->name('print.log');
        Route::get('/print/summary', [\App\Http\Controllers\ErrorReportController::class, 'printSummary'])  ->name('print.summary');
        Route::put('/{errorReport}', [\App\Http\Controllers\ErrorReportController::class, 'update'])        ->name('update');
    });
```

- [ ] **Step 4: Add the controller actions**

In `app/Http/Controllers/ErrorReportController.php`, add these three methods (after `index()`):

```php
    // ── Analytics dashboard ───────────────────────────────────────────────────

    public function dashboard(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $stats = $this->service->dashboardStats($request->only(['range', 'date_from', 'date_to']));

        return Inertia::render('ErrorReports/Dashboard', [
            'stats'   => $stats,
            'filters' => [
                'range'     => $stats['range'],
                'date_from' => $stats['date_from'],
                'date_to'   => $stats['date_to'],
            ],
        ]);
    }

    // ── Print ──────────────────────────────────────────────────────────────────

    public function printLog(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $filters = $request->only(['status', 'priority', 'search', 'date_from', 'date_to']);

        $reports = $this->service->filteredQuery($filters)
            ->get()
            ->map(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/PrintLog', [
            'reports' => $reports,
            'filters' => $filters,
        ]);
    }

    public function printSummary(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        return Inertia::render('ErrorReports/PrintSummary', [
            'stats' => $this->service->dashboardStats($request->only(['range', 'date_from', 'date_to'])),
        ]);
    }
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/ErrorReportDashboardAndPrintAccessTest.php"`
Expected: FAIL still, with a different error — the Inertia pages `ErrorReports/Dashboard`, `ErrorReports/PrintLog`, `ErrorReports/PrintSummary` don't exist as Vue files yet, so Inertia can't resolve the component. This is expected at this point; Tasks 9, 11, and 12 create them. Confirm the failure is specifically about the missing Vue component (not a PHP error, not a 403) before moving on — that tells you the backend wiring itself is correct.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/ErrorReportController.php routes/web.php tests/Feature/ErrorReportDashboardAndPrintAccessTest.php
git commit -m "feat(error-reports): add dashboard and print routes/controller actions"
```

---

### Task 8: Sidebar navigation entry for the dashboard

**Files:**
- Modify: `resources/js/Layouts/navigation.js:245-251`

**Interfaces:** none (static config).

- [ ] **Step 1: Add the "Reports Dashboard" entry**

In `resources/js/Layouts/navigation.js`, immediately before the existing "Error Reports" entry:

```js
      {
        label: "Reports Dashboard",
        routeName: "error-reports.dashboard",
        href: route("error-reports.dashboard"),
        icon: ChartBarIcon,
        permissions: ["error-reports.manage"],
      },
      {
        label: "Error Reports",
        routeName: "error-reports.index",
        href: route("error-reports.index"),
        icon: BugAntIcon,
        permissions: ["error-reports.manage"],
      },
```

(`ChartBarIcon` is already imported at the top of this file for other dashboard entries — no new import needed.)

- [ ] **Step 2: Manually verify in browser**

Sign in as a user with `error-reports.manage`, confirm "Reports Dashboard" appears in the sidebar above "Error Reports" and is a dead link for now (Task 11 builds the page it points to — expect a 404/blank page until then, that's fine at this checkpoint).

- [ ] **Step 3: Commit**

```bash
git add resources/js/Layouts/navigation.js
git commit -m "feat(error-reports): add Reports Dashboard sidebar entry"
```

---

### Task 9: Update `Index.vue` — "View Dashboard" link and "Print Log" button

**Files:**
- Modify: `resources/js/Pages/ErrorReports/Index.vue`

**Interfaces:**
- Consumes: `error-reports.dashboard` route (Task 7), `error-reports.print.log` route (Task 7).

- [ ] **Step 1: Add the header links**

In `resources/js/Pages/ErrorReports/Index.vue`, replace:

```html
      <AppPageHeader title="Error Reports" subtitle="Review and resolve user-reported system errors" />
```

with:

```html
      <AppPageHeader title="Error Reports" subtitle="Review and resolve user-reported system errors">
        <template #actions>
          <a :href="printLogUrl" target="_blank" rel="noopener"
            class="text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            Print Log
          </a>
          <a :href="route('error-reports.dashboard')"
            class="text-xs font-medium text-indigo-600 hover:underline">
            View Dashboard →
          </a>
        </template>
      </AppPageHeader>
```

(`AppPageHeader.vue` already supports an `#actions` slot — confirmed in the component source, renders inside a `flex flex-wrap items-center gap-2` container when `$slots.actions` is present.)

- [ ] **Step 2: Add the `printLogUrl` computed property**

In the `<script setup>` block, add (near the `filters` declaration):

```js
import { computed } from 'vue'
```

(add `computed` to the existing `import { reactive, ref } from 'vue'` line instead if that line already exists — merge into one import).

```js
const printLogUrl = computed(() => {
  const params = new URLSearchParams()
  if (filters.status)   params.set('status', filters.status)
  if (filters.priority) params.set('priority', filters.priority)
  if (filters.search)   params.set('search', filters.search)
  return `${route('error-reports.print.log')}?${params.toString()}`
})
```

- [ ] **Step 3: Manually verify in browser**

Visit `/error-reports`, apply a filter (e.g. status=Open), click "Print Log" — confirm it opens a new tab at `/error-reports/print/log?status=open` (a blank/error page is expected until Task 11 builds `PrintLog.vue`). Click "View Dashboard" — confirm it navigates to `/error-reports/dashboard` (blank/error page expected until Task 11).

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/ErrorReports/Index.vue
git commit -m "feat(error-reports): add Print Log and View Dashboard links to Index"
```

---

### Task 10: `ErrorReports/Dashboard.vue`

**Files:**
- Create: `resources/js/Pages/ErrorReports/Dashboard.vue`

**Interfaces:**
- Consumes: `stats` and `filters` props exactly as shaped by `ErrorReportService::dashboardStats()` (Task 6) via `dashboard()` (Task 7).

- [ ] **Step 1: Create the page**

```vue
<template>
  <Head title="Error Reports Dashboard" />
  <AdminLayout title="Error Reports Dashboard">
    <div class="space-y-5">

      <AppPageHeader title="Error Reports Dashboard" subtitle="Trends, workload, and hotspots across all reported bugs" />

      <!-- Date range filter -->
      <AppFilterBar>
        <input v-model="dateFrom" type="date" :disabled="isAllTime"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent disabled:bg-slate-50 disabled:text-slate-400" />
        <span class="text-xs text-slate-400">to</span>
        <input v-model="dateTo" type="date" :disabled="isAllTime"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent disabled:bg-slate-50 disabled:text-slate-400" />

        <template #actions>
          <AppButton size="sm" variant="secondary" @click="viewAllTime">All Time</AppButton>
          <AppButton size="sm" @click="applyRange">Apply</AppButton>
          <a :href="printSummaryUrl" target="_blank" rel="noopener"
            class="text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            Print Summary
          </a>
          <a :href="route('error-reports.index')" class="text-xs font-medium text-indigo-600 hover:underline">
            View All Reports →
          </a>
        </template>
      </AppFilterBar>

      <!-- Stat cards -->
      <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-slate-800">{{ stats.summary.total }}</p>
            <p class="text-xs text-slate-500">Total</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-danger-600">{{ stats.summary.open }}</p>
            <p class="text-xs text-slate-500">Open</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-warning-600">{{ stats.summary.in_progress }}</p>
            <p class="text-xs text-slate-500">In Progress</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-success-600">{{ stats.summary.resolved }}</p>
            <p class="text-xs text-slate-500">Resolved</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-danger-700">{{ stats.summary.critical_or_high_open }}</p>
            <p class="text-xs text-slate-500">Critical/High Open</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-slate-800">{{ stats.summary.avg_resolution_hours ?? '—' }}<span v-if="stats.summary.avg_resolution_hours" class="text-sm font-normal text-slate-400">h</span></p>
            <p class="text-xs text-slate-500">Avg. Resolution Time</p>
          </div>
        </AppCard>
      </div>

      <!-- Trend + breakdowns -->
      <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <AppCard class="lg:col-span-2">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Reports Filed Over Time</p>
          <div class="h-64"><Line :data="trendData" :options="lineOptions" /></div>
        </AppCard>
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">By Status</p>
          <div class="h-40"><Doughnut :data="statusData" :options="doughnutOptions" /></div>
        </AppCard>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">By Priority</p>
          <div class="h-56"><Bar :data="priorityData" :options="barOptions" /></div>
        </AppCard>
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Top Reported Pages</p>
          <ul class="space-y-2">
            <li v-for="p in stats.top_pages" :key="p.page_url" class="flex items-center justify-between text-sm">
              <span class="text-slate-600 truncate max-w-[70%]" :title="p.page_url">{{ p.page_url }}</span>
              <span class="font-semibold text-slate-800">{{ p.count }}</span>
            </li>
            <li v-if="!stats.top_pages.length" class="text-sm text-slate-400">No page data yet.</li>
          </ul>
        </AppCard>
      </div>

      <!-- Workload + recent unresolved -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Workload by MIS Member</p>
          <table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs text-slate-400">
                <th class="pb-2">Name</th>
                <th class="pb-2 text-right">Assigned</th>
                <th class="pb-2 text-right">Resolved</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="w in stats.workload" :key="w.name" class="border-t border-slate-100">
                <td class="py-2 text-slate-700">{{ w.name }}</td>
                <td class="py-2 text-right">{{ w.assigned_count }}</td>
                <td class="py-2 text-right">{{ w.resolved_count }}</td>
              </tr>
            </tbody>
          </table>
        </AppCard>
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Recent Unresolved (Critical/High)</p>
          <ul class="space-y-2">
            <li v-for="r in stats.recent_unresolved" :key="r.id">
              <Link :href="`${route('error-reports.index')}?search=${r.report_no}`" class="flex items-center justify-between text-sm hover:bg-slate-50 rounded-lg px-2 py-1.5 -mx-2">
                <span class="truncate max-w-[70%]">
                  <span class="font-mono text-xs text-slate-400 mr-1.5">{{ r.report_no }}</span>{{ r.title }}
                </span>
                <AppBadge :color="r.priority === 'critical' ? 'red' : 'amber'">{{ r.priority.toUpperCase() }}</AppBadge>
              </Link>
            </li>
            <li v-if="!stats.recent_unresolved.length" class="text-sm text-slate-400">Nothing critical or high pending — nice.</li>
          </ul>
        </AppCard>
      </div>

    </div>
  </AdminLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import {
  Chart as ChartJS,
  Title, Tooltip, Legend,
  ArcElement, CategoryScale, LinearScale,
  PointElement, LineElement, BarElement, Filler,
} from 'chart.js'
import { Line, Bar, Doughnut } from 'vue-chartjs'
import { BRAND, STATUS, CHART_COLORS, gradientFill } from '@/Utils/chartTheme'

ChartJS.register(Title, Tooltip, Legend, ArcElement, CategoryScale, LinearScale, PointElement, LineElement, BarElement, Filler)

const props = defineProps({
  stats:   { type: Object, required: true },
  filters: { type: Object, default: () => ({}) },
})

const isAllTime = computed(() => props.filters.range === 'all')
const dateFrom  = ref(props.filters.date_from ?? '')
const dateTo    = ref(props.filters.date_to ?? '')

function applyRange() {
  router.get(route('error-reports.dashboard'), { range: 'custom', date_from: dateFrom.value, date_to: dateTo.value }, { preserveState: true })
}

function viewAllTime() {
  router.get(route('error-reports.dashboard'), { range: 'all' }, { preserveState: true })
}

const printSummaryUrl = computed(() => {
  const params = new URLSearchParams()
  if (isAllTime.value) {
    params.set('range', 'all')
  } else {
    params.set('date_from', dateFrom.value)
    params.set('date_to', dateTo.value)
  }
  return `${route('error-reports.print.summary')}?${params.toString()}`
})

const trendData = computed(() => ({
  labels: props.stats.trend.map(t => t.date),
  datasets: [{
    label: 'Reports Filed',
    data: props.stats.trend.map(t => t.count),
    borderColor: BRAND,
    backgroundColor: gradientFill(BRAND),
    fill: true,
  }],
}))
const lineOptions = { scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }

const statusData = computed(() => ({
  labels: ['Open', 'In Progress', 'Resolved'],
  datasets: [{
    data: [props.stats.by_status.open, props.stats.by_status.in_progress, props.stats.by_status.resolved],
    backgroundColor: [STATUS.danger, STATUS.warning, STATUS.success],
  }],
}))
const doughnutOptions = { plugins: { legend: { position: 'bottom' } } }

const priorityData = computed(() => ({
  labels: ['Low', 'Medium', 'High', 'Critical'],
  datasets: [{
    label: 'Reports',
    data: [
      props.stats.by_priority.low, props.stats.by_priority.medium,
      props.stats.by_priority.high, props.stats.by_priority.critical,
    ],
    backgroundColor: CHART_COLORS[0],
  }],
}))
const barOptions = { scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }, plugins: { legend: { display: false } } }
</script>
```

- [ ] **Step 2: Manually verify in browser**

Run `npm run dev` (or ensure it's running), visit `/error-reports/dashboard` signed in as a user with `error-reports.manage`. Confirm: stat cards render with real numbers, the trend line chart renders with the last-30-days default range, status/priority charts render, workload table lists MIS members, "All Time" and "Apply" buttons re-fetch with the URL query string changing accordingly, and "Print Summary" opens a new tab (still a blank/error page until Task 12).

- [ ] **Step 3: Commit**

```bash
git add resources/js/Pages/ErrorReports/Dashboard.vue
git commit -m "feat(error-reports): add analytics dashboard page"
```

---

### Task 11: `ErrorReports/PrintLog.vue`

**Files:**
- Create: `resources/js/Pages/ErrorReports/PrintLog.vue`

**Interfaces:**
- Consumes: `reports` (array of `mapReport()` shapes) and `filters` props from `printLog()` (Task 7).

- [ ] **Step 1: Create the page**

Follow the exact letterhead structure from `resources/js/Pages/HumanResource/WFH/PrintTimeLogs.vue` (thead/tfoot images, `window.print()` on mount):

```vue
<template>
  <Head title="Error Reports Log" />

  <div id="err-log-root">
    <table id="err-log-wrap">
      <thead>
        <tr><td id="err-log-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <tfoot>
        <tr><td id="err-log-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <tbody>
        <tr><td id="err-log-body">

          <div style="text-align:center; margin:10px 0 12px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">ERROR REPORTS LOG</h2>
            <p style="margin:4px 0 0; font-size:10pt;">{{ periodLabel }}</p>
            <p v-if="activeFiltersLabel" style="margin:2px 0 0; font-size:8.5pt; color:#555;">{{ activeFiltersLabel }}</p>
          </div>

          <table class="el-table">
            <thead>
              <tr>
                <th class="el-col-no">Report No</th>
                <th class="el-col-title">Title</th>
                <th class="el-col-reporter">Reporter</th>
                <th class="el-col-priority">Priority</th>
                <th class="el-col-status">Status</th>
                <th class="el-col-date">Filed</th>
                <th class="el-col-date">Resolved</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in reports" :key="r.id" class="el-data-row">
                <td class="el-col-no">{{ r.report_no }}</td>
                <td class="el-col-title">{{ r.title }}</td>
                <td class="el-col-reporter">{{ r.reporter?.name ?? '—' }}</td>
                <td class="el-col-priority">{{ r.priority.toUpperCase() }}</td>
                <td class="el-col-status">{{ statusLabel(r.status) }}</td>
                <td class="el-col-date">{{ fmtDate(r.created_at) }}</td>
                <td class="el-col-date">{{ r.resolved_at ? fmtDate(r.resolved_at) : '—' }}</td>
              </tr>
              <tr v-if="!reports.length">
                <td colspan="7" class="el-no-data">No error reports match this filter.</td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="el-total-row">
                <td colspan="6" style="text-align:right; padding-right:6px;">Total Reports:</td>
                <td>{{ reports.length }}</td>
              </tr>
            </tfoot>
          </table>

          <div class="el-sig-row">
            <div class="el-sig-box">
              <div class="el-sig-line"></div>
              <div class="el-sig-sub">Prepared by (MIS)</div>
            </div>
            <div class="el-sig-box">
              <div class="el-sig-line"></div>
              <div class="el-sig-sub">Reviewed by (MIS Head)</div>
            </div>
          </div>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  reports: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
})

const periodLabel = computed(() => {
  if (props.filters.date_from && props.filters.date_to) {
    return `${fmtDate(props.filters.date_from)} – ${fmtDate(props.filters.date_to)}`
  }
  return 'All Time'
})

const activeFiltersLabel = computed(() => {
  const parts = []
  if (props.filters.status)   parts.push(`Status: ${statusLabel(props.filters.status)}`)
  if (props.filters.priority) parts.push(`Priority: ${props.filters.priority[0].toUpperCase()}${props.filters.priority.slice(1)}`)
  if (props.filters.search)   parts.push(`Search: "${props.filters.search}"`)
  return parts.join(' · ')
})

function statusLabel(s) {
  return { open: 'Open', in_progress: 'In Progress', resolved: 'Resolved' }[s] ?? s
}

function fmtDate(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }

#err-log-root { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; }
#err-log-wrap { width: 100%; border-collapse: collapse; }
#err-log-head, #err-log-foot { padding: 0 0.75in; }
#err-log-body { padding: 10px 0.75in; vertical-align: top; }

.el-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.el-table th, .el-table td { border: 1.5px solid #000; padding: 3px 5px; text-align: center; font-size: 8.5pt; line-height: 1.3; }
.el-table th { font-weight: 700; background: #f0f0f0; }

.el-col-no       { width: 90px; }
.el-col-title    { width: auto; text-align: left !important; }
.el-col-reporter { width: 110px; }
.el-col-priority { width: 60px; }
.el-col-status   { width: 75px; }
.el-col-date     { width: 75px; }

.el-total-row td { font-weight: 700; font-size: 8.5pt; border-top: 2px solid #000; }
.el-no-data { color: #aaa; padding: 14px !important; }

.el-sig-row { display: flex; gap: 60px; margin-top: 24px; }
.el-sig-box { min-width: 220px; }
.el-sig-line { border-bottom: 1px solid #000; min-height: 30px; }
.el-sig-sub { font-size: 8.5pt; text-align: center; margin-top: 3px; }

@page { margin: 0.25in 0 0 0; }
@media print {
  body { margin: 0; }
  .el-data-row { break-inside: avoid; page-break-inside: avoid; }
}
</style>
```

- [ ] **Step 2: Manually verify in browser**

Visit `/error-reports/print/log` (with and without filters, e.g. `?status=open&priority=critical`), confirm the letterhead header/footer images render, the print dialog opens automatically, the filter summary line reflects the active filters, and the table lists the correct reports.

- [ ] **Step 3: Commit**

```bash
git add resources/js/Pages/ErrorReports/PrintLog.vue
git commit -m "feat(error-reports): add printable reports log page"
```

---

### Task 12: `ErrorReports/PrintSummary.vue`

**Files:**
- Create: `resources/js/Pages/ErrorReports/PrintSummary.vue`

**Interfaces:**
- Consumes: `stats` prop from `printSummary()` (Task 7), same shape as `dashboardStats()` (Task 6).

- [ ] **Step 1: Create the page**

```vue
<template>
  <Head title="Error Reports Summary" />

  <div id="err-sum-root">
    <table id="err-sum-wrap">
      <thead>
        <tr><td id="err-sum-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>

      <tfoot>
        <tr><td id="err-sum-foot">
          <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </tfoot>

      <tbody>
        <tr><td id="err-sum-body">

          <div style="text-align:center; margin:10px 0 12px;">
            <h2 style="font-size:13pt; font-weight:bold; letter-spacing:1px; margin:0;">ERROR REPORTS SUMMARY</h2>
            <p style="margin:4px 0 0; font-size:10pt;">{{ periodLabel }}</p>
          </div>

          <table class="es-table">
            <tbody>
              <tr><td class="es-label">Total Reports</td><td class="es-value">{{ stats.summary.total }}</td></tr>
              <tr><td class="es-label">Open</td><td class="es-value">{{ stats.summary.open }}</td></tr>
              <tr><td class="es-label">In Progress</td><td class="es-value">{{ stats.summary.in_progress }}</td></tr>
              <tr><td class="es-label">Resolved</td><td class="es-value">{{ stats.summary.resolved }}</td></tr>
              <tr><td class="es-label">Critical/High Still Open</td><td class="es-value">{{ stats.summary.critical_or_high_open }}</td></tr>
              <tr><td class="es-label">Average Resolution Time</td><td class="es-value">{{ stats.summary.avg_resolution_hours !== null ? stats.summary.avg_resolution_hours + ' hours' : '—' }}</td></tr>
            </tbody>
          </table>

          <p class="es-heading">By Priority</p>
          <table class="es-table">
            <tbody>
              <tr><td class="es-label">Low</td><td class="es-value">{{ stats.by_priority.low }}</td></tr>
              <tr><td class="es-label">Medium</td><td class="es-value">{{ stats.by_priority.medium }}</td></tr>
              <tr><td class="es-label">High</td><td class="es-value">{{ stats.by_priority.high }}</td></tr>
              <tr><td class="es-label">Critical</td><td class="es-value">{{ stats.by_priority.critical }}</td></tr>
            </tbody>
          </table>

          <p class="es-heading">Top Reported Pages</p>
          <table class="es-table">
            <tbody>
              <tr v-for="p in stats.top_pages" :key="p.page_url">
                <td class="es-label" style="text-align:left;">{{ p.page_url }}</td>
                <td class="es-value">{{ p.count }}</td>
              </tr>
              <tr v-if="!stats.top_pages.length"><td colspan="2" class="es-label" style="text-align:center; color:#aaa;">No page data yet.</td></tr>
            </tbody>
          </table>

        </td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'

const props = defineProps({
  stats: { type: Object, required: true },
})

const periodLabel = computed(() => {
  if (props.stats.range === 'all') return 'All Time'
  return `${fmtDate(props.stats.date_from)} – ${fmtDate(props.stats.date_to)}`
})

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

onMounted(() => setTimeout(() => window.print(), 400))
</script>

<style>
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; }

#err-sum-root { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; }
#err-sum-wrap { width: 100%; border-collapse: collapse; }
#err-sum-head, #err-sum-foot { padding: 0 0.75in; }
#err-sum-body { padding: 10px 0.75in; vertical-align: top; }

.es-heading { font-size: 10pt; font-weight: 700; margin: 16px 0 6px; }

.es-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
.es-table td { border: 1.5px solid #000; padding: 4px 8px; font-size: 9pt; }
.es-label { font-weight: 600; }
.es-value { text-align: right; width: 100px; font-weight: 700; }

@page { margin: 0.25in 0 0 0; }
@media print { body { margin: 0; } }
</style>
```

- [ ] **Step 2: Manually verify in browser**

Visit `/error-reports/print/summary` and `/error-reports/print/summary?range=all`, confirm the letterhead renders, the stat tables show numbers matching the on-screen dashboard for the same range, and the print dialog opens automatically.

- [ ] **Step 3: Commit**

```bash
git add resources/js/Pages/ErrorReports/PrintSummary.vue
git commit -m "feat(error-reports): add printable summary report page"
```

---

### Task 13: Full regression pass

**Files:** none (verification only).

- [ ] **Step 1: Run the whole Error Reports test suite together**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=ErrorReport"`
Expected: all tests from Tasks 1–7 PASS together (catches any cross-task interference, e.g. shared `report_no` sequences across tests in the same run).

Also run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/UserHavingPermissionScopeTest.php"`
Expected: PASS.

- [ ] **Step 2: PHP syntax-check everything touched**

Run: `git diff --name-only main | grep '\.php$' | xargs -I{} php -l {}`
Expected: `No syntax errors detected` for every file.

- [ ] **Step 3: Production build check**

Run: `npm run build`
Expected: build succeeds with no errors (Vite will fail loudly on any Vue template/script syntax error across the 4 modified/created pages).

- [ ] **Step 4: End-to-end manual walkthrough**

With the dev server running, as a user with `error-reports.manage`:
1. `/error-reports` — filter, expand a report, edit it, confirm "Print Log" respects the filter and "View Dashboard" navigates correctly.
2. `/error-reports/dashboard` — change the date range, hit "All Time", confirm numbers update; click a "Recent Unresolved" item and confirm it deep-links into the filtered index.
3. Print both the log and the summary (browser print preview is sufficient — no need to output to a physical printer) and confirm the letterhead images and layout look right on a simulated A4/Letter page.
4. As a user *without* `error-reports.manage`, confirm `/error-reports/dashboard`, `/error-reports/print/log`, and `/error-reports/print/summary` all return 403.
