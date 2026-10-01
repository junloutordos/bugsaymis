# Meeting Cost Controls, Roles and Archive Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Limit who can record meetings, cap and meter transcription minutes, require confirmation for long meetings, stop forgotten/silent recordings from costing money, show usage to administrators, and let organizers archive ("delete") meetings.

**Architecture:** A `MeetingQuotaService` (row-locked ledger on `meetings.charged_minutes`) and a `MeetingTranscriptionGate` decide, after the audio is final, whether to transcribe automatically (≤ 60 min and within quota), wait for confirmation (new `pending` status) or skip (silent / over 4 h). Permissions replace the "any employee" policy. A single-row `meeting_settings` table holds the budgets. Archive is a nullable `archived_at` column, never a hard delete.

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL, AWS Transcribe (queue jobs), ffmpeg `volumedetect`, Vue 3 `<script setup>` + Inertia, PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-10-01-meeting-cost-controls-design.md` (read it first; this plan implements it).

## Global Constraints

- Branch/worktree: `feat/meeting-costs` at `.claude/worktrees/meeting-costs`. Run every command from that directory. **Do not push, merge or deploy** — the owner decides.
- Budgets (defaults, editable): campus **3000 min/month**, user **600 min/month**, per meeting **180 min**, auto-transcribe up to **60 min**, pending audio purged after **14 days**, idle prompt after **15 min** of silence (+ **2 min** grace). Hard ceiling **240 min** (Transcribe rejects longer files).
- Cost estimate constants (labelled "estimate"): `usd_per_minute` **0.024**, `php_per_usd` **58**. Silence threshold: ffmpeg `max_volume` below **−50 dB**.
- Permissions: `meetings.record`, `meetings.usage.view`, `meetings.settings.manage` (module `Meetings`). Administrator bypasses via `hasPermission()`. Default grants: `meetings.record` → Secretary (new role), OCD, DivisionChief, MIS; `meetings.usage.view` → MIS, OCD; `meetings.settings.manage` → none.
- A user who holds `meetings.settings.manage` (or is Administrator) is not blocked by the user/campus quotas and may confirm over the per-meeting max (never above the 240-min hard ceiling); their minutes are still counted.
- Usage = `SUM(charged_minutes)` grouped by the month of `transcribe_started_at` in the app timezone (`Asia/Manila`). Archiving never refunds. A failed Transcribe job resets `charged_minutes` to 0.
- Migrations: additive, resumable (`Schema::hasColumn` / `hasTable` guards), with `down()`. Permission/role creation is an idempotent migration (no manual seeding).
- Nothing is hard-deleted: there is no delete endpoint for meetings.
- S3: `Storage::disk('s3')` only (it has `'throw' => false`; check every result). Files travel as base64 JSON, never multipart.
- Vue: plain JS, `<script setup>`, Tailwind conventions from CLAUDE.md, Heroicons outline, Philippine locale (`en-PH`) for dates and `₱` for currency. Stage files by name — never `git add -A` / `.`.
- Commit trailer on every commit:
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_011fpsCurcLHkfSXo2LJKpW8`.
- Test command (the container mounts the main checkout, so the worktree path is nested; own test schema avoids contention; `env` keeps the variables on the php process). Abbreviated below as `ARTISAN_TEST <args>`:
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis/.claude/worktrees/meeting-costs && env OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_costs php artisan test <args>"`
  Each run migrates a fresh schema (~60 s), so batch assertions into few runs. JS tests: `npm run test:js`.

## Review Focus

1. Two charges racing past the campus cap: `charge()` must serialize on the `meeting_settings` row (`lockForUpdate`) so the cap cannot be exceeded by simultaneous confirmations (Task 3).
2. Month boundaries: a charge at 23:59 on the last day (Asia/Manila) belongs to that month and 00:00 on the 1st to the next (Task 3).
3. A quiet-room recording must not be silently discarded without a trace: silent detection logs the measured dB for tuning (Task 5).
4. A `pending` meeting past its purge date: audio deleted, status `failed`, confirm refused (Task 6).
5. A user whose role is removed mid-recording can still finish and upload the chunks of that meeting (policy applies only at start), and listed participants keep read access after the gate change (Task 2).

---

### Task 0: Worktree setup and baseline

**Files:** none committed.

- [ ] **Step 1: Make the worktree runnable**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.claude/worktrees/meeting-costs
cp -R ../../../vendor vendor          # a COPY: a symlink would autoload the main checkout's app/ instead of this worktree's
cp ../../../.env .env
ln -s ../../../node_modules node_modules
mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
cd /Users/junlou/bugsaymis-docker && docker compose exec -T mysql mysql -uroot -proot -e 'CREATE DATABASE IF NOT EXISTS bugsaymis_test_costs'
```

- [ ] **Step 2: Baseline**

Run: `ARTISAN_TEST tests/Feature/Meetings` and `npm run test:js`. Expected: all PASS (119 PHP, 50 JS at the start of this branch). Confirm `ffmpeg -version` works in the dev container (`docker compose exec -T php ffmpeg -version`); if it is missing, `docker compose exec -T php bash -c "apt-get update && apt-get install -y ffmpeg"` (session-only). Real-ffmpeg tests skip themselves otherwise.

---

### Task 1: Schema, settings model, config, permission/role migration

**Files:**
- Create: `database/migrations/2026_10_01_150000_add_meeting_cost_control_schema.php`, `database/migrations/2026_10_01_150100_create_meeting_permissions_and_secretary_role.php`, `app/Models/Meetings/MeetingSetting.php`, `app/Models/Meetings/MeetingUsageAlert.php`
- Modify: `app/Models/Meetings/Meeting.php`, `config/meetings.php`
- Test: `tests/Feature/Meetings/MeetingCostSchemaTest.php`

**Interfaces:**
- Produces: `meetings` columns `billable_minutes` (uint null), `charged_minutes` (uint default 0), `transcribe_started_at` (ts null), `max_duration_ms` (bigint null), `archived_at` (ts null), `archived_by` (bigint null); tables `meeting_settings`, `meeting_usage_alerts`; `MeetingSetting::current(): MeetingSetting` (row id 1, created with column defaults when missing); `Meeting::STATUS_PENDING = 'pending'`; `Meeting::isArchived(): bool`; config keys `meetings.hard_max_minutes` 240, `meetings.silence_max_volume_db` −50, `meetings.idle_grace_minutes` 2, `meetings.usd_per_minute` 0.024, `meetings.php_per_usd` 58; permissions + Secretary role as in Global Constraints.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingCostSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_row_is_created_with_the_approved_defaults(): void
    {
        $s = MeetingSetting::current();

        $this->assertSame(3000, $s->campus_monthly_minutes);
        $this->assertSame(600, $s->user_monthly_minutes);
        $this->assertSame(180, $s->per_meeting_max_minutes);
        $this->assertSame(60, $s->auto_transcribe_max_minutes);
        $this->assertSame(14, $s->pending_purge_days);
        $this->assertSame(15, $s->idle_minutes);
        $this->assertSame(1, MeetingSetting::count());
        $this->assertSame(1, MeetingSetting::current()->id);   // second call reuses the row
        $this->assertSame(1, MeetingSetting::count());
    }

    public function test_meeting_has_the_ledger_and_archive_columns(): void
    {
        $this->assertSame('pending', Meeting::STATUS_PENDING);
        $m = new Meeting(['archived_at' => now()]);
        $this->assertTrue($m->isArchived());
        $this->assertFalse((new Meeting())->isArchived());
        $this->assertSame(240, config('meetings.hard_max_minutes'));
    }

    public function test_permissions_and_secretary_role_are_created_with_default_grants(): void
    {
        foreach (['meetings.record', 'meetings.usage.view', 'meetings.settings.manage'] as $p) {
            $this->assertNotNull(Permission::where('name', $p)->first(), $p);
        }
        $secretary = Role::where('name', 'Secretary')->first();
        $this->assertNotNull($secretary);
        $this->assertTrue($secretary->permissions()->where('name', 'meetings.record')->exists());
        $this->assertFalse($secretary->permissions()->where('name', 'meetings.settings.manage')->exists());
    }
}
```

- [ ] **Step 2: Run it to verify it fails** — `ARTISAN_TEST tests/Feature/Meetings/MeetingCostSchemaTest.php` → FAIL (class `MeetingSetting` not found).

