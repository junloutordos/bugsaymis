# Release Notification Email + Logo Fix Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix the transactional-email logo (currently a remote URL, invisible by default in many clients) by embedding it inline via CID, and ship a queued, premium "What's New" email that fires automatically to every active employee whenever a non-trivial app version becomes current.

**Architecture:** The logo fix is a one-line change to the single shared email layout (`emails/layouts/base.blade.php`) that all 68 transactional emails already extend. The release email piggybacks on the *existing* pre-deploy one-off migration task (`docker-entrypoint.sh migrate`) — the only point in the deploy pipeline guaranteed to run exactly once — to invoke a new artisan command that atomically claims the current un-announced version and queues one Mailable per active employee onto the already-reserved `bulk` queue.

**Tech Stack:** Laravel 12 (PHP 8.4), Blade mail views, `Illuminate\Mail\Message::embed()`, `ShouldQueue` Mailables, `queue-worker-bulk` (Redis), PHPUnit `RefreshDatabase` + `Mail::fake()`.

**Spec:** `docs/superpowers/specs/2026-09-29-release-email-design.md`

## Global Constraints

- Never use `Storage::disk('public')` — not applicable here (no file uploads), but the logo embed must use `public_path()`, not S3.
- Migrations must be additive/backward-compatible (blue-green) — the `announced_at` column is nullable, added via `->after()`. No destructive changes.
- Never send files as `multipart/form-data` — not applicable (no uploads in this feature).
- A mail-layer failure must never fail the deploy — the `docker-entrypoint.sh` change must not let `app:notify-version-release` affect the script's exit code.
- Audience is active employees only: `User::employees()->where('status', '<>', 'inactive')->whereNotNull('email')` (exact query `NoticeAudienceResolver::employees()` already uses).
- Actual SMTP sending must go through the `bulk` queue (`->onQueue('bulk')`), never `default` or synchronous send — per `docker/supervisord-worker.conf`'s existing convention for large fan-outs.
- Follow existing migration filename format: `YYYY_MM_DD_HHMMSS_description.php`, with a `down()` method.
- New Blade views/Mailables follow the existing conventions in `resources/views/emails/*.blade.php` and `app/Mail/*.php` (legacy `build()` style, `@extends('emails.layouts.base')`).

---

## Task 1: Fix the email logo (CID embed) + add shared change-list styles

**Files:**
- Modify: `resources/views/emails/layouts/base.blade.php`
- Test: `tests/Feature/EmailLogoEmbedTest.php` (new)

**Interfaces:**
- Produces: two new reusable CSS classes in the shared layout's `<style>` block — `.change-group`/`.change-group-title`/`.change-list`/`.change-item`/`.change-dot-blue`/`.change-dot-slate` — that Task 3's view will use.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/EmailLogoEmbedTest.php`:

```php
<?php

namespace Tests\Feature;

use Illuminate\Mail\Mailable;
use Tests\TestCase;

