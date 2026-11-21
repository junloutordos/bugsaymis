<?php

namespace Tests\Feature\SystemSettings;

use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettings;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class MaintenanceModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Route::middleware(['web', 'auth'])->get('/__maint_probe', fn () => response('probe-ok'))->name('maint_probe');
        Route::middleware(['web'])->get('/__maint_public', fn () => response('public-ok'))->name('maint_public');
        Route::middleware(['api', 'auth:sanctum'])->get('/api/__maint_probe', fn () => response()->json(['ok' => true]));
        // The real settings routes arrive in Task 7; the exemption is by path prefix.
        Route::middleware(['web'])->get('/admin/settings', fn () => response('settings-ok'));
        Route::middleware(['web'])->get('/admin/settings/maintenance', fn () => response('settings-sub-ok'));
    }

    /** Write raw rows (as the store would) and drop every cached copy so the next request sees them. */
    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            SystemSetting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => explode('.', $key)[0]]);
        }
        Cache::flush();
        $this->app->forgetInstance(SystemSettings::class);
    }

    private function on(array $extra = []): void
    {
        $this->settings(array_merge(['maintenance.enabled' => true, 'maintenance.message' => 'Upgrading the database.'], $extra));
    }

    private function employee(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        return $user->fresh();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    public function test_inactive_passes_through(): void
    {
        $this->actingAs($this->employee())->get('/__maint_probe')->assertOk()->assertSee('probe-ok');
        $this->get('/__maint_public')->assertOk();
    }

    public function test_active_blocks_regular_user_web_503(): void
    {
        $this->on();

        $this->actingAs($this->employee())->get('/__maint_probe')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '600')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Errors/Maintenance', false)
                ->where('message', 'Upgrading the database.')
                ->where('ends_at', null));
    }

    public function test_active_blocks_api_with_json_503_and_retry_after(): void
    {
        $ends = Carbon::now()->addMinutes(30);
        $this->on(['maintenance.ends_at' => $ends->toIso8601String()]);
        $user = $this->employee();
        $token = $user->createToken('test')->plainTextToken;

        $res = $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/__maint_probe')
            ->assertStatus(503)
            ->assertJson(['message' => 'Upgrading the database.', 'ends_at' => $ends->toIso8601String()]);
        $retry = (int) $res->headers->get('Retry-After');
        $this->assertGreaterThanOrEqual(1790, $retry);
        $this->assertLessThanOrEqual(1800, $retry);

        // expectsJson on a web route also gets JSON.
        $this->actingAs($user)->getJson('/__maint_probe')->assertStatus(503)->assertJsonStructure(['message', 'ends_at']);
    }

    public function test_api_guest_gets_503_not_401(): void
    {
        $this->on();
        $this->getJson('/api/__maint_probe')->assertStatus(503)->assertHeader('Retry-After', '600');
    }

    public function test_active_allows_administrator(): void
    {
        $this->on();
        $admin = $this->admin();

        $res = $this->actingAs($admin)->get('/__maint_probe');
        $this->assertNotSame(503, $res->status());

        $token = $admin->createToken('test')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/__maint_probe')->assertOk();
    }

    public function test_active_allows_bypass_user_and_ip(): void
    {
        $user = $this->employee();
        $this->on(['maintenance.bypass_user_ids' => [$user->id], 'maintenance.bypass_ips' => ['203.0.113.7']]);

        $this->actingAs($user)->get('/__maint_probe')->assertOk()->assertSee('probe-ok');

        $this->actingAs($this->employee())
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->get('/__maint_probe')->assertOk();

        $this->actingAs($this->employee())
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
            ->get('/__maint_probe')->assertStatus(503);
    }

    public function test_bypass_user_ids_stored_as_strings_still_match(): void
    {
        $user = $this->employee();
        $this->on(['maintenance.bypass_user_ids' => [(string) $user->id]]);

        $this->actingAs($user)->get('/__maint_probe')->assertOk();
    }

    public function test_cidr_bypass_ipv4(): void
    {
        $this->on(['maintenance.bypass_ips' => ['10.20.0.0/16']]);
        $user = $this->employee();

        $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '10.20.255.4'])->get('/__maint_probe')->assertOk();
        $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '10.21.0.1'])->get('/__maint_probe')->assertStatus(503);
    }

    public function test_cidr_bypass_ipv6(): void
    {
        $this->on(['maintenance.bypass_ips' => ['2001:db8:abcd::/48']]);
        $user = $this->employee();

        $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '2001:db8:abcd:12::1'])->get('/__maint_probe')->assertOk();
        $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '2001:db8:abce::1'])->get('/__maint_probe')->assertStatus(503);
    }

    public function test_health_and_iclock_exempt(): void
    {
        $this->on();

        $this->get('/health')->assertOk()->assertJson(['status' => 'ok']);

        $res = $this->get('/iclock/cdata?SN=UNKNOWN&options=all');
        $this->assertNotSame(503, $res->status());
        $res = $this->get('/iclock/getrequest?SN=UNKNOWN');
        $this->assertNotSame(503, $res->status());
    }

    public function test_admin_settings_routes_and_login_reachable_during_maintenance(): void
    {
        $this->on();

        $this->get('/admin/settings')->assertOk()->assertSee('settings-ok');
        $this->get('/admin/settings/maintenance')->assertOk();
        $this->get('/login')->assertOk();
        $this->assertNotSame(503, $this->get('/auth/google')->status());
        $this->assertNotSame(503, $this->get('/auth/google/callback')->status());

        $user = $this->employee();
        $this->assertNotSame(503, $this->actingAs($user)->get(route('mfa.challenge'))->status());
        $this->assertNotSame(503, $this->actingAs($user)->get(route('mfa.setup'))->status());
        $this->assertNotSame(503, $this->actingAs($user)->post(route('logout'))->status());
    }

    public function test_broadcasting_auth_not_exempt(): void
    {
        $this->on();
        $this->actingAs($this->employee())->postJson('/broadcasting/auth', ['channel_name' => 'private-x', 'socket_id' => '1.1'])
            ->assertStatus(503);
    }

    public function test_guest_on_normal_page_gets_503_not_login_redirect(): void
    {
        $this->on();

        $this->get('/__maint_probe')->assertStatus(503)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Errors/Maintenance', false));
        $this->get('/dashboard')->assertStatus(503);
        $this->get('/')->assertStatus(503);
    }

    public function test_non_admin_landing_after_login_sees_maintenance_page_not_a_loop(): void
    {
        $this->on();
        $user = $this->employee();

        // Signed in, hitting /login bounces to the dashboard (guest middleware) which renders the page; no loop.
        $this->actingAs($user)->get('/login')->assertRedirect();
        $this->actingAs($user)->get('/dashboard')->assertStatus(503)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Errors/Maintenance', false));
    }

    public function test_scheduled_window_blocks_and_expired_window_does_not(): void
    {
        $user = $this->employee();

        $this->settings([
            'maintenance.starts_at' => Carbon::now()->subMinutes(5)->toIso8601String(),
            'maintenance.ends_at' => Carbon::now()->addMinutes(10)->toIso8601String(),
        ]);
        $res = $this->actingAs($user)->get('/__maint_probe')->assertStatus(503);
        $retry = (int) $res->headers->get('Retry-After');
        $this->assertGreaterThanOrEqual(590, $retry);
        $this->assertLessThanOrEqual(600, $retry);

        $this->settings([
            'maintenance.starts_at' => Carbon::now()->subHours(2)->toIso8601String(),
            'maintenance.ends_at' => Carbon::now()->subHour()->toIso8601String(),
        ]);
        $this->actingAs($user)->get('/__maint_probe')->assertOk();
    }

    public function test_retry_after_falls_back_when_ends_at_is_past(): void
    {
        $this->on(['maintenance.ends_at' => Carbon::now()->subMinutes(3)->toIso8601String()]);

        $this->actingAs($this->employee())->get('/__maint_probe')->assertStatus(503)->assertHeader('Retry-After', '600');
    }

    public function test_inertia_xhr_gets_inertia_503(): void
    {
        $this->on();

        $res = $this->actingAs($this->employee())
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->get('/__maint_probe');

        $res->assertStatus(503)->assertHeader('X-Inertia', 'true');
        $this->assertSame('Errors/Maintenance', $res->json('component'));
        $this->assertSame('Upgrading the database.', $res->json('props.message'));
    }

    public function test_suspended_user_during_maintenance_does_not_500(): void
    {
        $this->on();
        $user = $this->employee();
        $user->forceFill(['suspended_at' => now(), 'suspension_reason' => 'Review'])->save();

        $status = $this->actingAs($user->fresh())->get('/__maint_probe')->status();
        $this->assertContains($status, [403, 503]);
    }

    public function test_admin_viewing_as_staff_is_not_blocked_and_can_leave(): void
    {
        $this->seed(ImpersonationPermissionSeeder::class);
        $admin = $this->admin();
        $target = $this->employee();

        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0001 repro'])
            ->assertOk();
        $this->assertAuthenticatedAs($target);

        $this->on();
        $this->app['auth']->forgetGuards();

        $this->assertNotSame(503, $this->get('/__maint_probe')->status());
        $this->assertNotSame(503, $this->post(route('impersonate.leave'))->status());
    }

    public function test_atlas_sentinel_device_api_exempt(): void
    {
        $this->on();

        // No device token: each route must reach its own auth (401/403/422), never the maintenance 503.
        $routes = [
            ['postJson', '/api/ict-agent/biometric-punches'],
            ['postJson', '/api/ict-agent/enroll'],
            ['postJson', '/api/ict-agent/checkin'],
            ['getJson', '/api/ict-agent/alerts'],
            ['postJson', '/api/ict-agent/security-incident'],
            ['postJson', '/api/ict-agent/remote-help'],
            ['postJson', '/api/ict-agent/backup/1/complete'],
        ];
        foreach ($routes as [$method, $uri]) {
            $this->assertNotSame(503, $this->{$method}($uri, [])->status(), $uri);
        }
    }

    public function test_ses_webhook_exempt(): void
    {
        $this->on();

        $res = $this->postJson('/api/webhooks/ses', ['Type' => 'SubscriptionConfirmation']);
        $this->assertNotSame(503, $res->status());
    }

    public function test_cf_connecting_ip_matching_bypass_passes(): void
    {
        $this->on(['maintenance.bypass_ips' => ['198.51.100.0/24']]);

        $this->actingAs($this->employee())
            ->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])
            ->withHeaders(['CF-Connecting-IP' => '198.51.100.20'])
            ->get('/__maint_probe')->assertOk();
    }

    public function test_cf_connecting_ip_not_matching_is_blocked(): void
    {
        $this->on(['maintenance.bypass_ips' => ['198.51.100.0/24']]);

        // REMOTE_ADDR matches, but the real client (CF header) does not.
        $this->actingAs($this->employee())
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->withHeaders(['CF-Connecting-IP' => '203.0.113.9'])
            ->get('/__maint_probe')->assertStatus(503);
    }

    public function test_spoofed_x_forwarded_for_does_not_bypass(): void
    {
        $this->on(['maintenance.bypass_ips' => ['198.51.100.20']]);
        $user = $this->employee();

        // With a (non-bypass) CF header.
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])
            ->withHeaders(['CF-Connecting-IP' => '203.0.113.9', 'X-Forwarded-For' => '198.51.100.20'])
            ->get('/__maint_probe')->assertStatus(503);

        // Without a CF header (trustProxies('*') would let $request->ip() follow this header).
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.20'])
            ->get('/__maint_probe')->assertStatus(503);
    }

    public function test_invalid_cf_header_and_missing_cf_header_fall_back_to_peer_address(): void
    {
        $this->on(['maintenance.bypass_ips' => ['198.51.100.20']]);
        $user = $this->employee();

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->get('/__maint_probe')->assertOk();

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->withHeaders(['CF-Connecting-IP' => 'not-an-ip'])
            ->get('/__maint_probe')->assertOk();
    }

    public function test_missing_settings_table_fails_open(): void
    {
        \Illuminate\Support\Facades\Schema::drop('system_settings');
        Cache::flush();
        $this->app->forgetInstance(SystemSettings::class);

        $this->actingAs($this->employee())->get('/__maint_probe')->assertOk();
    }
}