- [ ] **Step 3: Schema migration** (`2026_10_01_150000_add_meeting_cost_control_schema.php`)

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Every change is guarded separately so a partially-applied run can resume.
    public function up(): void
    {
        $columns = [
            'billable_minutes' => fn (Blueprint $t) => $t->unsignedInteger('billable_minutes')->nullable()->after('duration_ms'),
            'charged_minutes' => fn (Blueprint $t) => $t->unsignedInteger('charged_minutes')->default(0)->after('billable_minutes'),
            'transcribe_started_at' => fn (Blueprint $t) => $t->timestamp('transcribe_started_at')->nullable()->after('charged_minutes'),
            'max_duration_ms' => fn (Blueprint $t) => $t->unsignedBigInteger('max_duration_ms')->nullable()->after('transcribe_started_at'),
            'archived_at' => fn (Blueprint $t) => $t->timestamp('archived_at')->nullable()->index()->after('max_duration_ms'),
            'archived_by' => fn (Blueprint $t) => $t->unsignedBigInteger('archived_by')->nullable()->after('archived_at'),
        ];
        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('meetings', $name)) {
                Schema::table('meetings', $add);
            }
        }

        if (! Schema::hasTable('meeting_settings')) {
            Schema::create('meeting_settings', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
                $t->unsignedInteger('campus_monthly_minutes')->default(3000);
                $t->unsignedInteger('user_monthly_minutes')->default(600);
                $t->unsignedInteger('per_meeting_max_minutes')->default(180);
                $t->unsignedInteger('auto_transcribe_max_minutes')->default(60);
                $t->unsignedInteger('pending_purge_days')->default(14);
                $t->unsignedInteger('idle_minutes')->default(15);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('meeting_usage_alerts')) {
            Schema::create('meeting_usage_alerts', function (Blueprint $t) {
                $t->id();
                $t->string('period', 7);                 // YYYY-MM
                $t->unsignedTinyInteger('threshold');    // 80 | 100
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['period', 'threshold']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_usage_alerts');
        Schema::dropIfExists('meeting_settings');
        foreach (['archived_by', 'archived_at', 'max_duration_ms', 'transcribe_started_at', 'charged_minutes', 'billable_minutes'] as $col) {
            if (Schema::hasColumn('meetings', $col)) {
                Schema::table('meetings', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
```

- [ ] **Step 4: Permission/role migration** (`2026_10_01_150100_create_meeting_permissions_and_secretary_role.php`)

```php
<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const PERMISSIONS = [
        'meetings.record' => 'Record or upload a meeting recording',
        'meetings.usage.view' => 'View meeting transcription usage',
        'meetings.settings.manage' => 'Edit meeting budgets; not blocked by quotas',
    ];

    private const GRANTS = [
        'meetings.record' => ['Secretary', 'OCD', 'DivisionChief', 'MIS'],
        'meetings.usage.view' => ['MIS', 'OCD'],
    ];

    public function up(): void
    {
        Role::firstOrCreate(['name' => 'Secretary'], ['description' => 'Records and uploads meetings']);

        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Meetings', 'description' => $description]);
        }

        foreach (self::GRANTS as $permission => $roles) {
            $id = Permission::where('name', $permission)->value('id');
            foreach ($roles as $roleName) {
                Role::where('name', $roleName)->first()?->permissions()->syncWithoutDetaching([$id]);
            }
        }
    }

    public function down(): void
    {
        Permission::whereIn('name', array_keys(self::PERMISSIONS))->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
        $secretary = Role::where('name', 'Secretary')->first();
        if ($secretary && ! $secretary->users()->exists()) {
            $secretary->permissions()->detach();
            $secretary->delete();
        }
    }
};
```

- [ ] **Step 5: Models and config**

`app/Models/Meetings/MeetingSetting.php`:

```php
<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingSetting extends Model
{
    public $incrementing = false;

    protected $fillable = [
        'campus_monthly_minutes', 'user_monthly_minutes', 'per_meeting_max_minutes',
        'auto_transcribe_max_minutes', 'pending_purge_days', 'idle_minutes',
    ];

    protected $casts = [
        'campus_monthly_minutes' => 'integer', 'user_monthly_minutes' => 'integer', 'per_meeting_max_minutes' => 'integer',
        'auto_transcribe_max_minutes' => 'integer', 'pending_purge_days' => 'integer', 'idle_minutes' => 'integer',
    ];

    /** The single settings row (id 1); created with the column defaults the first time it is needed. */
    public static function current(): self
    {
        $row = static::find(1) ?? static::forceCreate(['id' => 1]);

        return $row->refresh();
    }
}
```

`app/Models/Meetings/MeetingUsageAlert.php`:

```php
<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingUsageAlert extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['period', 'threshold'];
}
```

`Meeting.php`: add `public const STATUS_PENDING = 'pending';`; add to `$fillable`: `'billable_minutes', 'charged_minutes', 'transcribe_started_at', 'max_duration_ms', 'archived_at', 'archived_by'`; add casts `'transcribe_started_at' => 'datetime', 'archived_at' => 'datetime', 'billable_minutes' => 'integer', 'charged_minutes' => 'integer', 'max_duration_ms' => 'integer'`; add method

```php
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
```

`config/meetings.php` — add inside the array:

```php
    // Cost controls (see docs/superpowers/specs/2026-10-01-meeting-cost-controls-design.md).
    'hard_max_minutes' => 240,            // Amazon Transcribe rejects audio longer than 4 hours
    'silence_max_volume_db' => -50,       // a recording whose loudest moment is quieter than this is treated as silent
    'idle_grace_minutes' => 2,            // time to answer "Still recording?" before the recorder stops itself
    'usd_per_minute' => 0.024,            // AWS Transcribe standard batch, for the usage estimate only
    'php_per_usd' => 58,
```

- [ ] **Step 6: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS (existing 119 + 3 new).

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_10_01_150000_add_meeting_cost_control_schema.php database/migrations/2026_10_01_150100_create_meeting_permissions_and_secretary_role.php app/Models/Meetings/MeetingSetting.php app/Models/Meetings/MeetingUsageAlert.php app/Models/Meetings/Meeting.php config/meetings.php tests/Feature/Meetings/MeetingCostSchemaTest.php
git commit -m "feat(meetings): cost-control schema, settings model, permissions and Secretary role"
```

---

### Task 2: Gate — recording requires the `meetings.record` permission

**Files:**
- Create: `tests/Support/CreatesMeetingUsers.php`
- Modify: `app/Policies/MeetingPolicy.php:12-19`, `app/Http/Controllers/Meetings/MeetingController.php` (`index`), `resources/js/Pages/Meetings/Index.vue`, `tests/Feature/Meetings/MeetingAccessTest.php`, and every existing Meetings test that calls `meetings.store` / `meetings.uploads.store` with a plain factory user.
- Test: `tests/Feature/Meetings/MeetingAccessTest.php` (rewritten record tests), `tests/Feature/Meetings/MeetingHttpTest.php` (new prop test)

**Interfaces:**
- Produces: `Tests\Support\CreatesMeetingUsers` trait with `userWithPermissions(array $permissions, array $attributes = []): User`, `recorder(array $attributes = []): User` (has `meetings.record`), `budgetAdmin(): User` (has all three meetings permissions); `MeetingPolicy::record(User): bool` = `hasPermission('meetings.record')`; Meetings Index prop `can_record` (bool).

- [ ] **Step 1: Test helper**

```php
<?php

namespace Tests\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

trait CreatesMeetingUsers
{
    /** A user whose (throw-away) role grants exactly these permissions. */
    protected function userWithPermissions(array $permissions, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $role = Role::create(['name' => 'T'.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'Meetings'])->id);
        }
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    protected function recorder(array $attributes = []): User
    {
        return $this->userWithPermissions(['meetings.record'], $attributes);
    }

    protected function budgetAdmin(): User
    {
        return $this->userWithPermissions(['meetings.record', 'meetings.usage.view', 'meetings.settings.manage']);
    }
}
```

- [ ] **Step 2: Failing tests** — in `MeetingAccessTest`, replace the two tests `test_employees_can_record_but_students_and_parents_cannot` and `test_record_ability_matches_the_employees_scope` with (add `use Tests\Support\CreatesMeetingUsers;` and `use CreatesMeetingUsers;` in the class):

```php
    public function test_only_users_with_the_record_permission_can_record(): void
    {
        $plain = User::factory()->create();
        $recorder = $this->recorder();

        $this->assertFalse($plain->can('record', Meeting::class));
        $this->assertTrue($recorder->can('record', Meeting::class));
    }

    public function test_administrator_can_record_and_students_cannot(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $student = User::factory()->create();
        $student->roles()->attach(Role::firstOrCreate(['name' => 'Student'])->id);

        $this->assertTrue($admin->can('record', Meeting::class));
        $this->assertFalse($student->can('record', Meeting::class));
    }

    public function test_a_listed_participant_without_the_permission_can_still_view(): void
    {
        $organizer = $this->recorder();
        $participant = User::factory()->create();
        $m = $this->meeting($organizer, [$participant]);

        $this->assertTrue($participant->can('view', $m));
        $this->assertFalse($participant->can('record', Meeting::class));
    }
```

Add to `MeetingHttpTest` (it already imports `User`, `Meeting`; add the trait):

```php
    public function test_index_tells_the_page_whether_the_user_can_record(): void
    {
        $this->actingAs($this->recorder())->get(route('meetings.index'))
            ->assertInertia(fn ($p) => $p->where('can_record', true));
        $this->actingAs(User::factory()->create())->get(route('meetings.index'))
            ->assertInertia(fn ($p) => $p->where('can_record', false));
        $this->actingAs(User::factory()->create())->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])->assertForbidden();
    }
```

- [ ] **Step 3: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingAccessTest.php tests/Feature/Meetings/MeetingHttpTest.php` → new tests FAIL (plain users can still record; no `can_record` prop).

- [ ] **Step 4: Implement**

`MeetingPolicy::record`:

```php
    /** Recording and uploading are limited to roles holding `meetings.record` (Administrator bypasses). */
    public function record(User $user): bool
    {
        return $user->hasPermission('meetings.record');
    }
```

`MeetingController::index` — change the render to `return Inertia::render('Meetings/Index', ['meetings' => $meetings, 'can_record' => $request->user()->can('record', Meeting::class)]);`

`Index.vue`: add `can_record: Boolean` to `defineProps({ meetings: Array, can_record: Boolean })` and `v-if="can_record"` on the "Upload a recording" `<button>` and on `<MeetingUploadModal …>`.

- [ ] **Step 5: Fix existing tests that relied on "any employee"** — run the whole suite `ARTISAN_TEST tests/Feature/Meetings`. Every failure that is a 403 on `meetings.store` or `meetings.uploads.store` is a test using a plain `User::factory()->create()` as the organizer who hits those endpoints (mainly `MeetingHttpTest`, `MeetingUploadHttpTest`, `MeetingHardeningTest`, `MeetingMinutesHttpTest`). In those tests add `use Tests\Support\CreatesMeetingUsers;` + `use CreatesMeetingUsers;` and replace that organizer's `User::factory()->create()` with `$this->recorder()`. Do not weaken any assertion. Tests that call the services directly (no HTTP) need no change.

- [ ] **Step 6: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS; `npx vite build` → success.

- [ ] **Step 7: Commit**

```bash
git add tests/Support/CreatesMeetingUsers.php app/Policies/MeetingPolicy.php app/Http/Controllers/Meetings/MeetingController.php resources/js/Pages/Meetings/Index.vue tests/Feature/Meetings
git commit -m "feat(meetings): recording and upload require the meetings.record permission"
```

---

### Task 3: MeetingQuotaService — usage ledger, charge, release, 80/100% alerts

**Files:**
- Create: `app/Services/Meetings/MeetingQuotaService.php`, `app/Services/Meetings/MeetingQuotaException.php`
- Test: `tests/Feature/Meetings/MeetingQuotaServiceTest.php`

**Interfaces:**
- Consumes: `MeetingSetting::current()`, `MeetingUsageAlert`, `Meeting` columns (Task 1), `Tests\Support\CreatesMeetingUsers`.
- Produces (`App\Services\Meetings\MeetingQuotaService`, resolvable with `app()`):
  - `usedInMonth(?int $userId = null, ?\Carbon\CarbonInterface $at = null): int`
  - `overrides(User $user): bool` — holds `meetings.settings.manage`
  - `remaining(User $user): array{user:int,campus:int,per_meeting:int}`
  - `allowedMinutes(User $user): int` — minutes a new recording may use (≤ 0 means refused)
  - `check(Meeting $meeting, bool $override): void` — throws `MeetingQuotaException` (public `string $reason` = `per_meeting|user_quota|campus_quota`, human message)
  - `charge(Meeting $meeting, bool $override = false): void` — atomic; sets `charged_minutes = billable_minutes`, `transcribe_started_at = now()`; then fires 80/100 % alerts
  - `release(Meeting $meeting): void` — `charged_minutes = 0`

- [ ] **Step 1: Failing tests**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\Role;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use App\Services\Meetings\MeetingQuotaException;
use App\Services\Meetings\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingQuotaServiceTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private MeetingQuotaService $quota;

    protected function setUp(): void
    {
        parent::setUp();
        $this->quota = app(MeetingQuotaService::class);
    }

    private function meeting(User $u, int $billable, array $extra = []): Meeting
    {
        return Meeting::create(array_merge([
            'organizer_id' => $u->id, 'title' => 'T', 'status' => 'processing', 'started_at' => now(),
            'billable_minutes' => $billable,
        ], $extra));
    }

    public function test_usage_counts_only_the_month_and_timezone_boundaries_hold(): void
    {
        $u = $this->recorder();
        $at = Carbon::parse('2026-10-15 12:00', 'Asia/Manila');
        $this->meeting($u, 10, ['charged_minutes' => 10, 'transcribe_started_at' => Carbon::parse('2026-09-30 23:59:59', 'Asia/Manila')]);
        $this->meeting($u, 20, ['charged_minutes' => 20, 'transcribe_started_at' => Carbon::parse('2026-10-01 00:00:00', 'Asia/Manila')]);
        $this->meeting($u, 30, ['charged_minutes' => 30, 'transcribe_started_at' => Carbon::parse('2026-10-31 23:59:59', 'Asia/Manila')]);
        $this->meeting($u, 40, ['charged_minutes' => 40, 'transcribe_started_at' => Carbon::parse('2026-11-01 00:00:00', 'Asia/Manila')]);
        $this->meeting($this->recorder(), 5, ['charged_minutes' => 5, 'transcribe_started_at' => Carbon::parse('2026-10-10', 'Asia/Manila')]);

        $this->assertSame(55, $this->quota->usedInMonth(null, $at));
        $this->assertSame(50, $this->quota->usedInMonth($u->id, $at));
    }

    public function test_archived_meetings_still_count_and_released_ones_do_not(): void
    {
        $u = $this->recorder();
        $a = $this->meeting($u, 30, ['charged_minutes' => 30, 'transcribe_started_at' => now(), 'archived_at' => now()]);
        $b = $this->meeting($u, 20, ['charged_minutes' => 20, 'transcribe_started_at' => now()]);
        $this->assertSame(50, $this->quota->usedInMonth());

        $this->quota->release($b);
        $this->assertSame(30, $this->quota->usedInMonth());
    }

    public function test_remaining_and_allowed_minutes(): void
    {
        $u = $this->recorder();
        MeetingSetting::current()->update(['user_monthly_minutes' => 100, 'campus_monthly_minutes' => 1000, 'per_meeting_max_minutes' => 60]);
        $this->meeting($u, 70, ['charged_minutes' => 70, 'transcribe_started_at' => now()]);

        $this->assertSame(['user' => 30, 'campus' => 930, 'per_meeting' => 60], $this->quota->remaining($u));
        $this->assertSame(30, $this->quota->allowedMinutes($u));
        $this->assertSame(60, $this->quota->allowedMinutes($this->budgetAdmin()));   // overrides: only the per-meeting cap applies
    }

    public function test_charge_refuses_over_user_campus_and_per_meeting_limits(): void
    {
        $u = $this->recorder();
        MeetingSetting::current()->update(['user_monthly_minutes' => 100, 'campus_monthly_minutes' => 150, 'per_meeting_max_minutes' => 90]);

        $tooLong = $this->meeting($u, 95);
        $this->assertReason('per_meeting', fn () => $this->quota->charge($tooLong));

        $this->quota->charge($this->meeting($u, 80));                       // user used 80 of 100
        $this->assertReason('user_quota', fn () => $this->quota->charge($this->meeting($u, 30)));

        $other = $this->recorder();
        $this->quota->charge($this->meeting($other, 70));                   // campus used 150 of 150
        $this->assertReason('campus_quota', fn () => $this->quota->charge($this->meeting($this->recorder(), 1)));
    }

    private function assertReason(string $reason, \Closure $fn): void
    {
        try {
            $fn();
            $this->fail('expected MeetingQuotaException');
        } catch (MeetingQuotaException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function test_override_bypasses_user_and_campus_quota_but_is_still_counted(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 10, 'campus_monthly_minutes' => 10, 'per_meeting_max_minutes' => 30]);
        $admin = $this->budgetAdmin();
        $m = $this->meeting($admin, 120);

        $this->quota->charge($m, true);

        $this->assertSame(120, $m->fresh()->charged_minutes);
        $this->assertNotNull($m->fresh()->transcribe_started_at);
        $this->assertSame(120, $this->quota->usedInMonth());
    }

    public function test_alerts_fire_once_per_threshold_to_budget_managers(): void
    {
        Notification::fake();
        MeetingSetting::current()->update(['campus_monthly_minutes' => 100, 'user_monthly_minutes' => 1000, 'per_meeting_max_minutes' => 240]);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $manager = $this->userWithPermissions(['meetings.settings.manage']);
        $plain = $this->recorder();

        $this->quota->charge($this->meeting($plain, 79));
        Notification::assertNothingSent();

        $this->quota->charge($this->meeting($plain, 2));                    // 81 %
        Notification::assertSentTo($admin, RequestStatusNotification::class);
        Notification::assertSentTo($manager, RequestStatusNotification::class);
        Notification::assertNotSentTo($plain, RequestStatusNotification::class);

        $this->quota->charge($this->meeting($plain, 3));                    // 84 % — no repeat of the 80 % alert
        Notification::assertSentToTimes($admin, RequestStatusNotification::class, 1);

        $this->quota->charge($this->meeting($plain, 20), true);             // 104 % — the 100 % alert
        Notification::assertSentToTimes($admin, RequestStatusNotification::class, 2);
    }
}
```

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingQuotaServiceTest.php` → FAIL (class not found).

- [ ] **Step 3: Implement**

`MeetingQuotaException.php`:

```php
<?php

namespace App\Services\Meetings;

class MeetingQuotaException extends \RuntimeException
{
    /** @param string $reason per_meeting | user_quota | campus_quota */
    public function __construct(public string $reason, string $message)
    {
        parent::__construct($message);
    }
}
```

`MeetingQuotaService.php`:

```php
<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\Meetings\MeetingUsageAlert;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** The minutes ledger: every transcription is charged to its organizer and to the campus budget for the month. */
class MeetingQuotaService
{
    public function usedInMonth(?int $userId = null, ?CarbonInterface $at = null): int
    {
        $at = $at ? $at->copy() : now();
        $q = Meeting::where('charged_minutes', '>', 0)
            ->whereBetween('transcribe_started_at', [$at->copy()->startOfMonth(), $at->copy()->endOfMonth()]);
        if ($userId !== null) {
            $q->where('organizer_id', $userId);
        }

        return (int) $q->sum('charged_minutes');
    }

    /** Budget managers (and Administrators) are not blocked by the user/campus quotas; their minutes still count. */
    public function overrides(User $user): bool
    {
        return $user->hasPermission('meetings.settings.manage');
    }

    /** @return array{user:int,campus:int,per_meeting:int} */
    public function remaining(User $user): array
    {
        $s = MeetingSetting::current();

        return [
            'user' => max(0, $s->user_monthly_minutes - $this->usedInMonth($user->id)),
            'campus' => max(0, $s->campus_monthly_minutes - $this->usedInMonth()),
            'per_meeting' => $s->per_meeting_max_minutes,
        ];
    }

    /** Minutes a NEW recording may use; 0 means the user may not start one. */
    public function allowedMinutes(User $user): int
    {
        $r = $this->remaining($user);

        return $this->overrides($user) ? $r['per_meeting'] : min($r['per_meeting'], $r['user'], $r['campus']);
    }

    /** @throws MeetingQuotaException */
    public function check(Meeting $meeting, bool $override): void
    {
        $s = MeetingSetting::current();
        $minutes = max(1, (int) $meeting->billable_minutes);

        if ($override) {
            return;
        }
        if ($minutes > $s->per_meeting_max_minutes) {
            throw new MeetingQuotaException('per_meeting', "This meeting is {$minutes} minutes, over the {$s->per_meeting_max_minutes}-minute limit per meeting. Ask an administrator to approve it.");
        }
        $userLeft = $s->user_monthly_minutes - $this->usedInMonth($meeting->organizer_id);
        if ($minutes > $userLeft) {
            throw new MeetingQuotaException('user_quota', 'Your monthly transcription allowance is not enough for this meeting ('.max(0, $userLeft)." minutes left, {$minutes} needed). Ask an administrator to approve it.");
        }
        $campusLeft = $s->campus_monthly_minutes - $this->usedInMonth();
        if ($minutes > $campusLeft) {
            throw new MeetingQuotaException('campus_quota', 'The campus transcription budget for this month is used up. Ask an administrator to approve it.');
        }
    }

    /** Atomic: serialised on the settings row so simultaneous confirmations cannot overshoot the cap. */
    public function charge(Meeting $meeting, bool $override = false): void
    {
        DB::transaction(function () use ($meeting, $override) {
            MeetingSetting::current();                                  // make sure the row exists
            MeetingSetting::whereKey(1)->lockForUpdate()->first();      // serialise concurrent charges
            $this->check($meeting, $override);
            Meeting::whereKey($meeting->id)->update([
                'charged_minutes' => max(1, (int) $meeting->billable_minutes),
                'transcribe_started_at' => now(),
            ]);
        });
        $meeting->refresh();
        $this->alert();
    }

    /** A failed Transcribe job is not billed, so its minutes go back to the budget. */
    public function release(Meeting $meeting): void
    {
        Meeting::whereKey($meeting->id)->update(['charged_minutes' => 0]);
    }

    private function alert(): void
    {
        $cap = MeetingSetting::current()->campus_monthly_minutes;
        $used = $this->usedInMonth();
        $period = now()->format('Y-m');

        foreach ([80, 100] as $threshold) {
            if ($used * 100 < $cap * $threshold) {
                continue;
            }
            $alert = MeetingUsageAlert::firstOrCreate(['period' => $period, 'threshold' => $threshold]);
            if (! $alert->wasRecentlyCreated) {
                continue;
            }
            $managers = User::whereHas('roles', fn ($r) => $r->where('name', 'Administrator')
                ->orWhereHas('permissions', fn ($p) => $p->where('name', 'meetings.settings.manage')))->get();
            foreach ($managers as $m) {
                $m->notify(new RequestStatusNotification(
                    'Meetings budget',
                    'Transcription usage',
                    "Campus usage reached {$threshold}% ({$used} of {$cap} minutes) this month",
                    url('/meetings/usage'),
                ));
            }
        }
    }
}
```

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingQuotaServiceTest.php` → PASS (6 tests); then `ARTISAN_TEST tests/Feature/Meetings` → all PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Meetings/MeetingQuotaService.php app/Services/Meetings/MeetingQuotaException.php tests/Feature/Meetings/MeetingQuotaServiceTest.php
git commit -m "feat(meetings): MeetingQuotaService — monthly minutes ledger, atomic charge, 80/100% alerts"
```

---

### Task 4: Enforce the allowance at recording/upload start; quota endpoint

**Files:**
- Create: `app/Http/Controllers/Meetings/MeetingQuotaController.php`
- Modify: `app/Services/Meetings/MeetingRecordingService.php` (`start`, `storeChunk`), `app/Services/Meetings/MeetingUploadService.php` (`start`), `app/Http/Controllers/Meetings/MeetingUploadController.php` (error map), `routes/meetings.php`, existing tests that assert the old 4-hour cap
- Test: `tests/Feature/Meetings/MeetingQuotaHttpTest.php`

**Interfaces:**
- Consumes: `MeetingQuotaService::allowedMinutes/remaining/overrides` (Task 3), `MeetingSetting`.
- Produces: `MeetingRecordingException` reason `quota_exhausted` (HTTP 409) from recording start and upload start; `meetings.max_duration_ms` set to `allowedMinutes * 60000` at recording start and enforced by `storeChunk` (existing `max_duration` code); `GET /meetings/quota` (`meetings.quota`) → `{can_record: bool, allowed_minutes: int, remaining: {user, campus, per_meeting}, idle_minutes: int, idle_grace_minutes: int}`.

- [ ] **Step 1: Failing tests**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingQuotaHttpTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function used(int $userId, int $minutes): void
    {
        Meeting::create(['organizer_id' => $userId, 'title' => 'old', 'status' => 'ready', 'started_at' => now(),
            'billable_minutes' => $minutes, 'charged_minutes' => $minutes, 'transcribe_started_at' => now()]);
    }

    private function files(): array
    {
        return [['name' => 'a.mp3', 'size' => 5, 'recorded_at' => '2026-10-01T01:00:00Z']];
    }

    public function test_recording_start_is_refused_when_the_user_has_no_minutes_left(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 50]);
        $u = $this->recorder();
        $this->used($u->id, 50);

        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])
            ->assertStatus(409)->assertJsonPath('code', 'quota_exhausted');
    }

    public function test_recording_start_stores_the_allowance_and_chunks_beyond_it_are_rejected(): void
    {
        Storage::fake('s3');
        MeetingSetting::current()->update(['user_monthly_minutes' => 10]);
        $u = $this->recorder();
        $id = $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])->json('id');
        $this->assertSame(600000, Meeting::find($id)->max_duration_ms);   // 10 minutes

        $chunk = fn (int $seq, int $ms) => ['seq' => $seq, 'duration_ms' => $ms, 'audio_base64' => 'data:audio/webm;codecs=opus;base64,'.base64_encode('abc')];
        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), $chunk(0, 600000))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), $chunk(1, 1000))->assertStatus(422)->assertJsonPath('code', 'max_duration');
    }

    public function test_budget_managers_are_not_blocked_by_exhausted_quota(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 10, 'campus_monthly_minutes' => 10]);
        $admin = $this->budgetAdmin();
        $this->used($admin->id, 500);

        $this->actingAs($admin)->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])->assertCreated();
    }

    public function test_upload_start_is_refused_when_the_campus_budget_is_used_up(): void
    {
        MeetingSetting::current()->update(['campus_monthly_minutes' => 20]);
        $this->used($this->recorder()->id, 20);

        $this->actingAs($this->recorder())->postJson(route('meetings.uploads.store'), ['title' => 'U', 'consent' => true, 'files' => $this->files()])
            ->assertStatus(409)->assertJsonPath('code', 'quota_exhausted');
    }

    public function test_quota_endpoint_reports_remaining_minutes_and_idle_settings(): void
    {
        $u = $this->recorder();
        $this->used($u->id, 100);

        $this->actingAs($u)->getJson(route('meetings.quota'))
            ->assertOk()
            ->assertJsonPath('can_record', true)
            ->assertJsonPath('remaining.user', 500)
            ->assertJsonPath('allowed_minutes', 180)
            ->assertJsonPath('idle_minutes', 15)
            ->assertJsonPath('idle_grace_minutes', 2);

        $this->actingAs(\App\Models\User::factory()->create())->getJson(route('meetings.quota'))->assertJsonPath('can_record', false);
    }
}
```

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingQuotaHttpTest.php` → FAIL (route not defined / no 409).

- [ ] **Step 3: Implement**

`MeetingRecordingService::start` — directly after the `active_exists` guard add:

```php
        $allowed = app(MeetingQuotaService::class)->allowedMinutes($organizer);
        if ($allowed <= 0) {
            throw new MeetingRecordingException('quota_exhausted', 'The monthly transcription allowance is used up, so a new recording cannot be started. Ask an administrator for more minutes.');
        }
```

and in the `Meeting::create([...])` array add `'max_duration_ms' => $allowed * 60000,`. In `storeChunk` replace `if ($already + $durationMs > self::MAX_DURATION_MS) {` with `if ($already + $durationMs > ($meeting->max_duration_ms ?? self::MAX_DURATION_MS)) {` and change the message to `'The time limit for this recording was reached.'`.

`MeetingUploadService::start` — after the `active_exists` guard add the same check with message `'The monthly transcription allowance is used up, so a recording cannot be uploaded. Ask an administrator for more minutes.'` (reason `quota_exhausted`). `MeetingUploadController::error` — add `'quota_exhausted'` to the 409 arm: `'not_recording', 'active_exists', 'quota_exhausted' => 409,`.

`MeetingQuotaController`:

```php
<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Services\Meetings\MeetingQuotaService;
use Illuminate\Http\Request;

class MeetingQuotaController extends Controller
{
    public function show(Request $request, MeetingQuotaService $quota)
    {
        $user = $request->user();

        return response()->json([
            'can_record' => $user->can('record', Meeting::class),
            'allowed_minutes' => $quota->allowedMinutes($user),
            'remaining' => $quota->remaining($user),
            'idle_minutes' => MeetingSetting::current()->idle_minutes,
            'idle_grace_minutes' => config('meetings.idle_grace_minutes'),
        ]);
    }
}
```

`routes/meetings.php`: add `use App\Http\Controllers\Meetings\MeetingQuotaController;` and, with the other literal routes before the `{meeting}` group: `Route::get('/quota', [MeetingQuotaController::class, 'show'])->name('quota');`

- [ ] **Step 4: Fix tests that asserted the 4-hour cap** — run `ARTISAN_TEST tests/Feature/Meetings`. A meeting created through `start()` now carries the default 180-minute allowance, so any existing test that sends more than 180 minutes of chunks (e.g. the "4-hour recording limit" case in `MeetingHardeningTest`/`MeetingRecordingTest`) must be updated to the new limit (3 h) or must set `max_duration_ms` to `null` on the meeting row it creates. Keep the assertion's intent (a chunk beyond the limit is rejected with code `max_duration`).

- [ ] **Step 5: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/Meetings/MeetingQuotaController.php app/Services/Meetings/MeetingRecordingService.php app/Services/Meetings/MeetingUploadService.php app/Http/Controllers/Meetings/MeetingUploadController.php routes/meetings.php tests/Feature/Meetings
git commit -m "feat(meetings): enforce the monthly allowance at recording/upload start; quota endpoint"
```

---

### Task 5: Transcription gate — silent, too long, auto, or pending

**Files:**
- Create: `app/Services/Meetings/MeetingTranscriptionGate.php`
- Modify: `app/Services/Meetings/AudioNormalizer.php`, `tests/Support/FakeAudioNormalizer.php`, `app/Jobs/Meetings/FinalizeMeetingJob.php`
- Test: `tests/Feature/Meetings/MeetingTranscriptionGateTest.php`, additions to `tests/Feature/Meetings/AudioNormalizerTest.php` and `tests/Feature/Meetings/FinalizeUploadTest.php`

**Interfaces:**
- Consumes: `MeetingQuotaService::charge` (Task 3), `MeetingSetting`, `Meeting::STATUS_PENDING`, `TranscribeMeetingJob`.
- Produces: `AudioNormalizer::maxVolumeDb(string $path): ?float` (null when unmeasurable); `FakeAudioNormalizer::$maxVolumeDb` (default −10.0); `MeetingTranscriptionGate::route(Meeting $meeting, bool $silent): void` — requires `billable_minutes` and `duration_ms` already stored; outcomes: silent → `ready` (no transcript); `> hard_max_minutes` → `failed` with message "Longer than 4 hours. Split it and upload the parts separately."; auto (≤ `auto_transcribe_max_minutes` and ≤ `per_meeting_max_minutes` and charge succeeds) → stays `processing`, stage `transcribing`, `TranscribeMeetingJob` dispatched; otherwise `pending` (stage `awaiting_confirmation`, `audio_purge_after = today + pending_purge_days`). `FinalizeMeetingJob` now stores `billable_minutes` and calls the gate instead of dispatching Transcribe directly.

- [ ] **Step 1: Failing tests**

`MeetingTranscriptionGateTest`:

```php
<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Services\Meetings\MeetingTranscriptionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingTranscriptionGateTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function meeting(int $minutes, ?int $organizerId = null): Meeting
    {
        return Meeting::create([
            'organizer_id' => $organizerId ?? $this->recorder()->id, 'title' => 'T', 'status' => 'processing', 'stage' => 'transcribing',
            'started_at' => now(), 'duration_ms' => $minutes * 60000, 'billable_minutes' => $minutes, 'audio_s3_key' => 'meetings/1/audio.m4a',
        ]);
    }

    private function route(Meeting $m, bool $silent = false): Meeting
    {
        app(MeetingTranscriptionGate::class)->route($m, $silent);

        return $m->fresh();
    }

    public function test_a_short_meeting_within_quota_is_charged_and_transcribed_automatically(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(45));

        $this->assertSame('processing', $m->status);
        $this->assertSame('transcribing', $m->stage);
        $this->assertSame(45, $m->charged_minutes);
        Queue::assertPushed(TranscribeMeetingJob::class, fn ($j) => $j->meetingId === $m->id);
    }

    public function test_a_meeting_over_the_auto_limit_waits_for_confirmation(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(90));

        $this->assertSame('pending', $m->status);
        $this->assertSame('awaiting_confirmation', $m->stage);
        $this->assertSame(0, $m->charged_minutes);
        $this->assertSame(now()->addDays(14)->toDateString(), $m->audio_purge_after->toDateString());
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_a_short_meeting_waits_when_the_users_quota_is_short(): void
    {
        Queue::fake();
        MeetingSetting::current()->update(['user_monthly_minutes' => 30]);

        $this->assertSame('pending', $this->route($this->meeting(45))->status);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_a_silent_recording_is_never_transcribed(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(10), true);

        $this->assertSame('ready', $m->status);
        $this->assertNull($m->stage);
        $this->assertSame(0, $m->charged_minutes);
        $this->assertNotNull($m->audio_purge_after);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_audio_over_the_transcribe_limit_fails_with_a_clear_message(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(241));

        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('4 hours', $m->error_message);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }
}
```

Append to `AudioNormalizerTest` (real ffmpeg; skipped when absent):

```php
    public function test_max_volume_separates_silence_from_a_tone(): void
    {
        $silent = $this->make('silent.wav', ['-f', 'lavfi', '-i', 'anullsrc=r=16000:cl=mono', '-t', '2', '-c:a', 'pcm_s16le']);
        $tone = $this->tone('tone.wav', 'pcm_s16le');

        $this->assertLessThan(-50, $this->n->maxVolumeDb($silent));
        $this->assertGreaterThan(-30, $this->n->maxVolumeDb($tone));
        $this->assertNull($this->n->maxVolumeDb("{$this->dir}/missing.wav"));
    }
```

Append to `FinalizeUploadTest`:

```php
    public function test_a_silent_upload_is_marked_ready_without_transcription(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);
        $this->fake->maxVolumeDb = -80.0;

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('ready', $m->status);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_a_long_upload_waits_for_confirmation_and_stores_billable_minutes(): void
    {
        $m = $this->processingUpload([0 => [str_repeat('A', 90)]]);      // the fake reports 1 s per byte → 90 s; stretch it:
        $this->fake->durationScale = 60;                                // 1 byte = 1 minute → 90 minutes

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('pending', $m->status);
        $this->assertSame(90, $m->billable_minutes);
    }
```

and extend `FakeAudioNormalizer` with `public int $durationScale = 1000;` (milliseconds per byte; `normalize()` returns `strlen($content) * $this->durationScale`), `public ?float $maxVolumeDb = -10.0;` and `public function maxVolumeDb(string $path): ?float { return $this->maxVolumeDb; }`. (The existing `FinalizeUploadTest` assertions on durations keep passing because the default scale stays 1000.)

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingTranscriptionGateTest.php tests/Feature/Meetings/AudioNormalizerTest.php tests/Feature/Meetings/FinalizeUploadTest.php` → new tests FAIL.

- [ ] **Step 3: Implement**

`AudioNormalizer::maxVolumeDb` (add after `creationTime`):

```php
    /** Loudest sample in dB (e.g. -3.2); null when it cannot be measured. Silence is well below -50. */
    public function maxVolumeDb(string $path): ?float
    {
        try {
            $p = new Process([$this->ffmpeg, '-nostdin', '-v', 'info', '-i', $path, '-af', 'volumedetect', '-vn', '-f', 'null', '-']);
            $p->setTimeout($this->timeout);
            $p->run();

            return preg_match('/max_volume:\s*(-?[\d.]+|-inf)\s*dB/', $p->getErrorOutput(), $m)
                ? ($m[1] === '-inf' ? -120.0 : (float) $m[1])
                : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
```

`MeetingTranscriptionGate`:

```php
<?php

namespace App\Services\Meetings;

use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use Illuminate\Support\Facades\Log;

/** Decides, once the audio is final, whether transcription starts now, waits for a person, or is skipped. */
class MeetingTranscriptionGate
{
    public function __construct(private MeetingQuotaService $quota) {}

    public function route(Meeting $meeting, bool $silent): void
    {
        $s = MeetingSetting::current();
        $minutes = max(1, (int) $meeting->billable_minutes);

        if ($silent) {
            Log::info("Meeting {$meeting->id}: recording treated as silent, not transcribed ({$minutes} min).");
            $meeting->update(['status' => Meeting::STATUS_READY, 'stage' => null, 'audio_purge_after' => Meeting::unapprovedPurgeDate()]);

            return;
        }

        if ($minutes > config('meetings.hard_max_minutes')) {
            $meeting->update([
                'status' => Meeting::STATUS_FAILED, 'stage' => null,
                'error_message' => 'Longer than 4 hours. Split it and upload the parts separately.',
                'audio_purge_after' => Meeting::unapprovedPurgeDate(),
            ]);

            return;
        }

        if ($minutes <= $s->auto_transcribe_max_minutes && $minutes <= $s->per_meeting_max_minutes) {
            try {
                $this->quota->charge($meeting);
                $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'transcribing']);
                TranscribeMeetingJob::dispatch($meeting->id);

                return;
            } catch (MeetingQuotaException $e) {
                // not enough quota for an automatic start: fall through and ask a person
            }
        }

        $meeting->update([
            'status' => Meeting::STATUS_PENDING,
            'stage' => 'awaiting_confirmation',
            'audio_purge_after' => now()->addDays($s->pending_purge_days)->toDateString(),
        ]);
    }
}
```

`FinalizeMeetingJob::handle` — replace the block from `$update = [...]` to the `MeetingStatusChanged::safely(...)` line with:

```php
            $update = ['audio_s3_key' => $key, 'audio_format' => $format, 'stage' => 'transcribing'];
            if ($durationMs !== null) {
                $update['duration_ms'] = $durationMs;
            }
            if ($uploadFiles !== null) {
                $update['upload_files'] = $uploadFiles;
            }
            $update['billable_minutes'] = max(1, (int) ceil(($durationMs ?? (int) $meeting->duration_ms) / 60000));
            $meeting->update($update);

            // Silence is only measurable on the converted file; a raw-WebM fallback is never judged silent.
            $db = $format === 'm4a' ? $normalizer->maxVolumeDb($finalPath) : null;
            $silent = $db !== null && $db < config('meetings.silence_max_volume_db');
            if ($db !== null) {
                Log::info("Meeting {$meeting->id}: max volume {$db} dB".($silent ? ' (silent)' : ''));
            }
            app(MeetingTranscriptionGate::class)->route($meeting->fresh(), $silent);
            MeetingStatusChanged::safely($meeting->fresh());
```

(and add `use App\Services\Meetings\MeetingTranscriptionGate;`; the unused `TranscribeMeetingJob::dispatch` line is removed.)

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS. (Existing finalise tests stay green: their organizers have default quota and ≤ 1-minute audio, so the gate auto-transcribes.)

- [ ] **Step 5: Commit**

```bash
git add app/Services/Meetings/MeetingTranscriptionGate.php app/Services/Meetings/AudioNormalizer.php app/Jobs/Meetings/FinalizeMeetingJob.php tests/Support/FakeAudioNormalizer.php tests/Feature/Meetings
git commit -m "feat(meetings): transcription gate — auto under 60 min, confirm above, skip silent and over-4h audio"
```

---

### Task 6: Confirm endpoint, quota-checked retry, failure release, pending purge

**Files:**
- Modify: `app/Http/Controllers/Meetings/MeetingController.php` (`retry`, new `transcribe`, `show` props), `routes/meetings.php`, `app/Jobs/Meetings/TranscribeMeetingJob.php` (`markFailed`), `app/Console/Commands/PurgeMeetingAudio.php`
- Test: `tests/Feature/Meetings/MeetingConfirmTest.php`

**Interfaces:**
- Consumes: `MeetingQuotaService::charge/check/release/overrides`, `Meeting::STATUS_PENDING`, `GenerateMinutesJob`, `TranscribeMeetingJob`.
- Produces: `POST /meetings/{meeting}/transcribe` (`meetings.transcribe`, organizer or Administrator): pending → charge → `processing`/`transcribing`, purge date cleared, job dispatched; refused with 409 + reason when quota/per-meeting max is exceeded (budget managers may exceed). `retry()` re-runs only the missing stage: if a transcript exists it regenerates minutes (no charge), otherwise it charges (quota-checked) and re-transcribes. Show props `billable_minutes`, `estimated_cost_php`, `can_confirm` (bool), `quota_note` (?string), `audio_purge_after`.

- [ ] **Step 1: Failing tests**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\GenerateMinutesJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingConfirmTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function pending(\App\Models\User $u, int $minutes = 90): Meeting
    {
        return Meeting::create([
            'organizer_id' => $u->id, 'title' => 'Long', 'status' => 'pending', 'stage' => 'awaiting_confirmation',
            'started_at' => now(), 'duration_ms' => $minutes * 60000, 'billable_minutes' => $minutes,
            'audio_s3_key' => 'meetings/1/audio.m4a', 'audio_purge_after' => now()->addDays(14)->toDateString(),
        ]);
    }

    public function test_confirming_charges_the_minutes_and_starts_transcription(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $m = $this->pending($u);

        $this->actingAs($u)->post(route('meetings.transcribe', $m->id))->assertRedirect();

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertSame('transcribing', $m->stage);
        $this->assertSame(90, $m->charged_minutes);
        $this->assertNull($m->audio_purge_after);
        Queue::assertPushed(TranscribeMeetingJob::class);
    }

    public function test_a_user_over_quota_is_refused_but_a_budget_manager_may_confirm(): void
    {
        Queue::fake();
        MeetingSetting::current()->update(['user_monthly_minutes' => 60]);
        $u = $this->recorder();
        $m = $this->pending($u);
        $this->actingAs($u)->post(route('meetings.transcribe', $m->id))->assertStatus(409);
        $this->assertSame('pending', $m->fresh()->status);
        Queue::assertNotPushed(TranscribeMeetingJob::class);

        $admin = $this->budgetAdmin();
        $m2 = $this->pending($admin, 200);                         // also over the 180-min per-meeting max
        $this->actingAs($admin)->post(route('meetings.transcribe', $m2->id))->assertRedirect();
        $this->assertSame('processing', $m2->fresh()->status);
    }

    public function test_only_pending_meetings_owned_by_the_user_can_be_confirmed(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $ready = Meeting::create(['organizer_id' => $u->id, 'title' => 'R', 'status' => 'ready', 'started_at' => now(), 'billable_minutes' => 5, 'audio_s3_key' => 'k']);
        $this->actingAs($u)->post(route('meetings.transcribe', $ready->id))->assertStatus(409);
        $this->actingAs($this->recorder())->post(route('meetings.transcribe', $this->pending($u)->id))->assertForbidden();
    }

    public function test_show_tells_the_page_what_confirming_would_cost_and_whether_it_is_allowed(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 60]);
        $u = $this->recorder();
        $m = $this->pending($u, 90);
        $m->participants()->create(['user_id' => $u->id]);

        $this->actingAs($u)->get(route('meetings.show', $m->id))->assertInertia(fn ($p) => $p
            ->where('meeting.billable_minutes', 90)
            ->where('meeting.estimated_cost_php', (int) round(90 * 0.024 * 58))
            ->where('meeting.can_confirm', false)
            ->whereType('meeting.quota_note', 'string'));
    }

    public function test_retry_regenerates_minutes_without_charging_when_a_transcript_exists(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'F', 'status' => 'failed', 'started_at' => now(), 'billable_minutes' => 30,
            'charged_minutes' => 30, 'transcribe_started_at' => now(), 'audio_s3_key' => 'k']);
        $m->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'hello', 'confidence' => 0.9]);

        $this->actingAs($u)->post(route('meetings.retry', $m->id))->assertRedirect();

        Queue::assertPushed(GenerateMinutesJob::class);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
        $this->assertSame(30, $m->fresh()->charged_minutes);
    }

    public function test_retry_without_a_transcript_is_quota_checked_and_charged(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $mk = fn () => Meeting::create(['organizer_id' => $u->id, 'title' => 'F', 'status' => 'failed', 'started_at' => now(), 'billable_minutes' => 50, 'audio_s3_key' => 'k']);

        $ok = $mk();
        $this->actingAs($u)->post(route('meetings.retry', $ok->id))->assertRedirect();
        $this->assertSame(50, $ok->fresh()->charged_minutes);
        Queue::assertPushed(TranscribeMeetingJob::class);

        MeetingSetting::current()->update(['user_monthly_minutes' => 60]);   // 50 already used
        $blocked = $mk();
        $this->actingAs($u)->post(route('meetings.retry', $blocked->id))->assertStatus(409);
        $this->assertSame('failed', $blocked->fresh()->status);
    }

    public function test_a_failed_transcription_gives_its_minutes_back(): void
    {
        $u = $this->recorder();
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'P', 'status' => 'processing', 'stage' => 'transcribing', 'started_at' => now(),
            'billable_minutes' => 40, 'charged_minutes' => 40, 'transcribe_started_at' => now(), 'audio_s3_key' => 'k']);

        (new TranscribeMeetingJob($m->id))->failed(new \RuntimeException('aws down'));

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertSame(0, $m->charged_minutes);
    }

    public function test_unconfirmed_audio_is_deleted_when_its_purge_date_passes(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('meetings/9/audio.m4a', 'x');
        $m = Meeting::create(['organizer_id' => $this->recorder()->id, 'title' => 'Old', 'status' => 'pending', 'stage' => 'awaiting_confirmation',
            'started_at' => now()->subDays(20), 'billable_minutes' => 90, 'audio_s3_key' => 'meetings/9/audio.m4a', 'audio_purge_after' => now()->subDay()->toDateString()]);

        $this->artisan('meetings:purge-audio')->assertSuccessful();

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertNull($m->audio_s3_key);
        $this->assertStringContainsString('Not transcribed in time', $m->error_message);
        Storage::disk('s3')->assertMissing('meetings/9/audio.m4a');
        $this->actingAs(User::find($m->organizer_id))->post(route('meetings.transcribe', $m->id))->assertStatus(409);
    }
}
```

(add `use App\Models\User;` at the top of the file.)

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingConfirmTest.php` → FAIL (route not defined).

- [ ] **Step 3: Implement**

`routes/meetings.php` — inside the `{meeting}` group add `Route::post('/transcribe', [MeetingController::class, 'transcribe'])->name('transcribe');`

`MeetingController` — add `use App\Services\Meetings\MeetingQuotaException; use App\Services\Meetings\MeetingQuotaService; use App\Jobs\Meetings\GenerateMinutesJob; use App\Jobs\Meetings\TranscribeMeetingJob; use App\Events\Meetings\MeetingStatusChanged;` (skip any that exist) and:

```php
    public function transcribe(Request $request, Meeting $meeting, MeetingQuotaService $quota)
    {
        $this->authorize('manage', $meeting);
        abort_unless($meeting->status === Meeting::STATUS_PENDING && $meeting->audio_s3_key, 409, 'This meeting is not waiting for confirmation.');

        try {
            $quota->charge($meeting, $quota->overrides($request->user()));
        } catch (MeetingQuotaException $e) {
            abort(409, $e->getMessage());
        }

        $meeting->update([
            'status' => Meeting::STATUS_PROCESSING, 'stage' => 'transcribing', 'audio_purge_after' => null,
            'error_message' => null, 'transcribe_job_name' => null,
        ]);
        TranscribeMeetingJob::dispatch($meeting->id);
        MeetingStatusChanged::safely($meeting->fresh());

        return back()->with('success', 'Transcription started.');
    }
```

`retry()` — replace the `if ($meeting->audio_s3_key) { ... }` branch with:

```php
        if ($meeting->audio_s3_key && $meeting->segments()->exists()) {
            // The transcript was already paid for: only the minutes draft is missing.
            $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'minutes', 'error_message' => null]);
            GenerateMinutesJob::dispatch($meeting->id);
        } elseif ($meeting->audio_s3_key) {
            $quota = app(MeetingQuotaService::class);
            try {
                $quota->charge($meeting, $quota->overrides($request->user()));
            } catch (MeetingQuotaException $e) {
                abort(409, $e->getMessage());
            }
            $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'transcribing', 'error_message' => null, 'transcribe_job_name' => null]);
            TranscribeMeetingJob::dispatch($meeting->id);
        } elseif ...   // keep the existing chunks()->exists() and abort branches unchanged
```

(`retry()` keeps its earlier guards, including the incomplete-upload abort. Remove the old fully-qualified `\App\Jobs\Meetings\...` references that the new imports replace.)

`show()` — add to the `meeting` array:

```php
                'billable_minutes' => $meeting->billable_minutes,
                'estimated_cost_php' => (int) round(max(0, (int) $meeting->billable_minutes) * config('meetings.usd_per_minute') * config('meetings.php_per_usd')),
                'can_confirm' => $this->canConfirm($request->user(), $meeting, $note),
                'quota_note' => $note,
```

with a private helper

```php
    private function canConfirm(User $user, Meeting $meeting, ?string &$note): bool
    {
        $note = null;
        if ($meeting->status !== Meeting::STATUS_PENDING || ! $user->can('manage', $meeting)) {
            return false;
        }
        $quota = app(MeetingQuotaService::class);
        try {
            $quota->check($meeting, $quota->overrides($user));

            return true;
        } catch (MeetingQuotaException $e) {
            $note = $e->getMessage();

            return false;
        }
    }
```

`TranscribeMeetingJob::markFailed` — first line of the method: `app(\App\Services\Meetings\MeetingQuotaService::class)->release($meeting);` (a failed Transcribe job is not billed).

`PurgeMeetingAudio` — in `each()`, replace `$m->update(['audio_s3_key' => null, 'audio_purge_after' => null]);` with:

```php
                    $update = ['audio_s3_key' => null, 'audio_purge_after' => null];
                    if ($m->status === Meeting::STATUS_PENDING) {
                        $update += ['status' => Meeting::STATUS_FAILED, 'stage' => null, 'error_message' => 'Not transcribed in time; the audio was deleted.'];
                    }
                    $m->update($update);
```

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Meetings/MeetingController.php routes/meetings.php app/Jobs/Meetings/TranscribeMeetingJob.php app/Console/Commands/PurgeMeetingAudio.php tests/Feature/Meetings/MeetingConfirmTest.php
git commit -m "feat(meetings): confirm-to-transcribe endpoint, quota-checked retry, charge release on failure, pending purge"
```

---

### Task 7: Usage page backend and budget settings

**Files:**
- Create: `app/Http/Controllers/Meetings/MeetingUsageController.php`
- Modify: `routes/meetings.php`
- Test: `tests/Feature/Meetings/MeetingUsageHttpTest.php`

**Interfaces:**
- Consumes: `MeetingQuotaService::usedInMonth`, `MeetingSetting`, `CreatesMeetingUsers`, middleware alias `permission` (pipe = ANY).
- Produces: `GET /meetings/usage` (`meetings.usage`, middleware `permission:meetings.usage.view|meetings.settings.manage`) → Inertia `Meetings/Usage` with props `period` (`YYYY-MM`), `periods` (the 6 most recent months, newest first), `cap`, `used`, `percent`, `rows` (`[{user_id,name,minutes,meetings,cost_php}]`, minutes desc), `history` (`[{period,minutes}]`, 6 months oldest→newest), `settings` (array or null unless the viewer can manage), `can_manage`, `rates` (`{usd_per_minute,php_per_usd}`); `PATCH /meetings/settings` (`meetings.settings.update`, middleware `permission:meetings.settings.manage`) with validated ranges.

- [ ] **Step 1: Failing tests**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingUsageHttpTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function charge(User $u, int $minutes, string $when): void
    {
        Meeting::create(['organizer_id' => $u->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now(),
            'billable_minutes' => $minutes, 'charged_minutes' => $minutes, 'transcribe_started_at' => Carbon::parse($when, 'Asia/Manila')]);
    }

    public function test_only_users_with_a_usage_or_settings_permission_can_open_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('meetings.usage'))->assertForbidden();
        $this->actingAs($this->recorder())->get(route('meetings.usage'))->assertForbidden();
        $this->actingAs($this->userWithPermissions(['meetings.usage.view']))->get(route('meetings.usage'))->assertOk();
    }

    public function test_page_lists_usage_per_user_and_month_with_cost_estimates(): void
    {
        MeetingSetting::current()->update(['campus_monthly_minutes' => 1000]);
        $a = $this->recorder(['name' => 'Ana Reyes']);
        $b = $this->recorder(['name' => 'Ben Cruz']);
        $this->charge($a, 100, now()->startOfMonth()->addDay()->toDateTimeString());
        $this->charge($a, 50, now()->startOfMonth()->addDays(2)->toDateTimeString());
        $this->charge($b, 30, now()->startOfMonth()->addDays(3)->toDateTimeString());
        $this->charge($b, 999, now()->subMonthNoOverflow()->startOfMonth()->addDay()->toDateTimeString());

        $viewer = $this->userWithPermissions(['meetings.usage.view']);
        $this->actingAs($viewer)->get(route('meetings.usage'))->assertInertia(fn ($p) => $p
            ->component('Meetings/Usage')
            ->where('used', 180)->where('cap', 1000)->where('percent', 18)
            ->where('rows.0.name', 'Ana Reyes')->where('rows.0.minutes', 150)->where('rows.0.meetings', 2)
            ->where('rows.0.cost_php', (int) round(150 * 0.024 * 58))
            ->where('rows.1.minutes', 30)
            ->where('can_manage', false)->where('settings', null)
            ->has('history', 6)->where('history.5.minutes', 180)->where('history.4.minutes', 999));
    }

    public function test_budget_managers_see_and_can_save_settings(): void
    {
        $admin = $this->budgetAdmin();
        $this->actingAs($admin)->get(route('meetings.usage'))->assertInertia(fn ($p) => $p->where('can_manage', true)->where('settings.campus_monthly_minutes', 3000));

        $this->actingAs($admin)->patch(route('meetings.settings.update'), [
            'campus_monthly_minutes' => 5000, 'user_monthly_minutes' => 800, 'per_meeting_max_minutes' => 120,
            'auto_transcribe_max_minutes' => 45, 'pending_purge_days' => 7, 'idle_minutes' => 10,
        ])->assertRedirect();

        $s = MeetingSetting::current();
        $this->assertSame([5000, 800, 120, 45, 7, 10], [$s->campus_monthly_minutes, $s->user_monthly_minutes, $s->per_meeting_max_minutes, $s->auto_transcribe_max_minutes, $s->pending_purge_days, $s->idle_minutes]);
    }

    public function test_settings_are_validated_and_protected(): void
    {
        $ok = ['campus_monthly_minutes' => 3000, 'user_monthly_minutes' => 600, 'per_meeting_max_minutes' => 180, 'auto_transcribe_max_minutes' => 60, 'pending_purge_days' => 14, 'idle_minutes' => 15];
        $viewer = $this->userWithPermissions(['meetings.usage.view']);
        $this->actingAs($viewer)->patch(route('meetings.settings.update'), $ok)->assertForbidden();

        $admin = $this->budgetAdmin();
        $this->actingAs($admin)->patch(route('meetings.settings.update'), array_merge($ok, ['per_meeting_max_minutes' => 300]))->assertSessionHasErrors('per_meeting_max_minutes');
        $this->actingAs($admin)->patch(route('meetings.settings.update'), array_merge($ok, ['auto_transcribe_max_minutes' => 200]))->assertSessionHasErrors('auto_transcribe_max_minutes');
        $this->actingAs($admin)->patch(route('meetings.settings.update'), array_merge($ok, ['campus_monthly_minutes' => 5]))->assertSessionHasErrors('campus_monthly_minutes');
        $this->assertSame(3000, MeetingSetting::current()->campus_monthly_minutes);
    }
}
```

- [ ] **Step 2: Run** → FAIL (route not defined).

- [ ] **Step 3: Implement**

`routes/meetings.php`: `use App\Http\Controllers\Meetings\MeetingUsageController;` and, with the other literal routes (before the `{meeting}` group):

```php
    Route::get('/usage', [MeetingUsageController::class, 'index'])->middleware('permission:meetings.usage.view|meetings.settings.manage')->name('usage');
    Route::patch('/settings', [MeetingUsageController::class, 'update'])->middleware('permission:meetings.settings.manage')->name('settings.update');
