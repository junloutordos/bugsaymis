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
            ['banner.level', 'danger'],
            ['security.session_lifetime_minutes', 14],
            ['security.session_lifetime_minutes', 1441],
            ['security.idle_timeout_minutes', 4],
            ['security.idle_timeout_minutes', 481],
            ['maintenance.bypass_ips', ['10.0.0.0/33']],
            ['maintenance.bypass_ips', ['2001:db8::/129']],
            ['maintenance.bypass_ips', ['10.0.0.0/']],
            ['maintenance.bypass_ips', ['']],
            ['maintenance.bypass_ips', ['   ']],
            ['maintenance.bypass_ips', ['10.0.0.1', '']],
            ['maintenance.bypass_ips', [null]],
            ['maintenance.bypass_ips', ['1.2.3.4/x']],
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
        $this->svc()->set('banner.level', 'critical', $admin);

        $log = AuditLog::where('action', 'system_setting.updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame(['banner.level' => 'warning'], $log->old_values);
        $this->assertSame(['banner.level' => 'critical'], $log->new_values);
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
        $this->svc()->set('banner.level', 'critical', $this->admin());
        $this->assertSame('critical', $this->svc()->get('banner.level'));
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

    public function test_boundary_values_accepted(): void
    {
        $admin = $this->admin();
        foreach ([['security.session_lifetime_minutes', 15], ['security.session_lifetime_minutes', 1440],
            ['security.idle_timeout_minutes', 5], ['security.idle_timeout_minutes', 480], ['banner.level', 'critical']] as [$k, $v]) {
            $this->svc()->set($k, $v, $admin);
            $this->assertSame($v, $this->svc()->get($k));
        }
    }

    public function test_bypass_ips_accept_ip_and_cidr_and_are_trimmed(): void
    {
        $this->svc()->set('maintenance.bypass_ips', [' 10.0.0.1 ', '10.0.0.0/24', '2001:db8::/32', '::1', '0.0.0.0/0'], $this->admin());
        $this->assertSame(['10.0.0.1', '10.0.0.0/24', '2001:db8::/32', '::1', '0.0.0.0/0'], $this->svc()->get('maintenance.bypass_ips'));
    }

    public function test_bypass_user_ids_are_cast_to_int(): void
    {
        $this->svc()->set('maintenance.bypass_user_ids', ['3', 5], $this->admin());
        $this->assertSame([3, 5], $this->svc()->get('maintenance.bypass_user_ids'));
    }

    public function test_second_get_in_request_makes_no_cache_or_db_queries(): void
    {
        $this->svc()->get('maintenance.enabled'); // primes memo
        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries) { $queries++; });
        Cache::spy();

        $this->svc()->get('maintenance.enabled');
        $this->svc()->maintenanceActive();
        $this->svc()->group('maintenance');

        $this->assertSame(0, $queries);
        Cache::shouldNotHaveReceived('remember');
    }

    public function test_set_flushes_memo_and_memo_expires(): void
    {
        $admin = $this->admin();
        $this->assertSame('info', $this->svc()->get('banner.level'));
        $this->svc()->set('banner.level', 'warning', $admin);
        $this->assertSame('warning', $this->svc()->get('banner.level'));

        // Out-of-band change is seen once the 5s memo expires.
        \Illuminate\Support\Facades\DB::table('system_settings')->where('key', 'banner.level')->update(['value' => json_encode('critical')]);
        Cache::forget('system_settings.group.banner');
        $this->assertSame('warning', $this->svc()->get('banner.level'));
        $ref = new \ReflectionProperty($this->svc(), 'memo');
        $memo = $ref->getValue($this->svc());
        $memo['banner']['at'] -= 6;
        $ref->setValue($this->svc(), $memo);
        $this->assertSame('critical', $this->svc()->get('banner.level'));
    }

    public function test_audit_presenter_shows_setting_label(): void
    {
        $this->svc()->set('banner.level', 'warning', $this->admin());
        $this->svc()->set('banner.level', 'critical', $this->admin());
        $log = AuditLog::where('action', 'system_setting.updated')->latest('id')->first();

        $rows = app(\App\Services\AuditLogPresenter::class)->changes($log)['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('Banner level', $rows[0]['field']);
        $this->assertSame('warning', $rows[0]['before']);
        $this->assertSame('critical', $rows[0]['after']);
    }

    public function test_blank_bypass_ip_items_are_rejected_and_nothing_written(): void
    {
        $admin = $this->admin();
        $this->svc()->set('maintenance.bypass_ips', ['10.0.0.9'], $admin);

        foreach ([[''], ['   '], ['10.0.0.1', ''], [null]] as $bad) {
            try {
                $this->svc()->set('maintenance.bypass_ips', $bad, $admin);
                $this->fail('Expected blank item rejection');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('value.' . (count($bad) - 1), $e->errors());
            }
        }

        // The previously stored valid list is untouched, and a valid list still saves.
        $this->assertSame(['10.0.0.9'], $this->svc()->get('maintenance.bypass_ips'));
        $this->svc()->set('maintenance.bypass_ips', ['10.0.0.1', '192.168.0.0/16'], $admin);
        $this->assertSame(['10.0.0.1', '192.168.0.0/16'], $this->svc()->get('maintenance.bypass_ips'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
