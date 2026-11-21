<?php

namespace Tests\Feature\SystemSettings;

use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class SystemSettingsServiceTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): SystemSettings
    {
        return app(SystemSettings::class);
    }

    private function admin(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    public function test_get_returns_default_when_row_missing(): void
    {
        $this->assertFalse($this->svc()->get('maintenance.enabled'));
        $this->assertSame('info', $this->svc()->get('banner.level'));
        $this->assertTrue($this->svc()->get('notifications.email_enabled'));
        $this->assertSame([], $this->svc()->get('maintenance.bypass_user_ids'));
        $this->assertNull($this->svc()->get('banner.text'));
    }

    public function test_session_lifetime_default_follows_config_at_read_time(): void
    {
        config(['session.lifetime' => 77]);
        $this->assertSame(77, $this->svc()->get('security.session_lifetime_minutes'));
    }

    public function test_unknown_key_get_null_and_set_throws(): void
    {
        $this->assertNull($this->svc()->get('nope.nothing'));
        $this->expectException(InvalidArgumentException::class);
        $this->svc()->set('nope.nothing', 1, $this->admin());
    }

    public function test_set_persists_and_busts_cache(): void
    {
        $this->assertSame('info', $this->svc()->get('banner.level')); // primes cache
        $this->svc()->set('banner.level', 'warning', $this->admin());

        $this->assertSame('warning', $this->svc()->get('banner.level'));
        $this->assertDatabaseHas('system_settings', ['key' => 'banner.level', 'group' => 'banner']);
    }

    public function test_set_rejects_invalid_value(): void
    {
        $this->expectException(ValidationException::class);
        try {
            $this->svc()->set('banner.level', 'bogus', $this->admin());
        } finally {
            $this->assertSame(0, SystemSetting::count());
            $this->assertSame(0, AuditLog::where('action', 'system_setting.updated')->count());
        }
    }

    public function test_invalid_values_rejected_per_type(): void
    {
        $cases = [
            ['maintenance.enabled', 'maybe'],
            ['maintenance.message', ['x']],
            ['maintenance.ends_at', 'not a date'],
            ['maintenance.bypass_user_ids', ['abc']],
            ['maintenance.bypass_ips', ['not-an-ip']],
            ['security.idle_timeout_minutes', 'abc'],
            ['security.session_lifetime_minutes', 0],
        ];
        foreach ($cases as [$key, $value]) {
            try {
                $this->svc()->set($key, $value, $this->admin());
                $this->fail("Expected rejection for {$key}");
            } catch (ValidationException) {
                $this->assertDatabaseMissing('system_settings', ['key' => $key]);
            }
        }
    }

    public function test_set_writes_audit_with_old_and_new(): void
    {
        $admin = $this->admin();
        $this->svc()->set('banner.level', 'warning', $admin);
        $this->svc()->set('banner.level', 'danger', $admin);

        $log = AuditLog::where('action', 'system_setting.updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('warning', $log->old_values['value']);
        $this->assertSame('danger', $log->new_values['value']);
        $this->assertSame('banner.level', $log->new_values['key']);
        $this->assertSame('banner.level', $log->old_values['key']);
        $this->assertSame($admin->id, SystemSetting::find('banner.level')->updated_by);
    }

    public function test_falsy_values_round_trip(): void
    {
        $admin = $this->admin();
        $this->svc()->set('maintenance.enabled', true, $admin);
        $this->svc()->set('maintenance.enabled', false, $admin);
        $this->assertFalse($this->svc()->get('maintenance.enabled'));
        $this->assertFalse(SystemSetting::find('maintenance.enabled')->value);

        $this->svc()->set('notifications.email_enabled', false, $admin);
        $this->assertFalse($this->svc()->get('notifications.email_enabled'));

        $this->svc()->set('security.idle_timeout_minutes', 30, $admin);
        $this->svc()->set('security.idle_timeout_minutes', null, $admin);
        $this->assertNull($this->svc()->get('security.idle_timeout_minutes'));

        $this->svc()->set('banner.text', 'Hello', $admin);
        $this->svc()->set('banner.text', null, $admin);
        $this->assertNull($this->svc()->get('banner.text'));
    }

    public function test_zero_round_trips_where_allowed(): void
    {
        // idle timeout 0 is not allowed (min:5), so prove 0 survives storage via the model cast directly.
        SystemSetting::create(['key' => 'security.idle_timeout_minutes', 'group' => 'security', 'value' => 0]);
        $this->assertSame(0, $this->svc()->get('security.idle_timeout_minutes'));
    }

    public function test_array_values_round_trip(): void
    {
        $this->svc()->set('maintenance.bypass_user_ids', [3, 5], $this->admin());
        $this->assertSame([3, 5], $this->svc()->get('maintenance.bypass_user_ids'));
        $this->svc()->set('maintenance.bypass_ips', ['10.0.0.1'], $this->admin());
        $this->assertSame(['10.0.0.1'], $this->svc()->get('maintenance.bypass_ips'));
    }

    public function test_group_merges_defaults_with_stored_and_all_covers_everything(): void
    {
        $this->svc()->set('banner.text', 'Hi', $this->admin());
        $group = $this->svc()->group('banner');

        $this->assertSame(['banner.text', 'banner.level', 'banner.expires_at'], array_keys($group));
        $this->assertSame('Hi', $group['banner.text']);
        $this->assertSame('info', $group['banner.level']);

        $all = $this->svc()->all();
        $this->assertCount(count(config('system-settings.settings')), $all);
        $this->assertSame('Hi', $all['banner.text']);
    }

    public function test_get_survives_cache_failure(): void
    {
        $this->svc()->set('banner.level', 'warning', $this->admin());
        Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache down'));
        Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache down'));

        $this->assertSame('warning', $this->svc()->get('banner.level'));
        // set() must also survive a dead cache.
        $this->svc()->set('banner.level', 'danger', $this->admin());
        $this->assertSame('danger', $this->svc()->get('banner.level'));
    }

    public function test_get_survives_missing_table(): void
    {
        $schema = \Illuminate\Support\Facades\Schema::class;
        $schema::rename('system_settings', 'system_settings_gone');
        try {
            Cache::flush();
            $this->assertSame('info', $this->svc()->get('banner.level'));
            $this->assertFalse($this->svc()->maintenanceActive());
        } finally {
            $schema::rename('system_settings_gone', 'system_settings');
        }
    }

    public function test_maintenance_active_by_schedule_window(): void
    {
        $admin = $this->admin();
        $svc = $this->svc();
        $this->assertFalse($svc->maintenanceActive());

        Carbon::setTestNow('2026-12-01 12:00:00');
        $svc->set('maintenance.starts_at', '2026-12-01 10:00:00', $admin);
        $this->assertTrue($svc->maintenanceActive(), 'started, no end');

        $svc->set('maintenance.ends_at', '2026-12-01 14:00:00', $admin);
        $this->assertTrue($svc->maintenanceActive(), 'inside window');

        Carbon::setTestNow('2026-12-01 14:00:00');
        $this->assertFalse($svc->maintenanceActive(), 'ends_at passed');

        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->assertFalse($svc->maintenanceActive(), 'before start');

        $svc->set('maintenance.enabled', true, $admin);
        $this->assertTrue($svc->maintenanceActive(), 'enabled overrides window');

        Carbon::setTestNow();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