```

`MeetingUsageController`:

```php
<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\User;
use App\Services\Meetings\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MeetingUsageController extends Controller
{
    public function index(Request $request, MeetingQuotaService $quota)
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? Carbon::createFromFormat('Y-m-d', $request->query('month').'-01') : now();
        $month = $month->startOfMonth();
        $s = MeetingSetting::current();
        $used = $quota->usedInMonth(null, $month);
        $rate = config('meetings.usd_per_minute') * config('meetings.php_per_usd');

        $rows = Meeting::where('charged_minutes', '>', 0)
            ->whereBetween('transcribe_started_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->selectRaw('organizer_id, SUM(charged_minutes) as minutes, COUNT(*) as meetings')
            ->groupBy('organizer_id')->orderByDesc('minutes')->get();
        $names = User::whereIn('id', $rows->pluck('organizer_id'))->pluck('name', 'id');

        $history = collect(range(5, 0))->map(fn ($back) => [
            'period' => now()->startOfMonth()->subMonthsNoOverflow($back)->format('Y-m'),
            'minutes' => $quota->usedInMonth(null, now()->startOfMonth()->subMonthsNoOverflow($back)),
        ])->values();

        $canManage = $request->user()->hasPermission('meetings.settings.manage');

        return Inertia::render('Meetings/Usage', [
            'period' => $month->format('Y-m'),
            'periods' => $history->pluck('period')->reverse()->values(),
            'cap' => $s->campus_monthly_minutes,
            'used' => $used,
            'percent' => $s->campus_monthly_minutes > 0 ? (int) round($used * 100 / $s->campus_monthly_minutes) : 0,
            'rows' => $rows->map(fn ($r) => [
                'user_id' => $r->organizer_id,
                'name' => $names[$r->organizer_id] ?? 'Unknown',
                'minutes' => (int) $r->minutes,
                'meetings' => (int) $r->meetings,
                'cost_php' => (int) round($r->minutes * $rate),
            ])->values(),
            'history' => $history,
            'can_manage' => $canManage,
            'settings' => $canManage ? $s->only(['campus_monthly_minutes', 'user_monthly_minutes', 'per_meeting_max_minutes', 'auto_transcribe_max_minutes', 'pending_purge_days', 'idle_minutes']) : null,
            'rates' => ['usd_per_minute' => config('meetings.usd_per_minute'), 'php_per_usd' => config('meetings.php_per_usd')],
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'campus_monthly_minutes' => 'required|integer|min:60|max:100000',
            'user_monthly_minutes' => 'required|integer|min:10|max:10000',
            'per_meeting_max_minutes' => 'required|integer|min:10|max:'.config('meetings.hard_max_minutes'),
            'auto_transcribe_max_minutes' => 'required|integer|min:5|lte:per_meeting_max_minutes',
            'pending_purge_days' => 'required|integer|min:1|max:60',
            'idle_minutes' => 'required|integer|min:5|max:120',
        ]);

        MeetingSetting::current()->update($data);

        return back()->with('success', 'Meeting limits saved.');
    }
}
```

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Meetings/MeetingUsageController.php routes/meetings.php tests/Feature/Meetings/MeetingUsageHttpTest.php
git commit -m "feat(meetings): usage page data and budget settings endpoints"
```

