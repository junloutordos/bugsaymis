<?php

namespace Tests\Feature\SystemSettings;

use App\Http\Middleware\ApplySecuritySettings;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Middleware\EnsureMfa;
use App\Http\Middleware\EnsureNotSuspended;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Mfa\MfaService;
use App\Services\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecuritySettingsTest extends TestCase
{
    use RefreshDatabase;

    private const STAMP = 'last_activity_at';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        Route::middleware(['web'])->get('/__sec_session', function () {
            $handler = app('session')->driver()->getHandler();
            $minutes = (fn () => $this->minutes)->call($handler);

            return response()->json([
                'config' => config('session.lifetime'),
                'handler_minutes' => $minutes,
                'marker' => session('marker'),
            ]);
        });
        Route::middleware(['web', 'auth'])->match(['GET', 'POST'], '/__sec_probe', fn () => response('probe-ok'))->name('sec_probe');
        Route::middleware(['web', 'auth', 'mfa.fresh'])->post('/__sec_fresh', fn () => response('fresh-ok'));
        Route::middleware(['api', 'auth:sanctum'])->get('/api/__sec_probe', fn () => response()->json(['ok' => true]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Raw rows, bypassing validation, so invalid values can be stored as a hand edit would. */
    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            SystemSetting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'security']);
        }
        // The write's audit listener resolves the auth guard, which builds the session store early; a real request
        // reaches the middleware with none built, so start from that state.
        $this->resetSessionLayer();
    }

    private function employee(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        return $user->fresh();
    }

    private function enrolled(): User
    {
        $user = $this->employee();
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    private function recallerName(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    // ---- Session lifetime ----------------------------------------------------------------------------------------

    public function test_session_lifetime_override_applied(): void
    {
        Carbon::setTestNow('2026-11-21 08:00:00');
        config(['session.driver' => 'database', 'session.lifetime' => 120]);
        $this->settings(['security.session_lifetime_minutes' => 45]);
        $this->assertSame([], app('session')->getDrivers(), 'precondition: no session store built before the request');

        $response = $this->get('/__sec_session')->assertOk()
            ->assertJson(['config' => 45, 'handler_minutes' => 45]);

        $cookie = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->assertSame(Carbon::now()->addMinutes(45)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_shortened_lifetime_expires_an_older_database_session(): void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 120]);
        $id = str_repeat('a', 40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => null, 'ip_address' => '127.0.0.1', 'user_agent' => 'test',
            'payload' => base64_encode(serialize(['marker' => 'still-here', '_token' => str_repeat('t', 40)])),
            'last_activity' => Carbon::now()->subMinutes(30)->getTimestamp(),
        ]);

        // 30 minutes idle is within the default 120.
        $this->withCookie(config('session.cookie'), $id)->get('/__sec_session')->assertJson(['marker' => 'still-here']);

        DB::table('sessions')->where('id', $id)->update(['last_activity' => Carbon::now()->subMinutes(30)->getTimestamp()]);
        $this->settings(['security.session_lifetime_minutes' => 15]);
        $this->resetSessionLayer();

        $this->withCookie(config('session.cookie'), $id)->get('/__sec_session')->assertJson(['marker' => null, 'handler_minutes' => 15]);
    }

    public function test_invalid_or_missing_setting_leaves_config_untouched(): void
    {
        config(['session.lifetime' => 120]);
        $this->get('/__sec_session')->assertJson(['config' => 120, 'handler_minutes' => 120]);

        foreach (['abc', 0, -5, null, [30]] as $bad) {
            $this->settings(['security.session_lifetime_minutes' => $bad]);
            $this->resetSessionLayer();
            config(['session.lifetime' => 120]);
            $this->get('/__sec_session')->assertJson(['config' => 120, 'handler_minutes' => 120]);
        }
    }

    public function test_out_of_range_lifetime_is_clamped(): void
    {
        $this->settings(['security.session_lifetime_minutes' => 5]);
        $this->get('/__sec_session')->assertJson(['config' => 15, 'handler_minutes' => 15]);

        $this->settings(['security.session_lifetime_minutes' => 99999]);
        $this->resetSessionLayer();
        $this->get('/__sec_session')->assertJson(['config' => 1440, 'handler_minutes' => 1440]);
    }

    public function test_middleware_order_is_as_designed(): void
    {
        $router = app('router');
        $router->getRoutes()->refreshNameLookups();
        $web =$router->gatherRouteMiddleware($router->getRoutes()->getByName('sec_probe'));
        $at = fn (string $class) => array_search($class, $web, true);

        $this->assertNotFalse($at(ApplySecuritySettings::class));
        $this->assertNotFalse($at(EnforceIdleTimeout::class));
        $this->assertLessThan($at(StartSession::class), $at(ApplySecuritySettings::class), 'lifetime override must run before StartSession');
        $this->assertGreaterThan($at(StartSession::class), $at(EnforceIdleTimeout::class), 'idle check needs the started session');
        $this->assertLessThan($at(EnsureNotSuspended::class), $at(EnforceIdleTimeout::class));
        $this->assertLessThan($at(EnsureMfa::class), $at(EnforceIdleTimeout::class), 'an idle session is signed out before any MFA redirect');

        $api = $router->gatherRouteMiddleware(collect($router->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/__sec_probe'));
        $this->assertNotContains(ApplySecuritySettings::class, $api);
        $this->assertNotContains(EnforceIdleTimeout::class, $api);
    }

    // ---- Idle timeout --------------------------------------------------------------------------------------------

    public function test_idle_timeout_logs_out_after_limit(): void
    {
        $this->settings(['security.idle_timeout_minutes' => 30]);
        $user = $this->employee();
        $user->forceFill(['remember_token' => 'old-token'])->save();

        $response = $this->actingAs($user)
            ->withSession([self::STAMP => Carbon::now()->subMinutes(31)->getTimestamp()])
            ->withCookie($this->recallerName(), $user->id.'|old-token|'.$user->password)
            ->get('/__sec_probe');

        $response->assertRedirect(route('login'))
            ->assertSessionHas('warning', 'You were signed out after 30 minutes of inactivity.')
            ->assertCookieExpired($this->recallerName());
        $this->assertGuest('web');
        $this->assertNotSame('old-token', $user->fresh()->remember_token);
    }

    public function test_idle_timeout_null_never_logs_out(): void
    {
        $user = $this->employee();

        $this->actingAs($user)->withSession([self::STAMP => Carbon::now()->subDays(3)->getTimestamp()])
            ->get('/__sec_probe')->assertOk()->assertSee('probe-ok')
            ->assertSessionMissing(self::STAMP); // a stamp left from an earlier enabled period is dropped
        $this->assertAuthenticatedAs($user);

        // Disabled: the middleware writes nothing.
        $this->flushSession();
        $this->actingAs($user)->get('/__sec_probe')->assertOk()->assertSessionMissing(self::STAMP);
    }

    public function test_activity_within_limit_refreshes_timer(): void
    {
        Carbon::setTestNow('2026-11-21 08:00:00');
        $this->settings(['security.idle_timeout_minutes' => 30]);
        $this->actingAs($this->employee());

        $this->get('/__sec_probe')->assertOk()->assertSessionHas(self::STAMP, Carbon::now()->getTimestamp());

        Carbon::setTestNow(Carbon::now()->addMinutes(20));
        $this->get('/__sec_probe')->assertOk()->assertSessionHas(self::STAMP, Carbon::now()->getTimestamp());

        Carbon::setTestNow(Carbon::now()->addMinutes(20)); // 40 since sign-in, 20 since last activity
        $this->get('/__sec_probe')->assertOk();

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $this->get('/__sec_probe')->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_reenabling_idle_timeout_does_not_sign_out_active_users(): void
    {
        $user = $this->employee();

        // Stamp left over from an earlier enabled period; the setting is now off for one request.
        $this->actingAs($user)->withSession([self::STAMP => Carbon::now()->subDays(3)->getTimestamp()])
            ->get('/__sec_probe')->assertOk();

        // Re-enable without resetting the session (same live session, as in production).
        SystemSetting::updateOrCreate(['key' => 'security.idle_timeout_minutes'], ['value' => 30, 'group' => 'security']);
        Cache::flush();
        $this->app->forgetInstance(SystemSettings::class);

        $this->get('/__sec_probe')->assertOk()->assertSessionHas(self::STAMP, Carbon::now()->getTimestamp());
        $this->assertAuthenticatedAs($user);
    }

    public function test_remember_cookie_return_after_session_loss_stays_signed_in(): void
    {
        // Idle limit <= lifetime: a lost session (Redis failover, flush, expiry) sends people back through the remember
        // cookie with no stamp. That return is not evidence of idleness; the session is stamped and continues.
        config(['session.lifetime' => 120]);
        $this->settings(['security.idle_timeout_minutes' => 30]);
        $user = $this->employee();
        $user->forceFill(['remember_token' => 'tok-1'])->save();

        $response = $this->withCookie($this->recallerName(), $user->id.'|tok-1|'.$user->password)
            ->get('/__sec_probe')->assertOk()->assertSee('probe-ok')
            ->assertSessionHas(self::STAMP, Carbon::now()->getTimestamp());
        $this->assertNull($response->getCookie($this->recallerName(), false), 'remember cookie must not be forgotten');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('tok-1', $user->fresh()->remember_token);
    }

    public function test_remember_cookie_return_passes_when_idle_limit_exceeds_lifetime(): void
    {
        config(['session.lifetime' => 120]);
        $this->settings(['security.idle_timeout_minutes' => 240]);
        $user = $this->employee();
        $user->forceFill(['remember_token' => 'tok-2'])->save();

        $this->withCookie($this->recallerName(), $user->id.'|tok-2|'.$user->password)
            ->get('/__sec_probe')->assertOk()->assertSessionHas(self::STAMP);
        $this->assertAuthenticatedAs($user);
    }

    public function test_idle_timeout_does_not_apply_to_api_sanctum_tokens(): void
    {
        $this->settings(['security.idle_timeout_minutes' => 5, 'security.session_lifetime_minutes' => 15]);
        $user = $this->employee();
        $token = $user->createToken('device')->plainTextToken;

        $this->withToken($token)->getJson('/api/__sec_probe')->assertOk();
        $this->travel(3)->hours();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/__sec_probe')->assertOk()->assertJson(['ok' => true]);
    }

    public function test_mfa_fresh_window_unchanged(): void
    {
        $this->settings(['security.idle_timeout_minutes' => 30]);
        $user = $this->enrolled();

        $this->actingAs($user)->withSession([
            EnsureMfa::SESSION_VERIFIED => now()->toIso8601String(),
            EnsureMfa::SESSION_FRESH => now()->subMinutes(2)->toIso8601String(),
        ])->postJson('/__sec_fresh')->assertOk()->assertSee('fresh-ok');

        // Step-up goes stale after mfa.step_up_minutes even though the session is active (not idle).
        $this->travel(11)->minutes();
        $this->postJson('/__sec_fresh')->assertStatus(428)->assertJson(['mfa_step_up' => true]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_logout_route_and_login_page_reachable_when_idle_expired(): void
    {
        $this->settings(['security.idle_timeout_minutes' => 30]);
        $user = $this->employee();
        $stale = [self::STAMP => Carbon::now()->subHour()->getTimestamp()];

        $this->actingAs($user)->withSession($stale)->post(route('logout'))->assertRedirect();
        $this->assertGuest('web');

        $this->actingAs($user)->withSession($stale)->followingRedirects()->get(route('login'))->assertOk();
        $this->assertGuest('web');
    }

    public function test_idle_timeout_inertia_xhr_gets_location_response(): void
    {
        $this->settings(['security.idle_timeout_minutes' => 30]);

        $this->actingAs($this->employee())
            ->withSession([self::STAMP => Carbon::now()->subMinutes(45)->getTimestamp()])
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post('/__sec_probe')
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('login'));
        $this->assertGuest('web');
    }

    public function test_idle_timeout_json_gets_401(): void
    {
        $this->settings(['security.idle_timeout_minutes' => 30]);

        $this->actingAs($this->employee())
            ->withSession([self::STAMP => Carbon::now()->subMinutes(45)->getTimestamp()])
            ->postJson('/__sec_probe')
            ->assertStatus(401)
            ->assertJson(['idle_timeout' => true, 'redirect' => route('login')]);
        $this->assertGuest('web');
    }

    /** Drop resolved session drivers, guards and cached settings so the next request builds them again (as a new PHP-FPM request would). */
    private function resetSessionLayer(): void
    {
        Cache::flush();
        $this->app->forgetInstance(SystemSettings::class);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
    }
}
