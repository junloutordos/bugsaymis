# FacePro2 Direct-ADMS Integration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the Granding FacePro2 (and any future internet-connected biometric terminal) push attendance punches straight into DTR over the internet using the device's native ADMS protocol, with no on-site relay agent.

**Architecture:** A new, CSRF-exempt, unauthenticated-by-header `AdmsPushController` at the firmware-fixed paths `/iclock/cdata`, `/iclock/getrequest`, `/iclock/devicecmd` authenticates each request by looking up the device's hardware serial number (`?SN=...`) in `biometric_devices`. Valid ATTLOG pushes are handed to a `BiometricPunchProcessor`, extracted from the existing GT200/bridge ingest controller so both transports (Atlas Sentinel relay and direct ADMS) share one implementation of "ingest → resolve names → broadcast → dedup DTR generate."

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL 8.0, Laravel Echo + Soketi (existing broadcast, unchanged by this plan).

**Spec:** `docs/superpowers/specs/2026-09-15-facepro2-adms-direct-integration-design.md`

## Global Constraints

- Additive/nullable migrations only — this plan relaxes one existing column to nullable and adds two new nullable/defaulted columns; it does not drop or rename anything (blue-green safe).
- No `Storage::disk('public')`, no Blade views — not applicable to this plan (no file storage, no UI page).
- The ADMS wire paths (`/iclock/cdata`, `/iclock/getrequest`, `/iclock/devicecmd`) are **firmware-fixed** — devices only let you configure a server host/port, not a custom path — so these routes must be registered at exactly those paths at the domain root, not under `/api` or any other prefix.
- The handshake response's exact `Key=Value` fields are unverified against the physical FacePro2 (ADMS is not an officially published protocol) — this plan ships a conservative minimal set and documents it as a required on-site verification item (Task 5), matching how the original GT200 integration left its own wire contract as an on-site validation step.
- Whether the FacePro2 supports HTTPS at all (production is TLS 1.3-only) is a **pre-implementation checkpoint**, not something this plan can verify from a laptop — see Task 5, Step 1. If the device turns out to be HTTP-only, this plan's endpoint still works correctly in isolation, but the device cannot reach it in production without a different network arrangement (e.g., falling back to the relay-agent pattern GT200 uses) — that would be a separate, later plan, not a change to the tasks below.
- Cloudflare WAF allowlisting for `/iclock/*` is external coordination (Sir Lyle, OED) — out of scope for this plan's tasks; noted as a go-live blocker in Task 5.

---

## Existing pieces this plan reuses or modifies (read before starting)

- `AttlogLineParser` (`app/Services/HR/AttlogLineParser.php`) — parses the tab-separated `PIN\tDateTime\tStatus\t...` format. Confirmed to match the ADMS ATTLOG push body format. **Not modified by this plan.**
- `BiometricImportService::ingestApiPunches(string $rawBody, string $deviceKey): array` (`app/Services/HR/BiometricImportService.php`) — already transport-agnostic; both the existing bridge path and the new direct-ADMS path call this same method. **Not modified by this plan.**
- `BiometricPunchIngestController::store()` (`app/Http/Controllers/Api/BiometricPunchIngestController.php`) — the existing GT200/Atlas-Sentinel-bridge endpoint. Task 3 extracts its shared logic into `BiometricPunchProcessor` and rewrites `store()` to use it; **behavior must stay byte-for-byte identical**, protected by the existing regression suite `tests/Feature/Api/BiometricPunchIngestTest.php` (8 tests).
- `BiometricLogController::resolve()` (`app/Http/Controllers/HR/BiometricLogController.php:98-129`) — Task 2 fixes a real cross-device data-integrity bug here (see Task 2).
- `biometric_devices` table/model (`database/migrations/2026_07_23_100000_create_biometric_devices_table.php`, `app/Models/BiometricDevice.php`) — currently assumes every row is an Atlas-Sentinel-relayed bridge (`ict_equipment_device_id` required). Task 1 extends this additively.
- `RegisterBiometricBridge` Artisan command (`app/Console/Commands/RegisterBiometricBridge.php`) — the pattern Task 1's new `biometric:register-adms-device` command mirrors.
- `bootstrap/app.php` — registers route files and middleware. Task 4 adds a new route file and a CSRF exception here.