---

### Task 8: UI — Usage page, nav link, pending card, quota hints, status badge

**Files:**
- Create: `resources/js/Pages/Meetings/Usage.vue`
- Modify: `resources/js/Layouts/navigation.js`, `resources/js/Pages/Meetings/Show.vue`, `resources/js/Pages/Meetings/Index.vue`, `resources/js/Components/Meetings/MeetingStartModal.vue`, `resources/js/Components/Meetings/MeetingUploadModal.vue`

**Interfaces:**
- Consumes: routes `meetings.usage`, `meetings.settings.update`, `meetings.transcribe`, `meetings.quota`; props from Tasks 6–7.
- Produces: nothing consumed later (UI leaf).

- [ ] **Step 1: `Usage.vue`**

```vue
<script setup>
import { computed } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  period: String, periods: Array, cap: Number, used: Number, percent: Number,
  rows: Array, history: Array, settings: Object, can_manage: Boolean, rates: Object,
})

const peso = (n) => `₱${Number(n).toLocaleString('en-PH', { maximumFractionDigits: 0 })}`
const num = (n) => Number(n).toLocaleString('en-PH')
const monthLabel = (p) => new Date(`${p}-01T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' })
const barClass = computed(() => (props.percent >= 100 ? 'bg-red-500' : props.percent >= 80 ? 'bg-amber-500' : 'bg-indigo-600'))
const maxHistory = computed(() => Math.max(1, props.cap, ...props.history.map((h) => h.minutes)))
const totalCost = computed(() => Math.round(props.used * props.rates.usd_per_minute * props.rates.php_per_usd))

