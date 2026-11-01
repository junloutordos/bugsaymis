<?php

namespace Tests\Feature\Atlas;

use App\Console\Commands\WarmAtlasModuleMetrics;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\AtlasFailedJobService;
use App\Services\Atlas\AtlasMetricsService;
use App\Services\Atlas\AtlasModuleHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Guards config/atlas-modules.php (the Module Monitor registry) against going stale again: every route, table,
 * column, dependency, integration and job class it names must still exist, and every queued job in app/Jobs must
 * belong to a module. Plus the behaviour added with it: class-based failed-job attribution and the shared
 * system-wide metrics snapshot.
 */
class AtlasModuleRegistryTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int, array<string, mixed>> */
    private function modules(): array
    {
        return config('atlas-modules.modules');
    }

    // ── registry integrity ────────────────────────────────────────────────────

    public function test_keys_are_unique_and_every_entry_has_the_required_fields(): void
    {
        $keys = array_column($this->modules(), 'key');
        $this->assertSame($keys, array_values(array_unique($keys)), 'duplicate module key');

        foreach ($this->modules() as $m) {
            foreach (['key', 'name', 'category', 'description', 'maturity'] as $field) {
                $this->assertArrayHasKey($field, $m, "{$m['key']} is missing '{$field}'");
                $this->assertNotSame('', (string) $m[$field], "{$m['key']} has an empty '{$field}'");
            }
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $m['key']);
            $this->assertArrayHasKey($m['category'], config('atlas-modules.category_labels'), "{$m['key']}: unknown category");
            $this->assertContains($m['maturity'], [1, 2, 3, 4, 5], "{$m['key']}: maturity must be 1–5");
        }
    }

    public function test_every_named_route_still_exists_and_can_be_linked_without_parameters(): void
    {
        // The monitor builds "Open" links with route($name) and silently hides the link when that throws, so a route
        // that needs a {parameter} is as good as a missing one.
        $linkable = function (string $name): bool {
            try {
                route($name);

                return true;
            } catch (\Throwable) {
                return false;
            }
        };

        foreach ($this->modules() as $m) {
            if (! empty($m['route_name'])) {
                $this->assertTrue(Route::has($m['route_name']), "{$m['key']}: route '{$m['route_name']}' does not exist");
                $this->assertTrue($linkable($m['route_name']), "{$m['key']}: route '{$m['route_name']}' needs parameters, so its Open link would be hidden");
            }
            foreach ($m['pending_approvals'] ?? [] as $cfg) {
                if (! empty($cfg['route_name'])) {
                    $this->assertTrue(Route::has($cfg['route_name']), "{$m['key']}: pending-approval route '{$cfg['route_name']}' does not exist");
                    $this->assertTrue($linkable($cfg['route_name']), "{$m['key']}: pending-approval route '{$cfg['route_name']}' needs parameters");
                }
            }
        }
    }

    public function test_every_table_and_column_still_exists(): void
    {
        foreach ($this->modules() as $m) {
            $table = $m['primary_table'] ?? null;
            if ($table === null) {
                continue;
            }
            $this->assertTrue(Schema::hasTable($table), "{$m['key']}: table '{$table}' does not exist");

            $activity = array_key_exists('activity_col', $m) ? $m['activity_col'] : 'created_at';
            foreach (array_filter([$activity, $m['user_col'] ?? null, $m['sync_check']['column'] ?? null]) as $col) {
                $this->assertTrue(Schema::hasColumn($table, $col), "{$m['key']}: column '{$table}.{$col}' does not exist");
            }
            if (isset($m['sync_check'])) {
                $this->assertTrue(Schema::hasColumn($table, 'created_at'), "{$m['key']}: sync_check needs {$table}.created_at");
            }

            foreach ($m['pending_approvals'] ?? [] as $cfg) {
                $this->assertTrue(Schema::hasTable($cfg['table']), "{$m['key']}: pending table '{$cfg['table']}' does not exist");
                if (isset($cfg['pending_null_col'])) {
                    $this->assertTrue(Schema::hasColumn($cfg['table'], $cfg['pending_null_col']), "{$m['key']}: {$cfg['table']}.{$cfg['pending_null_col']} missing");
                } else {
                    $this->assertNotEmpty($cfg['status_col'] ?? null, "{$m['key']}: pending entry '{$cfg['label']}' needs status_col or pending_null_col");
                    $this->assertNotEmpty($cfg['pending_values'] ?? [], "{$m['key']}: pending entry '{$cfg['label']}' needs pending_values");
                    $this->assertTrue(Schema::hasColumn($cfg['table'], $cfg['status_col']), "{$m['key']}: {$cfg['table']}.{$cfg['status_col']} missing");
                }
            }
        }
    }

    public function test_dependencies_and_integrations_refer_to_real_entries_and_there_are_no_cycles(): void
    {
        $keys = array_column($this->modules(), 'key');
        $integrations = config('atlas-modules.integrations');
        $deps = [];

        foreach ($this->modules() as $m) {
            foreach ($m['dependencies'] ?? [] as $dep) {
                $this->assertContains($dep, $keys, "{$m['key']}: unknown dependency '{$dep}'");
                $this->assertNotSame($m['key'], $dep, "{$m['key']} depends on itself");
            }
            foreach ($m['integrations'] ?? [] as $i) {
                $this->assertArrayHasKey($i, $integrations, "{$m['key']}: unknown integration '{$i}'");
            }
            $deps[$m['key']] = $m['dependencies'] ?? [];
        }

        $visit = function (string $k, array $path) use (&$visit, $deps) {
            $this->assertNotContains($k, $path, 'dependency cycle: '.implode(' → ', [...$path, $k]));
            foreach ($deps[$k] as $d) {
                $visit($d, [...$path, $k]);
            }
        };
        foreach (array_keys($deps) as $k) {
            $visit($k, []);
        }
    }

    public function test_integrations_are_checked_through_config_keys_that_exist(): void
    {
        foreach (config('atlas-modules.integrations') as $key => $i) {
            $this->assertNotEmpty($i['config_key'] ?? null, "integration '{$key}' needs a config_key (env() is unreliable under config:cache)");
            $this->assertTrue(config()->has($i['config_key']), "integration '{$key}': config key '{$i['config_key']}' does not exist");
            $this->assertArrayNotHasKey('env_key', $i, "integration '{$key}' still uses env_key");
        }
    }

    // ── failed-job classes ────────────────────────────────────────────────────

    /** @return array<int, string> FQCNs found under the given app/ directories */
    private function classesIn(array $dirs): array
    {
        $out = [];
        foreach ($dirs as $dir) {
            foreach (File::allFiles(app_path($dir)) as $file) {
                $rel = str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
                $out[] = 'App\\'.$dir.'\\'.$rel;
            }
        }

        return $out;
    }

    public function test_every_job_class_pattern_matches_something_real(): void
    {
        // BroadcastNotificationCreated is the framework's queued bell broadcast — it lives in vendor/, not app/.
        $real = [...$this->classesIn(['Jobs', 'Mail', 'Notifications']), \Illuminate\Notifications\Events\BroadcastNotificationCreated::class];
        $service = app(AtlasFailedJobService::class);

        foreach ($this->modules() as $m) {
            foreach ($m['job_classes'] ?? [] as $pattern) {
                $hit = collect($real)->contains(fn (string $c) => $service->moduleFor($c, [['key' => 'x', 'job_classes' => [$pattern]]]) === 'x');
                $this->assertTrue($hit, "{$m['key']}: job_classes entry '{$pattern}' matches no class in app/Jobs, app/Mail or app/Notifications");
            }
        }
    }

    public function test_every_queued_job_in_the_app_belongs_to_a_module(): void
    {
        $service = app(AtlasFailedJobService::class);
        $orphans = collect($this->classesIn(['Jobs']))
            ->reject(fn (string $c) => $service->moduleFor($c, $this->modules()) !== null)
            ->values()->all();

        $this->assertSame([], $orphans, 'Add these job classes to a module\'s job_classes in config/atlas-modules.php so their failures show up in the Module Monitor: '.implode(', ', $orphans));
    }

    public function test_notification_and_issuance_email_failures_are_attributed(): void
    {
        $service = app(AtlasFailedJobService::class);

        $this->assertSame('issuances', $service->moduleFor('App\\Jobs\\SendIssuanceRecipientEmail', $this->modules()));
        $this->assertSame('notifications', $service->moduleFor('App\\Notifications\\RequestStatusNotification', $this->modules()));
        $this->assertSame('notifications', $service->moduleFor('Illuminate\\Notifications\\Events\\BroadcastNotificationCreated', $this->modules()));
    }

    // ── failed-job attribution ────────────────────────────────────────────────

    private function failJob(string $displayName, string $queue = 'default', ?string $command = null): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'redis',
            'queue' => $queue,
            'payload' => json_encode(['displayName' => $displayName, 'data' => ['command' => $command ?? '']]),
            'exception' => 'boom',
            'failed_at' => now(),
        ]);
    }

    public function test_failed_jobs_are_attributed_by_class_not_by_queue(): void
    {
        $this->failJob('App\\Jobs\\Meetings\\TranscribeMeetingJob', 'bulk');
        $this->failJob('App\\Jobs\\Meetings\\GenerateMinutesJob', 'default');
        $this->failJob('App\\Jobs\\ProcessIssuanceRelease', 'bulk');
        $this->failJob('App\\Jobs\\SomethingNobodyOwns', 'default');

        $summary = app(AtlasFailedJobService::class)->summarize($this->modules());

        $this->assertSame(2, $summary['by_module']['meetings']);
        $this->assertSame(1, $summary['by_module']['issuances']);
        $this->assertSame(1, $summary['unattributed']);
        $this->assertSame(4, $summary['total']);
        $this->assertArrayHasKey('App\\Jobs\\SomethingNobodyOwns', $summary['unattributed_classes']);
        // the old behaviour put every default-queue failure on one module
        $this->assertArrayNotHasKey('km', $summary['by_module']);
    }

    public function test_failed_queued_mailables_are_attributed_by_the_mailable_class_inside_the_payload(): void
    {
        // Simulate the real shape: SendQueuedMailable carries the serialised mailable class name.
        $this->failJob('Illuminate\\Mail\\SendQueuedMailable', 'default', 'O:34:"Illuminate\\Mail\\SendQueuedMailable":1:{s:8:"mailable";O:26:"App\\Mail\\GatePassCreatedMail":0:{}}');

        $summary = app(AtlasFailedJobService::class)->summarize($this->modules());

        $this->assertSame(1, $summary['by_module']['gatepass'] ?? 0);
        $this->assertSame(0, $summary['unattributed']);
    }

    public function test_failed_jobs_degrade_only_the_owning_module(): void
    {
        $this->failJob('App\\Jobs\\Sos\\NotifySosResponders');
        Cache::flush();

        $modules = collect(app(AtlasModuleHealthService::class)->getAllModuleHealth())->keyBy('key');

        $this->assertSame(1, $modules['sos']['failed_jobs_count']);
        $this->assertSame('degraded', $modules['sos']['health_status']);
        $this->assertSame(0, $modules['meetings']['failed_jobs_count']);
        $this->assertNotSame('degraded', $modules['meetings']['health_status']);
    }

    public function test_a_missing_failed_jobs_table_does_not_break_the_monitor(): void
    {
        // DDL cannot be rolled back by RefreshDatabase, so put the table back exactly as it was afterwards.
        $create = DB::selectOne('SHOW CREATE TABLE failed_jobs')->{'Create Table'};
        Schema::drop('failed_jobs');

        try {
            Cache::flush();
            $summary = app(AtlasFailedJobService::class)->summarize($this->modules());

            $this->assertSame(0, $summary['total']);
            $this->assertNotEmpty(app(AtlasModuleHealthService::class)->getAllModuleHealth());
        } finally {
            DB::statement($create);
        }
    }

    // ── shared system-wide metrics ────────────────────────────────────────────

    public function test_system_wide_metrics_are_computed_once_and_shared_by_every_module(): void
    {
        Cache::flush();
        $health = app(AtlasModuleHealthService::class)->getAllModuleHealth();
        $metrics = app(AtlasMetricsService::class);

        $heavy = 0;
        DB::listen(function ($q) use (&$heavy) {
            if (preg_match('/from `(audit_logs|notifications|sessions)`/i', $q->sql)) {
                $heavy++;
            }
        });

        $metrics->getModuleMetrics($health[0]);
        $afterFirst = $heavy;
        $this->assertGreaterThan(0, $afterFirst, 'the first module should have computed the shared snapshot');

        foreach (array_slice($health, 1, 10) as $module) {
            $metrics->getModuleMetrics($module);
        }
        $this->assertSame($afterFirst, $heavy, 'other modules must reuse the shared snapshot instead of re-scanning audit_logs / notifications / sessions');
    }

    public function test_the_warm_command_refreshes_the_shared_snapshot(): void
    {
        Cache::flush();
        $this->artisan('atlas:modules:warm-metrics')->assertSuccessful();

        $this->assertTrue(Cache::has('atlas.metrics.global'));
        $this->assertTrue(Cache::has('atlas.failed_jobs.summary'));
        $this->assertInstanceOf(WarmAtlasModuleMetrics::class, $this->app->make(WarmAtlasModuleMetrics::class));
    }

    // ── the monitor itself ────────────────────────────────────────────────────

    private function monitorAdmin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    public function test_every_module_card_opens_with_a_complete_metrics_payload(): void
    {
        Cache::flush();
        $admin = $this->monitorAdmin();

        $index = $this->actingAs($admin)->get(route('atlas.modules.index'))->assertOk();
        $this->assertSame(count($this->modules()), count($index->viewData('page')['props']['modules']));

        foreach ($this->modules() as $m) {
            $res = $this->actingAs($admin)->getJson(route('atlas.modules.metrics', ['key' => $m['key']]))->assertOk();
            foreach (['dau', 'wau', 'mau', 'transactions_7d'] as $k) {
                $res->assertJsonPath("metrics.usage.{$k}.real", true);
            }
            foreach (['pending_approvals', 'queue_backlog', 'notifications_sent_7d', 'notifications_unread', 'sla_compliance'] as $k) {
                $this->assertNotNull($res->json("metrics.operational.{$k}"), "{$m['key']}: operational.{$k} missing — the detail modal would not render");
            }
            $this->assertNotNull($res->json('maturity.overall'));
            $this->assertNotEmpty($res->json('dimensions'));
        }
    }

    public function test_the_summary_reports_failed_jobs_that_belong_to_no_module(): void
    {
        $this->failJob('App\\Jobs\\SomethingNobodyOwns');
        Cache::flush();

        $props = $this->actingAs($this->monitorAdmin())->get(route('atlas.modules.index'))->viewData('page')['props'];

        $this->assertSame(1, $props['summary']['unattributed_failed_jobs']['count']);
    }
}