---

### Task 1: Extend `biometric_devices` for direct-ADMS devices

**Files:**
- Create: `database/migrations/2026_09_15_000001_add_direct_adms_support_to_biometric_devices_table.php`
- Modify: `app/Models/BiometricDevice.php`
- Create: `app/Console/Commands/RegisterAdmsDevice.php`
- Test: `tests/Feature/HR/BiometricDeviceDirectAdmsTest.php`

**Interfaces:**
- Produces: `biometric_devices.serial_number` (nullable, unique string), `biometric_devices.connection_mode` (string, default `'bridge'`), `biometric_devices.ict_equipment_device_id` now nullable.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\HR;

use App\Models\BiometricDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BiometricDeviceDirectAdmsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_direct_adms_device_can_be_created_without_an_ict_equipment_link(): void
    {
        $device = BiometricDevice::create([
            'serial_number'   => 'FP2-ABC123',
            'connection_mode' => 'adms_direct',
            'device_key'      => 'FP2-ABC123',
            'label'           => 'Main Entrance FacePro2',
            'is_active'       => true,
        ]);

        $this->assertDatabaseHas('biometric_devices', [
            'id'                      => $device->id,
            'serial_number'           => 'FP2-ABC123',
            'connection_mode'         => 'adms_direct',
            'ict_equipment_device_id' => null,
        ]);
    }

    public function test_existing_bridge_devices_default_to_bridge_connection_mode(): void
    {
        $device = BiometricDevice::create([
            'ict_equipment_device_id' => null,
            'device_key'              => 'guardhouse-gt200',
            'label'                   => 'Main Gate Guardhouse',
            'is_active'               => true,
        ]);

        $this->assertSame('bridge', $device->fresh()->connection_mode);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricDeviceDirectAdmsTest"`
Expected: FAIL — `Unknown column 'serial_number'` (or the FK NOT NULL constraint rejecting a null `ict_equipment_device_id`).

- [ ] **Step 3: Write the migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->string('serial_number')->nullable()->unique()->after('device_key')
                ->comment('Hardware serial number, for devices that push ADMS directly over the internet');
            $table->string('connection_mode')->default('bridge')->after('serial_number')
                ->comment("bridge = relayed via Atlas Sentinel; adms_direct = device pushes straight to the server");
        });

        // Relax to nullable via raw SQL (no doctrine/dbal dependency needed) —
        // a direct-ADMS device has no Atlas Sentinel equipment record.
        DB::statement('ALTER TABLE biometric_devices MODIFY ict_equipment_device_id BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE biometric_devices MODIFY ict_equipment_device_id BIGINT UNSIGNED NOT NULL');

        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->dropColumn(['serial_number', 'connection_mode']);
        });
    }
};
```

- [ ] **Step 4: Run the migration in dev**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_09_15_000001_add_direct_adms_support_to_biometric_devices_table.php"`
Expected: `Migrating: ...` then `Migrated: ...` with no errors.

- [ ] **Step 5: Update the model's `$fillable`**

In `app/Models/BiometricDevice.php`, change:

```php
    protected $fillable = [
        'ict_equipment_device_id',
        'device_key',
        'label',
        'receiver_port',
        'is_active',
        'last_relay_at',
    ];
```

to:

```php
    protected $fillable = [
        'ict_equipment_device_id',
        'device_key',
        'serial_number',
        'connection_mode',
        'label',
        'receiver_port',
        'is_active',
        'last_relay_at',
    ];
```

- [ ] **Step 6: Run the test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricDeviceDirectAdmsTest"`
Expected: both tests PASS.

- [ ] **Step 7: Run the existing bridge-device regression suite**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricPunchIngestTest"`
Expected: all 8 existing tests still PASS — proves relaxing `ict_equipment_device_id` to nullable and adding the two new columns didn't break the existing GT200/bridge creation path.

- [ ] **Step 8: Add the `biometric:register-adms-device` Artisan command**