const form = useForm({ ...(props.settings || {}) })
const save = () => form.patch(route('meetings.settings.update'), { preserveScroll: true })
const goMonth = (e) => router.get(route('meetings.usage'), { month: e.target.value }, { preserveState: true })

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const label = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
const FIELDS = [
  ['campus_monthly_minutes', 'Campus budget per month (minutes)'],
  ['user_monthly_minutes', 'Per user per month (minutes)'],
  ['per_meeting_max_minutes', 'Per meeting maximum (minutes, up to 240)'],
  ['auto_transcribe_max_minutes', 'Transcribe automatically up to (minutes)'],
  ['pending_purge_days', 'Delete unconfirmed audio after (days)'],
  ['idle_minutes', 'Ask “Still recording?” after silence (minutes)'],
]
</script>

<template>
  <Head title="Meeting usage" />
  <AdminLayout title="Meeting usage">
    <div class="mx-auto max-w-5xl space-y-5">
      <Link :href="route('meetings.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeftIcon class="h-4 w-4" /> All meetings</Link>

      <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-[#0b1f4d]">Usage &amp; limits</h1>
          <p class="mt-1 text-sm text-slate-500">Transcription minutes charged to the campus budget. Costs are estimates (AWS Transcribe ≈ ${{ rates.usd_per_minute }}/min at ₱{{ rates.php_per_usd }}/$).</p>
        </div>
        <select :value="period" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" aria-label="Month" @change="goMonth">
          <option v-for="p in periods" :key="p" :value="p">{{ monthLabel(p) }}</option>
        </select>
      </header>

      <section class="rounded-2xl border border-slate-200 bg-white p-5">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
          <p class="text-sm font-medium text-slate-700">{{ monthLabel(period) }}</p>
          <p class="text-sm text-slate-600"><span class="text-lg font-semibold text-[#0b1f4d]">{{ num(used) }}</span> of {{ num(cap) }} minutes · {{ percent }}% · ≈ {{ peso(totalCost) }}</p>
        </div>
        <div class="mt-3 h-2.5 rounded-full bg-slate-100"><div class="h-2.5 rounded-full transition-all" :class="barClass" :style="{ width: Math.min(100, percent) + '%' }" /></div>
      </section>

      <section class="rounded-2xl border border-slate-200 bg-white">
        <h2 class="border-b border-slate-100 px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">By organizer</h2>
        <p v-if="!rows.length" class="px-5 py-8 text-center text-sm text-slate-500">No transcription in this month yet.</p>
        <table v-else class="w-full text-sm">
          <thead><tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500"><th class="px-5 py-2">Name</th><th class="px-3 py-2 text-right">Meetings</th><th class="px-3 py-2 text-right">Minutes</th><th class="px-5 py-2 text-right">Est. cost</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in rows" :key="r.user_id"><td class="px-5 py-2.5 text-slate-800">{{ r.name }}</td><td class="px-3 py-2.5 text-right text-slate-600">{{ r.meetings }}</td><td class="px-3 py-2.5 text-right text-slate-800">{{ num(r.minutes) }}</td><td class="px-5 py-2.5 text-right text-slate-600">{{ peso(r.cost_php) }}</td></tr>
          </tbody>
        </table>
      </section>

      <section class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Last 6 months</h2>
        <ul class="mt-3 space-y-2">
          <li v-for="h in history" :key="h.period" class="flex items-center gap-3 text-sm">
            <span class="w-32 shrink-0 text-slate-600">{{ monthLabel(h.period) }}</span>
            <div class="h-2 flex-1 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-indigo-500" :style="{ width: (h.minutes / maxHistory) * 100 + '%' }" /></div>
            <span class="w-20 shrink-0 text-right text-slate-700">{{ num(h.minutes) }} min</span>
          </li>
        </ul>
      </section>

      <form v-if="can_manage" class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5" @submit.prevent="save">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Limits</h2>
        <div class="grid gap-4 sm:grid-cols-2">
          <div v-for="[key, text] in FIELDS" :key="key">
            <label :class="label">{{ text }}</label>
            <input v-model.number="form[key]" type="number" min="1" :class="input" />
            <p v-if="form.errors[key]" class="mt-1 text-xs text-red-700">{{ form.errors[key] }}</p>
          </div>
        </div>
        <p class="text-xs text-slate-500">Administrators and budget managers are not blocked by the user and campus limits, but their minutes still count.</p>
        <div class="flex justify-end"><button type="submit" :disabled="form.processing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">Save limits</button></div>
      </form>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Navigation** — in `resources/js/Layouts/navigation.js`, add `ChartBarIcon` to the existing `@heroicons/vue/24/outline` import list if it is not already imported (`grep -n "ChartBarIcon" resources/js/Layouts/navigation.js`), and add directly after the Meetings link object (inside the Tools section):

```js
  {
    label: "Meeting usage",
    routeName: "meetings.usage",
    href: route("meetings.usage"),
    icon: ChartBarIcon,
    permissions: ["meetings.usage.view", "meetings.settings.manage"],
  },
```

- [ ] **Step 3: Index / Show status** — in `Index.vue` add to `STATUS`: `pending: { label: 'Awaiting confirmation', cls: 'bg-sky-50 text-sky-700' },`. In `Show.vue`:
  - add `const transcribe = () => router.post(route('meetings.transcribe', props.meeting.id), {}, { preserveScroll: true })` and `const fmtDay = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })`;
  - after the `meeting.status === 'failed'` banner block add:

```vue
      <div v-else-if="meeting.status === 'pending'" class="rounded-xl border border-sky-200 bg-sky-50 px-4 py-4 text-sm text-sky-900">
        <p class="font-semibold">Transcription needs your confirmation</p>
        <p class="mt-1">This recording is about {{ fmtDur(meeting.duration_ms || 0) }}. Transcribing it uses about {{ meeting.billable_minutes }} of the campus's monthly minutes (≈ ₱{{ meeting.estimated_cost_php }}).
          <template v-if="meeting.audio_purge_after">If you do nothing, the audio is deleted on {{ fmtDay(meeting.audio_purge_after) }}.</template></p>
        <p v-if="meeting.quota_note" class="mt-1 text-amber-800">{{ meeting.quota_note }}</p>
        <button v-if="meeting.can_confirm" type="button" class="mt-3 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="transcribe">Transcribe now</button>
      </div>
```

  - in `STAGE_TEXT` nothing changes (pending is its own status). In `MeetingTranscriptPanel.vue` line 66-68 area, the "failed" retry text is unchanged; for pending the empty transcript shows the existing generic message — add `<p v-else-if="meeting.status === 'pending'" class="text-sm text-slate-500">The transcript will appear after you confirm transcription.</p>` before the final `v-else`.

- [ ] **Step 4: Quota hints in the modals** — in both `MeetingStartModal.vue` and `MeetingUploadModal.vue`:
  - script: `const quota = ref(null)`; inside the existing `watch(() => props.show, (v) => { if (v) { ... } })` call `axios.get(route('meetings.quota')).then(({ data }) => { quota.value = data }).catch(() => {})` (import `axios` — already imported in both);
  - `const noQuota = computed(() => quota.value && quota.value.allowed_minutes <= 0)` (import `computed` if needed);
  - template: directly above the footer buttons add

```vue
      <p v-if="quota" class="text-xs" :class="noQuota ? 'text-red-700' : 'text-slate-500'">
        <template v-if="noQuota">The monthly transcription allowance is used up. Ask an administrator for more minutes.</template>
        <template v-else>You can use up to {{ quota.allowed_minutes }} minutes for this meeting ({{ quota.remaining.user }} left for you this month, {{ quota.remaining.campus }} left for the campus).</template>
      </p>
```

  - disable the submit button additionally with `|| noQuota` (`:disabled="!canSubmit || noQuota"` in the upload modal; `:disabled="!title.trim() || !consent || busy || noQuota"` in the start modal).

- [ ] **Step 5: Verify** — `npm run test:js` (all PASS), `npx vite build` (success), `ARTISAN_TEST tests/Feature/Meetings` (all PASS). Manual browser check is the owner's (state this in the final report; do not claim it was done).

- [ ] **Step 6: Commit**

```bash
git add resources/js/Pages/Meetings/Usage.vue resources/js/Layouts/navigation.js resources/js/Pages/Meetings/Show.vue resources/js/Pages/Meetings/Index.vue resources/js/Components/Meetings/MeetingTranscriptPanel.vue resources/js/Components/Meetings/MeetingStartModal.vue resources/js/Components/Meetings/MeetingUploadModal.vue
git commit -m "feat(meetings): usage page, quota hints, and the awaiting-confirmation card"
```

---

### Task 9: Archive ("Delete") backend

**Files:**
- Modify: `app/Http/Controllers/Meetings/MeetingController.php` (`index`, new `archive`/`restore`, `show` props), `routes/meetings.php`
- Test: `tests/Feature/Meetings/MeetingArchiveTest.php`

**Interfaces:**
- Consumes: `Meeting::isArchived()`, `MeetingAccessLog` (`action` column is `string(16)`), `CreatesMeetingUsers`.
- Produces: `POST /meetings/{meeting}/archive` (`meetings.archive`) and `POST /meetings/{meeting}/restore` (`meetings.restore`), both `manage`-authorized; archive allowed only for status `ready|failed|pending` and not already archived (409 otherwise); `GET /meetings?archived=1` lists only archived meetings, the default list excludes them; list items and Show include `archived_at` (ISO or null); access-log actions `archive` / `restore`. No endpoint hard-deletes.

- [ ] **Step 1: Failing tests**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingArchiveTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function meeting(User $u, string $status = 'ready'): Meeting
    {
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'T '.$status, 'status' => $status, 'started_at' => now()]);
        $m->participants()->create(['user_id' => $u->id]);

        return $m;
    }

    public function test_organizer_archives_and_restores_without_losing_anything(): void
    {
        $u = $this->recorder();
        $m = $this->meeting($u);

        $this->actingAs($u)->post(route('meetings.archive', $m->id))->assertRedirect();
        $m->refresh();
        $this->assertNotNull($m->archived_at);
        $this->assertSame($u->id, (int) $m->archived_by);
        $this->assertSame('ready', $m->status);
        $this->assertDatabaseHas('meetings', ['id' => $m->id]);              // never hard-deleted
        $this->assertTrue(MeetingAccessLog::where(['meeting_id' => $m->id, 'action' => 'archive'])->exists());

        $this->actingAs($u)->post(route('meetings.restore', $m->id))->assertRedirect();
        $m->refresh();
        $this->assertNull($m->archived_at);
        $this->assertNull($m->archived_by);
        $this->assertTrue(MeetingAccessLog::where(['meeting_id' => $m->id, 'action' => 'restore'])->exists());
    }

    public function test_only_finished_meetings_can_be_archived_and_only_once(): void
    {
        $u = $this->recorder();
        foreach (['recording', 'processing'] as $status) {
            $this->actingAs($u)->post(route('meetings.archive', $this->meeting($u, $status)->id))->assertStatus(409);
        }
        foreach (['failed', 'pending'] as $status) {
            $this->actingAs($u)->post(route('meetings.archive', $this->meeting($u, $status)->id))->assertRedirect();
        }
        $done = $this->meeting($u);
        $this->actingAs($u)->post(route('meetings.archive', $done->id))->assertRedirect();
        $this->actingAs($u)->post(route('meetings.archive', $done->id))->assertStatus(409);
        $this->actingAs($u)->post(route('meetings.restore', $this->meeting($u)->id))->assertStatus(409);   // not archived
    }

    public function test_other_users_cannot_archive_but_an_administrator_can(): void
    {
        $u = $this->recorder();
        $m = $this->meeting($u);
        $this->actingAs($this->recorder())->post(route('meetings.archive', $m->id))->assertForbidden();

        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->actingAs($admin)->post(route('meetings.archive', $m->id))->assertRedirect();
    }

    public function test_the_list_hides_archived_meetings_unless_asked(): void
    {
        $u = $this->recorder();
        $live = $this->meeting($u);
        $old = $this->meeting($u);
        $old->update(['archived_at' => now()]);

        $this->actingAs($u)->get(route('meetings.index'))->assertInertia(fn ($p) => $p->has('meetings', 1)->where('meetings.0.id', $live->id));
        $this->actingAs($u)->get(route('meetings.index', ['archived' => 1]))->assertInertia(fn ($p) => $p->has('meetings', 1)->where('meetings.0.id', $old->id)->whereType('meetings.0.archived_at', 'string'));
    }

    public function test_show_exposes_the_archive_state_and_archived_meetings_stay_readable(): void
    {
        $u = $this->recorder();
        $m = $this->meeting($u);
        $m->update(['archived_at' => now()]);

        $this->actingAs($u)->get(route('meetings.show', $m->id))->assertOk()->assertInertia(fn ($p) => $p->whereType('meeting.archived_at', 'string'));
    }
}
```

- [ ] **Step 2: Run** → FAIL (route not defined).

- [ ] **Step 3: Implement**

`routes/meetings.php` (inside the `{meeting}` group): 

```php
        Route::post('/archive', [MeetingController::class, 'archive'])->name('archive');
        Route::post('/restore', [MeetingController::class, 'restore'])->name('restore');