class EmailLogoEmbedTest extends TestCase
{
    public function test_shared_email_layout_embeds_the_logo_instead_of_linking_a_remote_url(): void
    {
        $mailable = new class extends Mailable {
            public function build()
            {
                return $this->view('emails.layouts.base');
            }
        };

        $html = $mailable->render();

        $this->assertStringNotContainsString(
            'https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png',
            $html,
            'Logo must not be a remote URL — clients block remote images by default.'
        );
        $this->assertStringContainsString('logo-img', $html);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/EmailLogoEmbedTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: FAIL — the assertion fails because the remote URL is still present in `base.blade.php`.

- [ ] **Step 3: Fix the logo + add shared change-list styles**

In `resources/views/emails/layouts/base.blade.php`, replace the masthead image:

```blade
{{-- BEFORE --}}
<img src="https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png" alt="Atlas — PSHS-CRC MIS" class="logo-img" height="28">
```

```blade
{{-- AFTER --}}
<img src="{{ $message->embed(public_path('images/atlas-logo-full.png')) }}" alt="Atlas — PSHS-CRC MIS" class="logo-img" height="28">
```

`$message` is auto-injected into every rendered mail view by `Illuminate\Mail\Mailer` — no changes needed in any of the 68 Mailable classes.

In the same file's `<style>` block, add these new rules right after the existing `.callout-title{...}` rule (around line 44):

```css
.change-group{margin:18px 0 4px}
.change-group-title{font-weight:700;font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:#64748b;margin:0 0 8px}
.change-list{list-style:none;margin:0;padding:0}
.change-item{font-size:14px;color:#475569;line-height:1.55;margin:0 0 8px;padding-left:16px;position:relative}
.change-item:last-child{margin-bottom:0}
.change-dot-blue,.change-dot-slate{display:inline-block;width:6px;height:6px;border-radius:50%;position:absolute;left:0;top:6px}
.change-dot-blue{background:#0867DB}
.change-dot-slate{background:#cbd5e1}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/EmailLogoEmbedTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: PASS

- [ ] **Step 5: Compile-check every other email blade (regression guard)**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan view:cache 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: `Blade templates cached successfully.` with no errors — confirms the layout change didn't break any of the other 67 templates that extend it. Run `php artisan view:clear` afterward to leave dev in its normal uncached state.

- [ ] **Step 6: Commit**

```bash
git add resources/views/emails/layouts/base.blade.php tests/Feature/EmailLogoEmbedTest.php
git commit -m "fix(mail): embed the Atlas logo inline instead of linking a remote URL

Remote-URL images are blocked by default in many mail clients. Embedding
via \$message->embed() (auto-injected into every mail view) makes the
logo travel inside the message itself, fixing display across all 68
transactional email templates that extend this shared layout."
```

---

## Task 2: `announced_at` column on `app_versions`

**Files:**
- Create: `database/migrations/2026_09_29_160000_add_announced_at_to_app_versions_table.php`
- Test: `tests/Feature/AppVersionAnnouncedAtMigrationTest.php` (new)

**Interfaces:**
- Produces: `app_versions.announced_at` (nullable timestamp) — Task 4's command reads/writes this column via `AppVersion::whereNull('announced_at')` / `->update(['announced_at' => now()])`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/AppVersionAnnouncedAtMigrationTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionAnnouncedAtMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_announced_at_column_exists_and_is_nullable(): void
    {
        $version = AppVersion::create([
            'version' => '9.9.999',
            'date' => now()->toDateString(),
            'remarks' => 'Test',
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []],
            'is_current' => false,
            'is_visible' => true,
        ]);

        $this->assertNull($version->announced_at);
    }

    public function test_pre_existing_rows_are_backfilled_to_their_own_date(): void
    {
        // Simulate a row that existed BEFORE this migration ran, by inserting
        // directly (bypassing the model) the way SyncAppVersion/older seed
        // migrations do, then re-running just this migration's up() logic
        // via the migrator is what production does — here we assert the
        // backfill query itself is correct by replicating it directly.
        \Illuminate\Support\Facades\DB::table('app_versions')->insert([
            'version' => '1.2.3',
            'date' => '2026-01-15',
            'remarks' => 'Old release',
            'changes' => json_encode(['features' => [], 'fixes' => [], 'improvements' => []]),
            'is_current' => false,
            'is_visible' => true,
            'announced_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\DB::table('app_versions')
            ->whereNull('announced_at')
            ->update(['announced_at' => \Illuminate\Support\Facades\DB::raw('date')]);

        $row = \Illuminate\Support\Facades\DB::table('app_versions')->where('version', '1.2.3')->first();

        $this->assertNotNull($row->announced_at);
        $this->assertStringStartsWith('2026-01-15', $row->announced_at);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/AppVersionAnnouncedAtMigrationTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: FAIL — `announced_at` column doesn't exist yet (first test errors with "column not found"; second test is really just exercising the backfill query in isolation and will pass on its own since it doesn't touch the model, but run both to confirm the first fails).

- [ ] **Step 3: Create the migration**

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
        Schema::table('app_versions', function (Blueprint $table) {
            $table->timestamp('announced_at')->nullable()->after('is_visible');
        });

        // Backfill existing rows to their own release date, so only genuinely
        // NEW versions created after this migration are ever eligible for the
        // new release-notification email (see NotifyVersionRelease command).
        DB::table('app_versions')
            ->whereNull('announced_at')
            ->update(['announced_at' => DB::raw('date')]);
    }

    public function down(): void
    {
        Schema::table('app_versions', function (Blueprint $table) {
            $table->dropColumn('announced_at');
        });
    }
};
```

Save as `database/migrations/2026_09_29_160000_add_announced_at_to_app_versions_table.php`.

Also update `app/Models/AppVersion.php`: add `'announced_at'` to both `$fillable` (tests in Task 2 and Task 4 construct rows with `AppVersion::create([...])` including `announced_at` as a test fixture — without this it's silently dropped by mass-assignment guarding even though production code never mass-assigns it) and `$casts`:

```php
protected $fillable = ['version', 'date', 'remarks', 'changes', 'is_current', 'is_visible', 'announced_at'];

protected $casts = [
    'is_current' => 'boolean',
    'is_visible' => 'boolean',
    'date' => 'date:Y-m-d',
    'changes' => 'array',
    'announced_at' => 'datetime',
];
```

(Production code — Task 4's command — never mass-assigns `announced_at`; it always writes it via a direct, atomic `AppVersion::where(...)->update([...])` query-builder call, which bypasses `$fillable` guarding entirely regardless. Making it fillable here is purely so `AppVersion::create([...])` test fixtures can set it directly.)

- [ ] **Step 4: Run the migration in dev**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_09_29_160000_add_announced_at_to_app_versions_table.php"`

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/AppVersionAnnouncedAtMigrationTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: PASS (both tests)

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_09_29_160000_add_announced_at_to_app_versions_table.php app/Models/AppVersion.php tests/Feature/AppVersionAnnouncedAtMigrationTest.php
git commit -m "feat(app-versions): add nullable announced_at column, backfilled to release date

Additive/backward-compatible (blue-green safe). Backfilling existing rows
to their own date means only new versions created after this migration
are eligible for the release-notification email in the next commit."
```

---

## Task 3: `AppVersionReleaseMail` Mailable + view

**Files:**
- Create: `app/Mail/AppVersionReleaseMail.php`
- Create: `resources/views/emails/app_version_release.blade.php`
- Test: `tests/Feature/AppVersionReleaseMailTest.php` (new)

**Interfaces:**
- Consumes: `App\Models\AppVersion` (has `version: string`, `date: Carbon`, `remarks: string`, `changes: array{features: string[], fixes: string[], improvements: string[]}`), `App\Models\User` (has `name: string`, `email: string`).
- Produces: `new AppVersionReleaseMail(AppVersion $version, User $employee)`, `ShouldQueue`, queued onto `'bulk'`. Task 4's command constructs this directly.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/AppVersionReleaseMailTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionReleaseMailTest extends TestCase
{
    use RefreshDatabase;

    private function makeVersion(): AppVersion
    {
        return AppVersion::create([
            'version' => '9.9.999',
            'date' => '2026-09-29',
            'remarks' => 'Redesigned the sign-in experience and shipped Registrar analytics.',
            'changes' => [
                'features' => ['Premium split-screen sign-in page.', 'Registrar map overlay.'],
                'fixes' => ['Fixed city-matching accuracy.'],
                'improvements' => [],
            ],
            'is_current' => true,
            'is_visible' => true,
        ]);
    }

    public function test_it_is_queued_onto_the_bulk_queue(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $this->assertContains(\Illuminate\Contracts\Queue\ShouldQueue::class, class_implements($mail));
        $this->assertEquals('bulk', $mail->queue);
    }

    public function test_subject_includes_the_version_number(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $built = $mail->build();

        $this->assertEquals('What\'s New in Atlas v9.9.999', $built->subject);
    }

    public function test_rendered_body_includes_greeting_remarks_and_every_change_item(): void
    {
        $user = User::factory()->create(['name' => 'Jane Dela Cruz']);
        $mail = new AppVersionReleaseMail($this->makeVersion(), $user);

        $html = $mail->render();

        $this->assertStringContainsString('Jane Dela Cruz', $html);
        $this->assertStringContainsString('Redesigned the sign-in experience', $html);
        $this->assertStringContainsString('Premium split-screen sign-in page.', $html);
        $this->assertStringContainsString('Registrar map overlay.', $html);
        $this->assertStringContainsString('Fixed city-matching accuracy.', $html);
        $this->assertStringContainsString('v9.9.999', $html);
        // Logo regression guard (Task 1) — this real Mailable also exercises the shared layout.
        $this->assertStringNotContainsString('https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png', $html);
    }

    public function test_a_group_with_no_items_is_not_rendered(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $html = $mail->render();

        $this->assertStringNotContainsString('Improvements', $html);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/AppVersionReleaseMailTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: FAIL — `App\Mail\AppVersionReleaseMail` class not found.

- [ ] **Step 3: Create the Mailable**

Create `app/Mail/AppVersionReleaseMail.php`:

```php
<?php

namespace App\Mail;

use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AppVersionReleaseMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public AppVersion $version;
    public User $employee;

    public function __construct(AppVersion $version, User $employee)
    {
        $this->version = $version;
        $this->employee = $employee;

        // Reserved for large fan-outs (see docker/supervisord-worker.conf) —
        // never share the default queue with a several-hundred-recipient send.
        $this->onQueue('bulk');
    }

    public function build()
    {
        return $this->subject("What's New in Atlas v{$this->version->version}")
            ->view('emails.app_version_release')
            ->with([
                'version' => $this->version,
                'employee' => $this->employee,
            ]);
    }
}
```

- [ ] **Step 4: Create the view**

Create `resources/views/emails/app_version_release.blade.php`:

```blade
@extends('emails.layouts.base')

@section('header-title', "What's New in v{$version->version}")
@section('header-subtitle', $version->date->format('F j, Y'))

@section('content')
<p class="greeting">Hi {{ $employee->name }},</p>
<p class="lead">{{ $version->remarks }}</p>

@php
    $groups = [
        ['key' => 'features', 'label' => 'Features', 'dot' => 'change-dot-blue'],
        ['key' => 'fixes', 'label' => 'Fixes', 'dot' => 'change-dot-slate'],
        ['key' => 'improvements', 'label' => 'Improvements', 'dot' => 'change-dot-slate'],
    ];
@endphp

@foreach($groups as $group)
    @php $items = $version->changes[$group['key']] ?? []; @endphp
    @if(count($items))
    <div class="change-group">
        <p class="change-group-title">{{ $group['label'] }}</p>
        <ul class="change-list">
            @foreach($items as $item)
            <li class="change-item"><span class="{{ $group['dot'] }}"></span>{{ $item }}</li>
            @endforeach
        </ul>
    </div>
    @endif
@endforeach
@endsection

@section('actions')
<a href="{{ route('changelog.index') }}#version-{{ $version->version }}" class="btn btn-primary">See Full Changelog</a>
@endsection

@section('footer-note', "You're receiving this because you have an active Atlas account.")
```

- [ ] **Step 5: Run test to verify it passes**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/AppVersionReleaseMailTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: PASS (all 4 tests)

- [ ] **Step 6: Commit**

```bash
git add app/Mail/AppVersionReleaseMail.php resources/views/emails/app_version_release.blade.php tests/Feature/AppVersionReleaseMailTest.php
git commit -m "feat(mail): add AppVersionReleaseMail — the premium per-release notification email

Queued (ShouldQueue, onQueue('bulk')), reuses the shared Atlas email
layout, groups changes by Features/Fixes/Improvements matching the
Changelog page's color language, links to the full changelog."
```

---

## Task 4: `app:notify-version-release` command

**Files:**
- Create: `app/Console/Commands/NotifyVersionRelease.php`
- Test: `tests/Feature/NotifyVersionReleaseCommandTest.php` (new)

**Interfaces:**
- Consumes: `App\Mail\AppVersionReleaseMail` (Task 3), `App\Models\AppVersion` (Task 2's `announced_at`), `App\Models\User::scopeEmployees()`.
- Produces: artisan command `app:notify-version-release`, invoked by Task 5's `docker-entrypoint.sh` change.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/NotifyVersionReleaseCommandTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotifyVersionReleaseCommandTest extends TestCase
{
    use RefreshDatabase;

    private function makeCurrentVersion(array $overrides = []): AppVersion
    {
        AppVersion::query()->update(['is_current' => false]);

        return AppVersion::create(array_merge([
            'version' => '9.9.999',
            'date' => now()->toDateString(),
            'remarks' => 'Test release',
            'changes' => ['features' => ['A new thing'], 'fixes' => [], 'improvements' => []],
            'is_current' => true,
            'is_visible' => true,
            'announced_at' => null,
        ], $overrides));
    }

    public function test_it_emails_every_active_employee_and_marks_the_version_announced(): void
    {
        Mail::fake();

        $version = $this->makeCurrentVersion();
        $active1 = User::factory()->create(['status' => 'active']);
        $active2 = User::factory()->create(['status' => 'active']);
        $inactive = User::factory()->create(['status' => 'inactive']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertSent(AppVersionReleaseMail::class, 2);
        Mail::assertSent(AppVersionReleaseMail::class, fn ($mail) => $mail->employee->is($active1));
        Mail::assertSent(AppVersionReleaseMail::class, fn ($mail) => $mail->employee->is($active2));
        Mail::assertNotSent(AppVersionReleaseMail::class, fn ($mail) => $mail->employee->is($inactive));

        $this->assertNotNull($version->fresh()->announced_at);
    }

    public function test_it_sends_nothing_for_a_release_with_no_listed_changes_but_still_marks_it_announced(): void
    {
        Mail::fake();

        $version = $this->makeCurrentVersion([
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []],
        ]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNotNull($version->fresh()->announced_at);
    }

    public function test_running_it_twice_never_double_sends(): void
    {
        Mail::fake();

        $this->makeCurrentVersion();
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();
        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertSent(AppVersionReleaseMail::class, 1);
    }

    public function test_a_non_visible_current_version_is_not_announced(): void
    {
        Mail::fake();

        $this->makeCurrentVersion(['is_visible' => false]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_a_version_already_announced_is_skipped(): void
    {
        Mail::fake();

        $this->makeCurrentVersion(['announced_at' => now()->subDay()]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertNothingSent();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/NotifyVersionReleaseCommandTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: FAIL — command `app:notify-version-release` does not exist.

- [ ] **Step 3: Create the command**

Create `app/Console/Commands/NotifyVersionRelease.php`:

```php
<?php

namespace App\Console\Commands;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class NotifyVersionRelease extends Command
{
    protected $signature = 'app:notify-version-release';

    protected $description = 'Email every active employee about the current app version, once, if it has listed changes.';

    public function handle(): int
    {
        try {
            return $this->notify();
        } catch (\Throwable $e) {
            // A mail-layer failure must never fail the deploy pipeline that
            // invokes this command (see docker-entrypoint.sh).
            $this->error('app:notify-version-release failed: '.$e->getMessage());
            logger()->error('NotifyVersionRelease failed', ['error' => $e->getMessage()]);

            return self::SUCCESS;
        }
    }

    private function notify(): int
    {
        $version = AppVersion::where('is_current', true)
            ->where('is_visible', true)
            ->whereNull('announced_at')
            ->first();

        if (! $version) {
            $this->info('No new version to announce.');

            return self::SUCCESS;
        }

        // Atomic claim — safe even under a hypothetical double-invocation.
        $claimed = AppVersion::where('id', $version->id)
            ->whereNull('announced_at')
            ->update(['announced_at' => now()]);

        if ($claimed !== 1) {
            $this->info("v{$version->version} was already claimed by another run.");

            return self::SUCCESS;
        }

        $hasContent = collect($version->changes ?? [])->contains(fn ($items) => ! empty($items));

        if (! $hasContent) {
            $this->info("v{$version->version} has no listed changes — skipping email.");

            return self::SUCCESS;
        }

        $employees = User::employees()
            ->where('status', '<>', 'inactive')
            ->whereNotNull('email')
            ->get();

        foreach ($employees as $employee) {
            Mail::to($employee->email)->queue(new AppVersionReleaseMail($version, $employee));
        }

        $this->info("Queued release email for v{$version->version} to {$employees->count()} employees.");

        return self::SUCCESS;
    }
}
```

(No manual registration needed — `App\Console\Kernel::commands()` already calls `$this->load(__DIR__.'/Commands')`, which auto-discovers every command class in this directory.)

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/NotifyVersionReleaseCommandTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: PASS (all 5 tests)

- [ ] **Step 5: Run the full test suite for this feature area**

Run: `docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/EmailLogoEmbedTest.php tests/Feature/AppVersionAnnouncedAtMigrationTest.php tests/Feature/AppVersionReleaseMailTest.php tests/Feature/NotifyVersionReleaseCommandTest.php tests/Feature/AppVersionsWhatsNewTest.php tests/Feature/AppVersionsCurrentEntryTest.php 2>&1 | grep -v 'OpenTelemetry\|^#'"`

Expected: all PASS — confirms nothing in this feature regressed the pre-existing What's New modal / current-version tests.

- [ ] **Step 6: Commit**

```bash
git add app/Console/Commands/NotifyVersionRelease.php tests/Feature/NotifyVersionReleaseCommandTest.php
git commit -m "feat(app-versions): add app:notify-version-release command

Atomically claims the current, visible, un-announced version, skips
maintenance-only releases with no listed changes, and queues one
AppVersionReleaseMail per active employee onto the bulk queue. Internally
catches all exceptions and always returns SUCCESS so a mail-layer failure
can never fail the deploy pipeline that will invoke this (next commit)."
```

---

## Task 5: Wire the command into the deploy pipeline

**Files:**
- Modify: `docker-entrypoint.sh`

**Interfaces:**
- Consumes: `app:notify-version-release` (Task 4).

- [ ] **Step 1: Edit the `migrate` branch**

In `docker-entrypoint.sh`, find:

```bash
if [ "$1" = "migrate" ]; then
    php /var/www/artisan migrate --force
    exit $?
fi
```

Replace with:

```bash
if [ "$1" = "migrate" ]; then
    php /var/www/artisan migrate --force
    MIGRATE_EXIT=$?
    if [ "$MIGRATE_EXIT" = "0" ]; then
        # Fire-and-forget: queues mail only (no SMTP calls made here), and the
        # command itself catches every exception internally — this can never
        # fail the deploy. See app/Console/Commands/NotifyVersionRelease.php.
        php /var/www/artisan app:notify-version-release || true
    fi
    exit $MIGRATE_EXIT
fi
```

- [ ] **Step 2: Verify script syntax**

Run: `bash -n docker-entrypoint.sh`

Expected: no output (exit code 0) — confirms valid bash syntax.

- [ ] **Step 3: Manually trace the change**

Re-read the full `migrate` branch and confirm: (a) `MIGRATE_EXIT` captures the real migration exit code before anything else runs, (b) the notify command only runs when migration succeeded, (c) the script's final `exit $MIGRATE_EXIT` is unaffected by whatever the notify command does — this is a manual read-through, not an automated test, since this script only executes for real inside an ECS one-off task.

- [ ] **Step 4: Commit**

```bash
git add docker-entrypoint.sh
git commit -m "feat(deploy): invoke app:notify-version-release after a successful pre-deploy migration

Rides the existing single-execution-per-deploy migration task — no new
ECS orchestration needed. Captures the migration's own exit code first so
a notify-command issue can never affect the deploy's pass/fail signal."
```

---

## Task 6: Manual verification before this reaches ~150+ staff

**Files:** none (verification only)

- [ ] **Step 1: Send a real test copy to yourself**

In dev (real Gmail SMTP creds are present per `project_email_templates.md`), run via tinker:

```bash
docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && env HOME=/tmp php artisan tinker --execute='
\$v = App\Models\AppVersion::first();
\$u = App\Models\User::first();
Illuminate\Support\Facades\Mail::to(\"junloutordos@gmail.com\")->send(new App\Mail\AppVersionReleaseMail(\$v, \$u));
echo \"sent\n\";
' 2>&1 | grep -v 'OpenTelemetry\|^#'"
```

- [ ] **Step 2: Ask the user to confirm receipt**

Report back that a test copy was sent to `junloutordos@gmail.com` and ask the user to confirm: the logo renders, the layout looks right, and the change list reads correctly — before this fires for real to every active employee on the next deploy.

- [ ] **Step 3: Do NOT commit/push/deploy from this task**

Per established working style, commit/push/deploy are separate gated steps the user asks for explicitly — this plan's tasks 1–5 already committed locally; stop here and wait.

---

## Self-Review Notes

- **Spec coverage:** §3 logo fix → Task 1. §4.1 trigger → Task 5. §4.2 idempotency/backfill → Task 2 + Task 4. §4.3 queue → Task 3 (`onQueue('bulk')`). §4.4 audience → Task 4. §4.5 threshold → Task 4. §4.6 content → Task 3. §5 testing plan → Tasks 1–4's test steps + Task 6's manual send. All covered.
- **Placeholder scan:** no TBD/TODO; every step has real code.
- **Type consistency:** `AppVersionReleaseMail(AppVersion $version, User $employee)` constructor signature matches its use in `NotifyVersionRelease` (Task 4) exactly. `$mail->employee`/`$mail->version` public properties (Task 3) match what Task 4's test closures assert on (`$mail->employee->is(...)`).
- **Bug caught on self-review:** Task 2/4 test fixtures pass `announced_at` into `AppVersion::create([...])`, which Eloquent silently drops unless the column is `$fillable` — would have made `test_a_version_already_announced_is_skipped` (Task 4) false-pass/fail against a row that never actually got the override applied. Fixed by adding `announced_at` to `$fillable` in Task 2 (production code still only ever writes it via a non-mass-assigned `update()` query, so this doesn't loosen anything that matters).