```php
<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use Illuminate\Console\Command;

class RegisterAdmsDevice extends Command
{
    protected $signature = 'biometric:register-adms-device
        {serial_number : Hardware serial number printed on the device / shown in its network settings}
        {label : Human-readable name shown on the live feed, e.g. "Main Entrance FacePro2"}';

    protected $description = 'Register (or update) a biometric terminal that pushes ADMS directly to the server over the internet (no Atlas Sentinel relay).';

    public function handle(): int
    {
        $serialNumber = $this->argument('serial_number');

        $device = BiometricDevice::updateOrCreate(
            ['serial_number' => $serialNumber],
            [
                'device_key'      => $serialNumber,
                'connection_mode' => 'adms_direct',
                'label'           => $this->argument('label'),
                'is_active'       => true,
            ]
        );

        $this->info("Registered direct-ADMS device #{$device->id} ({$device->label}), SN {$serialNumber}.");

        return self::SUCCESS;
    }
}
```

- [ ] **Step 9: Commit**

```bash
git add database/migrations/2026_09_15_000001_add_direct_adms_support_to_biometric_devices_table.php app/Models/BiometricDevice.php app/Console/Commands/RegisterAdmsDevice.php tests/Feature/HR/BiometricDeviceDirectAdmsTest.php
git commit -m "feat(adms): extend biometric_devices for direct-ADMS devices"
```

---

### Task 2: Fix cross-device misattribution in `BiometricLogController::resolve()`

**Problem this fixes:** `resolve()` currently matches on `device_employee_id` alone, with no `device_id` scoping. Once a second physical device exists, resolving an employee's badge on device A will also silently resolve — and misattribute — any unresolved log with the *same numeric ID* from device B, even though that's very likely a *different real person* enrolled independently on a different terminal. This must be fixed before a second device (FacePro2) goes live, regardless of which transport it uses.

**Files:**
- Modify: `app/Http/Controllers/HR/BiometricLogController.php:98-129`
- Test: `tests/Feature/HR/BiometricResolveDeviceScopingTest.php`

**Interfaces:**
- No signature changes — `resolve(Request $request, BiometricLog $log, DTRService $dtrService)` keeps the same signature; only its internal query scoping changes.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\HR;