```

`MeetingController`:
- `index()`: change the query start to `Meeting::visibleTo($request->user())->when($request->boolean('archived'), fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))` and add `'archived_at' => $m->archived_at?->toIso8601String(),` to the mapped item; pass `'showing_archived' => $request->boolean('archived')` to the Inertia props.
- `show()`: add `'archived_at' => $meeting->archived_at?->toIso8601String(),` to the `meeting` array.
- New methods:

```php
    public function archive(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        abort_unless(in_array($meeting->status, [Meeting::STATUS_READY, Meeting::STATUS_FAILED, Meeting::STATUS_PENDING], true), 409, 'A meeting that is recording or processing cannot be deleted yet.');
        abort_if($meeting->isArchived(), 409, 'This meeting is already deleted.');

        $meeting->update(['archived_at' => now(), 'archived_by' => $request->user()->id]);
        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'archive']);

        return redirect()->route('meetings.index')->with('success', 'Meeting moved to the archive.');
    }

    public function restore(Request $request, Meeting $meeting)
    {
        $this->authorize('manage', $meeting);
        abort_unless($meeting->isArchived(), 409, 'This meeting is not in the archive.');

        $meeting->update(['archived_at' => null, 'archived_by' => null]);
        MeetingAccessLog::create(['meeting_id' => $meeting->id, 'user_id' => $request->user()->id, 'action' => 'restore']);

        return back()->with('success', 'Meeting restored.');
    }
```

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS. (The existing index test `->has('meetings', 1)` still passes: archived rows are only excluded.)

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Meetings/MeetingController.php routes/meetings.php tests/Feature/Meetings/MeetingArchiveTest.php
git commit -m "feat(meetings): archive and restore meetings (no hard delete)"
```

---

### Task 10: Archive UI

**Files:**
- Modify: `resources/js/Pages/Meetings/Show.vue`, `resources/js/Pages/Meetings/Index.vue`

**Interfaces:** consumes `meetings.archive`, `meetings.restore`, props `meeting.archived_at`, `showing_archived`, list item `archived_at` (Task 9).

- [ ] **Step 1: Show.vue** — import `AppModal` (`import AppModal from '@/Components/AppModal.vue'`) and `TrashIcon, ArchiveBoxIcon` from `@heroicons/vue/24/outline`; script:

```js
const showDelete = ref(false)
const canDelete = computed(() => props.meeting.can_manage && !props.meeting.archived_at && ['ready', 'failed', 'pending'].includes(props.meeting.status))
const archive = () => router.post(route('meetings.archive', props.meeting.id), {}, { onFinish: () => { showDelete.value = false } })
const restore = () => router.post(route('meetings.restore', props.meeting.id), {}, { preserveScroll: true })
```

Template: in the `<header>` right of the title row add `<button v-if="canDelete" type="button" class="ml-auto inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:border-red-200 hover:text-red-700" @click="showDelete = true"><TrashIcon class="h-4 w-4" /> Delete</button>`; above the status banners add