use App\Models\HR\BiometricLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BiometricResolveDeviceScopingTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'hr.biometric.manage'], ['module' => 'HR', 'description' => 'x']);
        $role = Role::firstOrCreate(['name' => 'HR']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_resolving_a_log_does_not_resolve_the_same_device_employee_id_from_a_different_device(): void
    {
        $logOnDeviceA = BiometricLog::create([
            'device_employee_id' => '5',
            'device_id'          => 'guardhouse-gt200',
            'log_datetime'       => '2026-09-10 08:00:00',
            'log_type'           => 'time_in',
            'source'             => 'api',
            'is_resolved'        => false,
            'is_duplicate'       => false,
        ]);

        $logOnDeviceB = BiometricLog::create([
            'device_employee_id' => '5',
            'device_id'          => 'FP2-ABC123',
            'log_datetime'       => '2026-09-10 08:05:00',
            'log_type'           => 'time_in',
            'source'             => 'api',
            'is_resolved'        => false,
            'is_duplicate'       => false,
        ]);

        $employeeOnDeviceA = User::factory()->create();

        $this->actingAs($this->manager())
            ->post(route('hr.biometric.resolve', $logOnDeviceA->id), ['user_id' => $employeeOnDeviceA->id])
            ->assertRedirect();

        $this->assertTrue($logOnDeviceA->fresh()->is_resolved);
        $this->assertSame($employeeOnDeviceA->id, $logOnDeviceA->fresh()->user_id);

        // The bug: device B's log for the SAME device_employee_id must stay
        // untouched — it's a different physical device, possibly a
        // completely different real person.
        $this->assertFalse($logOnDeviceB->fresh()->is_resolved);
        $this->assertNull($logOnDeviceB->fresh()->user_id);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricResolveDeviceScopingTest"`
Expected: FAIL — `$logOnDeviceB->fresh()->is_resolved` is `true` (the bug).

- [ ] **Step 3: Fix the query scoping**

In `app/Http/Controllers/HR/BiometricLogController.php`, change:

```php
        // Resolve all unresolved logs with the same device_employee_id
        $resolved = BiometricLog::where('device_employee_id', $log->device_employee_id)
            ->where('is_resolved', false)
            ->update([
                'user_id'     => $request->user_id,
                'is_resolved' => true,
            ]);

        // Generate DTR for the newly resolved logs
        $range = BiometricLog::where('device_employee_id', $log->device_employee_id)
            ->selectRaw('MIN(DATE(log_datetime)) as date_from, MAX(DATE(log_datetime)) as date_to')
            ->first();
```

to:

```php
        // Resolve all unresolved logs with the same device_employee_id FROM
        // THE SAME DEVICE ONLY — two different physical devices can assign
        // the same internal employee number to two different real people.
        $resolved = BiometricLog::where('device_employee_id', $log->device_employee_id)
            ->where('device_id', $log->device_id)
            ->where('is_resolved', false)
            ->update([
                'user_id'     => $request->user_id,
                'is_resolved' => true,
            ]);

        // Generate DTR for the newly resolved logs (same device scoping)
        $range = BiometricLog::where('device_employee_id', $log->device_employee_id)
            ->where('device_id', $log->device_id)
            ->selectRaw('MIN(DATE(log_datetime)) as date_from, MAX(DATE(log_datetime)) as date_to')
            ->first();
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricResolveDeviceScopingTest"`
Expected: PASS.

- [ ] **Step 5: Run the existing biometric resolve/import regression suite**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=Biometric"`
Expected: all existing Biometric-named tests still PASS (single-device resolve behavior is unchanged — `device_id` is always the same value across all of one employee's logs in the single-device case that all prior tests cover).

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/HR/BiometricLogController.php tests/Feature/HR/BiometricResolveDeviceScopingTest.php
git commit -m "fix(biometric): scope log resolution to the originating device"
```

---

### Task 3: Extract `BiometricPunchProcessor`

**Why:** `BiometricPunchIngestController::store()` (the GT200/Atlas-Sentinel-bridge endpoint) contains the full "ingest → resolve names → broadcast → dedup DTR generate" sequence inline. The new direct-ADMS endpoint (Task 4) needs the exact same sequence. Extracting it into a service both controllers call keeps that logic in one place instead of duplicating it — the same reasoning that led to extracting `AttlogLineParser` in the original GT200 work.

**This is a pure refactor** — no behavior change. Protected by the existing `tests/Feature/Api/BiometricPunchIngestTest.php` regression suite (8 tests), run before and after.

**Files:**
- Create: `app/Services/HR/BiometricPunchProcessor.php`
- Modify: `app/Http/Controllers/Api/BiometricPunchIngestController.php`

**Interfaces:**
- Produces: `BiometricPunchProcessor::process(string $rawBody, string $deviceKey, string $deviceLabel): array` returning the same shape `BiometricPunchIngestController::store()` currently builds for its JSON response (`inserted`, `resolved`, `unresolved`, `duplicates`, `skipped` — i.e. `BiometricImportService`'s stats array minus `new_rows`).
- Consumes: `BiometricImportService::ingestApiPunches(string $rawBody, string $deviceKey): array` (existing, unchanged), `DTRService::generate(int $userId, string $from, string $to): void` (existing, unchanged), `App\Events\BiometricPunchRecorded` (existing, unchanged).

- [ ] **Step 1: Run the existing regression suite to confirm the green baseline**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricPunchIngestTest"`
Expected: all 8 tests PASS (this is the safety net for the refactor below).

- [ ] **Step 2: Create the extracted service**

```php
<?php

namespace App\Services\HR;

use App\Events\BiometricPunchRecorded;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Shared "ingest → resolve names → broadcast → dedup DTR generate" sequence
 * for any live biometric punch transport. Used by the Atlas-Sentinel-bridge
 * endpoint (BiometricPunchIngestController) and the direct-ADMS endpoint
 * (AdmsPushController) so both share one implementation instead of
 * duplicating this logic per transport.
 */
class BiometricPunchProcessor
{
    public function __construct(
        private readonly BiometricImportService $importService,
        private readonly DTRService $dtrService,
    ) {
    }

    /** @return array{inserted:int, resolved:int, unresolved:int, duplicates:int, skipped:int} */
    public function process(string $rawBody, string $deviceKey, string $deviceLabel): array
    {
        $stats = $this->importService->ingestApiPunches($rawBody, $deviceKey);

        $userNames = User::whereIn(
            'id',
            array_values(array_filter(array_column($stats['new_rows'], 'user_id')))
        )->pluck('name', 'id');

        foreach ($stats['new_rows'] as $row) {
            rescue(fn () => event(new BiometricPunchRecorded([
                'user_id'            => $row['user_id'],
                'user_name'          => $row['user_id'] ? ($userNames[$row['user_id']] ?? null) : null,
                'device_employee_id' => $row['device_employee_id'],
                'device_label'       => $deviceLabel,
                'log_type'           => $row['log_type'],
                'log_datetime'       => $row['log_datetime'],
                'is_resolved'        => $row['is_resolved'],
            ])));
        }

        // Dedupe to one DTR::generate() call per (user_id, date) pair, no
        // matter how many punches that user had in this batch — a backlog
        // replay can otherwise trigger the same multi-table computation
        // dozens of times for a single employee/day.
        $affectedDates = [];

        foreach ($stats['new_rows'] as $row) {
            if (! $row['user_id']) {
                continue;
            }

            $date = Carbon::parse($row['log_datetime'])->toDateString();
            $affectedDates[$row['user_id'] . '|' . $date] = [
                'user_id' => (int) $row['user_id'],
                'date'    => $date,
            ];
        }

        foreach ($affectedDates as $pair) {
            $this->dtrService->generate($pair['user_id'], $pair['date'], $pair['date']);
        }

        return collect($stats)->except('new_rows')->all();
    }
}
```

- [ ] **Step 3: Rewrite `BiometricPunchIngestController::store()` to use it**

Replace the entire body of `app/Http/Controllers/Api/BiometricPunchIngestController.php` with:

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Services\HR\BiometricPunchProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BiometricPunchIngestController extends Controller
{
    public function store(Request $request, BiometricPunchProcessor $processor): JsonResponse
    {
        $bridge = BiometricDevice::where('ict_equipment_device_id', $request->user()->id)
            ->where('is_active', true)
            ->first();

        if (! $bridge) {
            abort(403, 'This Atlas Sentinel device is not registered as a biometric bridge.');
        }

        $validated = $request->validate([
            'raw_body' => ['required', 'string', 'max:100000'],
        ]);

        $result = $processor->process($validated['raw_body'], $bridge->device_key, $bridge->label);

        $bridge->update(['last_relay_at' => now()]);

        return response()->json(['status' => 'ok'] + $result);
    }
}
```

- [ ] **Step 4: Run the regression suite to confirm nothing changed**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=BiometricPunchIngestTest"`
Expected: all 8 tests still PASS, unchanged.

- [ ] **Step 5: Commit**

```bash
git add app/Services/HR/BiometricPunchProcessor.php app/Http/Controllers/Api/BiometricPunchIngestController.php
git commit -m "refactor(biometric): extract BiometricPunchProcessor shared by bridge and direct-ADMS ingest"
```

---

### Task 4: `AdmsPushController` — direct ADMS endpoint

**Files:**
- Create: `app/Http/Controllers/Api/AdmsPushController.php`
- Create: `routes/adms.php`
- Modify: `bootstrap/app.php`
- Test: `tests/Feature/Api/AdmsPushControllerTest.php`

**Interfaces:**
- Consumes: `BiometricPunchProcessor::process(string $rawBody, string $deviceKey, string $deviceLabel): array` (Task 3), `BiometricDevice` (`serial_number`, `connection_mode`, `is_active`, `device_key`, `label` — Task 1).
- Produces: routes `GET|POST /iclock/cdata`, `GET /iclock/getrequest`, `POST /iclock/devicecmd` — all outside `auth`/CSRF, all requiring `?SN=<registered serial>`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\Api;

use App\Events\BiometricPunchRecorded;
use App\Models\BiometricDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AdmsPushControllerTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmsDevice(string $sn = 'FP2-ABC123'): BiometricDevice
    {
        return BiometricDevice::create([
            'serial_number'   => $sn,
            'connection_mode' => 'adms_direct',
            'device_key'      => $sn,
            'label'           => 'Main Entrance FacePro2',
            'is_active'       => true,
        ]);
    }

    public function test_handshake_from_a_registered_device_returns_config_text(): void
    {
        $this->makeAdmsDevice();

        $response = $this->get('/iclock/cdata?SN=FP2-ABC123&options=all&pushver=2.4.0');

        $response->assertOk();
        $response->assertSee('GET OPTION FROM: SERVER');
    }

    public function test_handshake_from_an_unregistered_serial_is_rejected(): void
    {
        $response = $this->get('/iclock/cdata?SN=UNKNOWN-SN&options=all');

        $response->assertForbidden();
    }

    public function test_attlog_push_from_a_registered_device_is_ingested_and_triggers_dtr(): void
    {
        Event::fake([BiometricPunchRecorded::class]);

        $device = $this->makeAdmsDevice();
        $employee = User::factory()->create(['badge_id' => '101']);

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN=FP2-ABC123&table=ATTLOG',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "101\t2026-09-10 08:00:00\t0\t1"
        );

        $response->assertOk();
        $response->assertSee('OK');

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'user_id'            => $employee->id,
            'device_id'          => 'FP2-ABC123',
            'source'             => 'api',
        ]);

        $this->assertDatabaseHas('dtr_records', [
            'user_id'   => $employee->id,
            'work_date' => '2026-09-10',
        ]);

        $this->assertNotNull($device->fresh()->last_relay_at);

        Event::assertDispatched(BiometricPunchRecorded::class);
    }

    public function test_attlog_push_from_an_unregistered_serial_is_rejected_and_nothing_is_written(): void
    {
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN=UNKNOWN-SN&table=ATTLOG',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "101\t2026-09-10 08:00:00\t0\t1"
        );

        $response->assertForbidden();
        $this->assertDatabaseCount('biometric_logs', 0);
    }

    public function test_getrequest_from_a_registered_device_returns_ok(): void
    {
        $this->makeAdmsDevice();

        $response = $this->get('/iclock/getrequest?SN=FP2-ABC123');

        $response->assertOk();
        $response->assertSee('OK');
    }

    public function test_devicecmd_from_a_registered_device_returns_ok(): void
    {
        $this->makeAdmsDevice();

        $response = $this->post('/iclock/devicecmd?SN=FP2-ABC123');

        $response->assertOk();
    }

    public function test_a_device_registered_in_bridge_mode_cannot_authenticate_as_adms_direct(): void
    {
        BiometricDevice::create([
            'serial_number'   => 'SHOULD-NOT-MATCH',
            'connection_mode' => 'bridge',
            'device_key'      => 'guardhouse-gt200',
            'label'           => 'Main Gate Guardhouse',
            'is_active'       => true,
        ]);

        $response = $this->get('/iclock/cdata?SN=SHOULD-NOT-MATCH&options=all');

        $response->assertForbidden();
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AdmsPushControllerTest"`
Expected: FAIL — routes don't exist yet (404s).

- [ ] **Step 3: Create the controller**

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Services\HR\BiometricPunchProcessor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Handles the Granding/ZKTeco-family ADMS push protocol for biometric
 * terminals that connect straight to the internet (no Atlas Sentinel
 * relay) — e.g. the FacePro2. Paths, query params, and the plain-text
 * response contract are firmware-fixed, not a convention this app chose.
 *
 * The handshake's exact Key=Value fields are a conservative minimal set,
 * unverified against the physical FacePro2 unit (ADMS is not an officially
 * published protocol) — see
 * docs/superpowers/specs/2026-09-15-facepro2-adms-direct-integration-design.md
 * for what to check once the real device is reachable.
 */
class AdmsPushController extends Controller
{
    public function __construct(private readonly BiometricPunchProcessor $processor)
    {
    }

    public function cdata(Request $request)
    {
        $device = $this->authenticateDevice($request);

        if ($request->isMethod('get')) {
            return $this->handshake();
        }

        $table = strtoupper((string) $request->query('table'));

        if ($table === 'ATTLOG') {
            $result = $this->processor->process($request->getContent(), $device->device_key, $device->label);

            Log::info('ADMS ATTLOG push processed', ['serial_number' => $device->serial_number] + $result);
        }

        return $this->ok();
    }

    public function getrequest(Request $request)
    {
        $this->authenticateDevice($request);

        // No remote-management commands (user add/delete, etc.) are
        // implemented yet — always tell the device there's nothing to do.
        return $this->ok();
    }

    public function devicecmd(Request $request)
    {
        $this->authenticateDevice($request);

        return $this->ok();
    }

    private function authenticateDevice(Request $request): BiometricDevice
    {
        $serialNumber = (string) $request->query('SN');

        $device = BiometricDevice::where('serial_number', $serialNumber)
            ->where('connection_mode', 'adms_direct')
            ->where('is_active', true)
            ->first();

        if (! $device) {
            Log::warning('ADMS push rejected: unregistered or inactive serial number', ['SN' => $serialNumber]);
            abort(403, 'Unregistered device.');
        }

        $device->update(['last_relay_at' => now()]);

        return $device;
    }

    private function handshake(): Response
    {
        $body = implode("\n", [
            'GET OPTION FROM: SERVER',
            'Stamp=9999',
            'OpStamp=9999',
            'ErrorDelay=30',
            'Delay=30',
            'TransTimes=00:00;23:59',
            'TransInterval=1',
            'TransFlag=1111000000',
            'Realtime=1',
            'Encrypt=0',
        ]);

        return response($body, 200)->header('Content-Type', 'text/plain');
    }

    private function ok(): Response
    {
        return response('OK', 200)->header('Content-Type', 'text/plain');
    }
}
```

- [ ] **Step 4: Create the route file**

```php
<?php

use App\Http\Controllers\Api\AdmsPushController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Direct ADMS device push (FacePro2 and any future internet-connected
| biometric terminal)
|--------------------------------------------------------------------------
|
| Paths are firmware-fixed by the ADMS/iClock protocol — devices only let
| you configure a server host/port, not a custom path — so these must stay
| exactly /iclock/*. Excluded from CSRF in bootstrap/app.php. No session
| auth: devices authenticate via their own hardware serial number
| (?SN=...) checked against biometric_devices inside AdmsPushController.
|
*/

Route::middleware('throttle:120,1')->group(function () {
    Route::match(['get', 'post'], '/iclock/cdata', [AdmsPushController::class, 'cdata'])
        ->name('adms.cdata');
    Route::get('/iclock/getrequest', [AdmsPushController::class, 'getrequest'])
        ->name('adms.getrequest');
    Route::post('/iclock/devicecmd', [AdmsPushController::class, 'devicecmd'])
        ->name('adms.devicecmd');
});
```

- [ ] **Step 5: Register the route file and the CSRF exception**

In `bootstrap/app.php`, change:

```php
        web: [
            __DIR__.'/../routes/web.php',
            __DIR__.'/../routes/ams.php',
        ],
```

to:

```php
        web: [
            __DIR__.'/../routes/web.php',
            __DIR__.'/../routes/ams.php',
            __DIR__.'/../routes/adms.php',
        ],
```

and, inside the `->withMiddleware(function (Middleware $middleware): void { ... })` closure, directly after the `$middleware->trustProxies(at: '*');` line, add:

```php
        // FacePro2 and other direct-ADMS biometric terminals POST here with
        // no CSRF token — they're hardware, not a browser session. Trust
        // boundary is the SN-allowlist check inside AdmsPushController.
        $middleware->validateCsrfTokens(except: [
            'iclock/*',
        ]);
```

- [ ] **Step 6: Run the tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=AdmsPushControllerTest"`
Expected: all 7 tests PASS.

- [ ] **Step 7: Run the full biometric-related regression suite**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=Biometric"`
Expected: every Biometric-named test (bridge ingest, resolve scoping, direct-ADMS) still PASSES.

- [ ] **Step 8: Commit**

```bash
git add app/Http/Controllers/Api/AdmsPushController.php routes/adms.php bootstrap/app.php tests/Feature/Api/AdmsPushControllerTest.php
git commit -m "feat(adms): add direct-ADMS push endpoint for internet-connected biometric terminals"
```

---

### Task 5: On-site verification (non-code, required before go-live)

This task has no code changes — it's the checklist that turns "the endpoint is correct in isolation" into "the real FacePro2 actually works against it in production." Do not consider this integration done until every item below is checked against the physical device.

- [ ] **Step 1: Confirm the device supports HTTPS.** Open the FacePro2's Comm/Network → Cloud Server/ADMS setting menu. If there is no HTTPS/SSL toggle and the device only supports plain HTTP, this design's core premise (device talks straight to the production HTTPS-only ALB) does not work as-is — stop and re-scope (likely falling back to the relay-agent pattern the GT200 uses) rather than trying to force an HTTP-only device through an HTTPS-only load balancer.
- [ ] **Step 2: Register the physical device.** Read its serial number off the device (usually in its network/system-info screen), then run:
  `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan biometric:register-adms-device <SN> 'Main Entrance FacePro2'"` in dev first, then the production equivalent (ECS exec) once verified.
- [ ] **Step 3: Point the device at the server.** Set its Cloud Server/ADMS host to `mis.crc.pshs.edu.ph` (or the dev/staging host being tested against first), port 443.
- [ ] **Step 4: Coordinate the Cloudflare WAF allowlist with Sir Lyle (OED)** for the `/iclock/*` path before expecting real device traffic to get through — Cloudflare's bot-protection/challenge behavior could otherwise silently block a device that can't solve a JS challenge.
- [ ] **Step 5: Watch `storage/logs/laravel.log`** (or the ECS task's log stream in production) for the device's first handshake attempt. Confirm it sends the expected `GET /iclock/cdata?SN=...` request and reacts sensibly to the handshake response from Step 3/Task 4 — if the device retries in a tight loop or never proceeds to pushing ATTLOG data, the handshake's `Key=Value` fields likely need adjusting (this is the one open protocol item flagged throughout this plan).
- [ ] **Step 6: Trigger a real punch on the device** and confirm it appears in `biometric_logs` (`device_id` = the device's serial number, `source = 'api'`), generates a `dtr_records` row, and shows up on the existing `/hr/biometric` live feed (if the viewer also holds `hr.biometric.monitor`) or the new `/hr/attendance-monitoring` roster (if a separate plan for that module has already shipped).

---

## Self-Review Notes

- **Spec coverage:** protocol endpoints and plain-text response contract (Task 4), data model changes for direct-ADMS devices (Task 1), the shared punch-processing extraction (Task 3), the cross-device resolve() bug fix called out in the spec (Task 2), security/SN-allowlist/rate-limiting (Task 4), the two explicitly-flagged open risks — handshake fields and HTTPS support — carried through as required verification steps rather than silently assumed (Task 5, global constraints). Cloudflare coordination is out of scope for code tasks and flagged as a go-live checklist item (Task 5), matching the spec's assignment of that to Junlou directly.
- **Placeholder scan:** no TBD/TODO; the one deliberately-approximate piece (the handshake `Key=Value` body) is fully written out as real, runnable code, not a placeholder — it's just labeled as unverified against the physical unit, which is a genuine open fact, not missing work.
- **Type consistency:** `BiometricPunchProcessor::process()`'s signature and return shape (Task 3) is used identically by both `BiometricPunchIngestController::store()` (Task 3) and `AdmsPushController::cdata()` (Task 4) — same parameter names/order, same return array shape.
- **Regression protection:** every task that touches existing production code (Task 1's nullable-FK migration, Task 2's `resolve()` fix, Task 3's extraction) has an explicit "run the existing suite" step before declaring the task done, not just a new-test-only check.