```vue
      <div v-if="meeting.archived_at" class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
        <span class="inline-flex items-center gap-2"><ArchiveBoxIcon class="h-5 w-5 text-slate-400" /> This meeting is in the archive.</span>
        <button v-if="meeting.can_manage" type="button" class="font-medium text-indigo-700 hover:underline" @click="restore">Restore</button>
      </div>
```

and before `</AdminLayout>` the modal:

```vue
    <AppModal :show="showDelete" title="Delete this meeting?" size="sm" @close="showDelete = false">
      <p class="text-sm text-slate-600">The meeting moves to the archive. It is not erased — the transcript and minutes are kept, and you or an Administrator can restore it from the Archived list. The audio is still deleted on its usual retention date.</p>
      <template #footer>
        <button type="button" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100" @click="showDelete = false">Cancel</button>
        <button type="button" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700" @click="archive">Delete</button>
      </template>
    </AppModal>
```

(Check how the existing "End this meeting?" `AppModal` in `MeetingRecorderWidget.vue` passes its footer — it is the in-repo example of the slot usage; match it if the `#footer` slot name differs.)

- [ ] **Step 2: Index.vue** — add prop `showing_archived: Boolean`; add a toggle next to the status filter:

```vue
        <button type="button" class="rounded-lg border px-3 py-2 text-sm font-medium" :class="showing_archived ? 'border-indigo-300 bg-indigo-50 text-indigo-700' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'" @click="router.get(route('meetings.index'), showing_archived ? {} : { archived: 1 })">
          {{ showing_archived ? 'Showing archived' : 'Archived' }}
        </button>
```

(import `router` from `@inertiajs/vue3` alongside `Head, Link`), and in the row show a small `Archived` chip when `m.archived_at`; the empty-state text becomes "No archived meetings." when `showing_archived`.

- [ ] **Step 3: Verify** — `npx vite build` → success; `npm run test:js` → PASS; `ARTISAN_TEST tests/Feature/Meetings` → PASS. Browser check is the owner's.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/Meetings/Show.vue resources/js/Pages/Meetings/Index.vue
git commit -m "feat(meetings): Delete (archive) button, archived banner with Restore, Archived filter"
```

---

### Task 11: Idle guard — "Still recording?"

**Files:**
- Create: `resources/js/Composables/meetings/idleGuard.js`, `tests/js/meetingIdleGuard.test.mjs`
- Modify: `resources/js/Composables/meetings/useMeetingRecorder.js`, `resources/js/Components/Meetings/MeetingRecorderWidget.vue`

**Interfaces:**
- Consumes: `GET meetings.quota` (`idle_minutes`, `idle_grace_minutes`, Task 4); existing recorder refs (`level`, `status`, `stop()`).
- Produces: `createIdleGuard({ idleMs, graceMs, threshold = 0.02, now = Date.now })` → `{ feed(level, active): 'ok' | 'prompt' | 'stop', confirm(): void }`; recorder exports `idlePrompt` (ref bool), `idleNotice` (ref string), `confirmStillHere()`.

- [ ] **Step 1: Failing JS test** (`tests/js/meetingIdleGuard.test.mjs`)

```js
import test from 'node:test'
import assert from 'node:assert/strict'
import { createIdleGuard } from '../../resources/js/Composables/meetings/idleGuard.js'

const clock = () => { let t = 0; return { now: () => t, tick: (ms) => { t += ms } } }
const MIN = 60000

test('stays ok while there is sound', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  for (let i = 0; i < 40; i++) { c.tick(MIN); assert.equal(g.feed(0.3, true), 'ok') }
})

test('prompts after the idle time of continuous silence, then stops after the grace period', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  assert.equal(g.feed(0, true), 'ok')
  c.tick(14 * MIN); assert.equal(g.feed(0, true), 'ok')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'prompt')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'prompt')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'stop')
})

test('speech resets the silence timer and cancels a prompt', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  g.feed(0, true); c.tick(15 * MIN)
  assert.equal(g.feed(0, true), 'prompt')
  c.tick(30000); assert.equal(g.feed(0.2, true), 'ok')
  c.tick(14 * MIN); assert.equal(g.feed(0, true), 'ok')
})

test('a paused recording never counts as idle', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  g.feed(0, true); c.tick(20 * MIN)
  assert.equal(g.feed(0, false), 'ok')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'ok')   // the clock restarts after the pause
})

test('confirm() restarts the idle clock', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  g.feed(0, true); c.tick(15 * MIN)
  assert.equal(g.feed(0, true), 'prompt')
  g.confirm()
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'ok')
})
```

- [ ] **Step 2: Run** — `npm run test:js` → FAIL (module missing).

- [ ] **Step 3: Implement `idleGuard.js`**

```js
// Pure logic for "Still recording?": continuous silence → prompt → (no answer) → stop. Injectable clock.

export function createIdleGuard({ idleMs, graceMs, threshold = 0.02, now = () => Date.now() }) {
  let silentSince = null
  let promptedAt = null

  return {
    // level: 0..1 (the recorder's meter); active: false while paused. Returns what the UI should do.
    feed(level, active) {
      const t = now()
      if (!active || level >= threshold) {
        silentSince = null
        promptedAt = null
        return 'ok'
      }
      if (silentSince === null) silentSince = t
      if (promptedAt !== null) return t - promptedAt >= graceMs ? 'stop' : 'prompt'
      if (t - silentSince >= idleMs) {
        promptedAt = t
        return 'prompt'
      }
      return 'ok'
    },
    confirm() {
      silentSince = now()
      promptedAt = null
    },
  }
}
```

- [ ] **Step 4: Run** — `npm run test:js` → PASS.

- [ ] **Step 5: Wire into the recorder** (`useMeetingRecorder.js`):
  - `import { createIdleGuard } from './idleGuard'`;
  - module state `const idlePrompt = ref(false)`, `const idleNotice = ref('')`, `let idleGuard = null`;
  - in `start()` right after `recorder.start(CHUNK_MS)`: 

```js
  idleNotice.value = ''
  idlePrompt.value = false
  let idleMs = 15 * 60000
  let graceMs = 2 * 60000
  try {
    const { data: q } = await axios.get(route('meetings.quota'))
    idleMs = q.idle_minutes * 60000
    graceMs = q.idle_grace_minutes * 60000
  } catch (e) { /* defaults */ }
  idleGuard = createIdleGuard({ idleMs, graceMs })
```

  - in the level interval inside `startTimers()` (the existing `setInterval(() => { analyser.getByteTimeDomainData(buf) ... }, 100)`), after `level.value = ...` add:

```js
      const verdict = idleGuard ? idleGuard.feed(level.value, status.value === 'recording') : 'ok'
      idlePrompt.value = verdict === 'prompt'
      if (verdict === 'stop') idleStop()
```

  - new functions (before the returned object):

```js
async function idleStop() {
  idleGuard = null
  idlePrompt.value = false
  const id = await stop()
  if (id) idleNotice.value = 'The recording stopped automatically after a long silence. Everything recorded so far was saved.'
}

function confirmStillHere() {
  idleGuard?.confirm()
  idlePrompt.value = false
}
```

  - in `teardown()` and after a normal `stop()` set `idleGuard = null; idlePrompt.value = false`; in `dismissFinished()` also clear `idleNotice.value = ''`; add `idlePrompt, idleNotice, confirmStillHere` to the returned object.
  - Note: the `level` interval is only created when the analyser could be built, so the guard is never fed (and never stops a recording) when metering is unavailable.

- [ ] **Step 6: Widget** (`MeetingRecorderWidget.vue`) — inside the active-recording card, below the `tabNotice` line:

```vue
      <div v-if="r.idlePrompt.value" class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-900" role="alert">
        <p class="font-semibold">Still recording?</p>
        <p class="mt-0.5">No sound for a while. The recording will stop by itself unless you continue.</p>
        <button type="button" class="mt-2 w-full rounded-lg bg-indigo-600 py-1.5 text-xs font-medium text-white hover:bg-indigo-700" @click="r.confirmStillHere()">Yes, keep recording</button>
      </div>
```

  and in the "Recording saved" card add `<p v-if="r.idleNotice.value" class="mt-1 text-xs text-amber-700">{{ r.idleNotice.value }}</p>` under the "transcript and minutes are being prepared" line.

- [ ] **Step 7: Verify** — `npm run test:js` → PASS; `npx vite build` → success. The idle prompt itself needs a real 15-minute silent recording in a browser (owner check; state it as unverified).

- [ ] **Step 8: Commit**

```bash
git add resources/js/Composables/meetings/idleGuard.js tests/js/meetingIdleGuard.test.mjs resources/js/Composables/meetings/useMeetingRecorder.js resources/js/Components/Meetings/MeetingRecorderWidget.vue
git commit -m "feat(meetings): idle guard — ask 'Still recording?' after silence and stop by itself"
```

---

### Task 12: Whole-branch verification and hand-off

**Files:** none.

- [ ] **Step 1: Full checks** — `ARTISAN_TEST tests/Feature/Meetings` (all PASS), `npm run test:js` (all PASS), `npx vite build` (success), `git status --short` (clean apart from untracked `vendor`/`.env`/`node_modules`/`public/build`; never commit those).

- [ ] **Step 2: Real-ffmpeg smoke** — in the dev container, run the real `AudioNormalizer::maxVolumeDb` on a generated silent wav and tone (covered by `AudioNormalizerTest::test_max_volume_separates_silence_from_a_tone` — confirm it ran, not skipped).

- [ ] **Step 3: Report to the owner** — list automated vs. human-only checks. Human-only: Secretary role assignment in the Users admin and a real record/upload as a permitted and a non-permitted user; the Usage page and settings form; the Transcribe-now flow for a > 60 min upload; archive/restore; the 15-minute idle prompt; 80%/100% notifications in the bell. Deploy notes: the permission/role migration and schema migration run in the pre-deploy task; until the new code is live the OLD policy lets any employee record; after deploy **only roles holding `meetings.record` can record** (Secretary, OCD, DivisionChief, MIS, Administrator by default) — assign Secretary to the intended people; no version bump (a bump re-emails 157 staff). **Do not merge, push or deploy** until the owner says so.

---

## Self-Review Notes

- **Spec coverage:** §1 Gate → Tasks 1–2; §2 Budget (settings, ledger, start enforcement, quota endpoint) → Tasks 1, 3, 4; §3 Confirm (silent, >240, auto ≤60, pending, confirm endpoint, purge, retry through charge) → Tasks 5–6; §4 idle guard → Task 11; §5 usage page, alerts, nav → Tasks 3, 7, 8; §6 archive → Tasks 9–10; §7 data model → Task 1; §8 tests → each task; §9 risks → Review Focus 3 (dB logged via `Log::info`, ruling: logged in the application log rather than stored on the meeting); §10 out of scope untouched. Additional improvement beyond the spec but required for cost control: retry regenerates minutes (no re-transcription) when a transcript already exists (Task 6).
- **Type consistency:** `MeetingQuotaService` method names (`usedInMonth`, `overrides`, `remaining`, `allowedMinutes`, `check`, `charge`, `release`) are identical in Tasks 3–7; `MeetingQuotaException::$reason` values `per_meeting|user_quota|campus_quota`; status constant `Meeting::STATUS_PENDING = 'pending'` / stage `awaiting_confirmation`; route names `meetings.quota|usage|settings.update|transcribe|archive|restore` match controllers and Vue; props `can_record`, `showing_archived`, `archived_at`, `billable_minutes`, `estimated_cost_php`, `can_confirm`, `quota_note` match between controllers and pages.
- **Known coupling:** Task 5 changes `FinalizeMeetingJob` to call the gate; existing finalise tests keep passing because default quotas let ≤ 1-minute test audio auto-transcribe.
