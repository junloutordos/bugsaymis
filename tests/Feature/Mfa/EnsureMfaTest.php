<?php

namespace Tests\Feature\Mfa;

use App\Http\Middleware\EnsureMfa;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class EnsureMfaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth'])->get('/__mfa_probe', fn () => response('probe-ok'))->name('mfa_probe');
    }

    private function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    private function enrolled(array $attrs = []): User
    {
        $user = $this->employee($attrs);
        $user->forceFill(['two_factor_secret' => (new Google2FA())->generateSecretKey(32), 'two_factor_confirmed_at' => now()])->save();

        return $user->fresh();
    }

    private function codeFor(User $user, int $offset = 0): string
    {
        $g = new Google2FA();

        return $g->oathTotp($user->two_factor_secret, $g->getTimestamp() + $offset);
    }

    private function enforce(): void
    {
        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), User::factory()->create());
    }

    public function test_unenrolled_user_passes_when_voluntary(): void
    {
        $this->actingAs($this->employee())->get('/__mfa_probe')->assertOk()->assertSee('probe-ok');
    }

    public function test_enrolled_user_without_verified_session_is_redirected_to_challenge(): void
    {
        $this->actingAs($this->enrolled())->get('/__mfa_probe')->assertRedirect(route('mfa.challenge'));
    }

    public function test_verified_session_passes(): void
    {
        $this->actingAs($this->enrolled())->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->get('/__mfa_probe')->assertOk();
    }

    public function test_inertia_requests_get_a_location_redirect_and_json_requests_a_401(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->get('/__mfa_probe', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('mfa.challenge'));

        $this->actingAs($user)->getJson('/__mfa_probe')
            ->assertStatus(401)->assertJson(['mfa_required' => true]);
    }

    public function test_valid_code_sets_the_session_then_the_trust_screen_returns_to_the_intended_page(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->get('/__mfa_probe')->assertRedirect(route('mfa.challenge'));

        $this->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])
            ->assertOk()->assertJson(['ok' => true, 'redirect' => route('mfa.trust')]);

        $this->postJson(route('mfa.trust.skip'))->assertOk()->assertJson(['redirect' => url('/__mfa_probe')]);
        $this->get('/__mfa_probe')->assertOk();
    }

    public function test_invalid_code_returns_422_and_does_not_verify(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->postJson(route('mfa.challenge.verify'), ['code' => '000000'])
            ->assertStatus(422)->assertJsonPath('reason', 'invalid');

        $this->get('/__mfa_probe')->assertRedirect(route('mfa.challenge'));
    }

    public function test_locked_user_gets_429_with_retry_after(): void
    {
        $user = $this->enrolled();
        $this->actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('mfa.challenge.verify'), ['code' => '000000'])->assertStatus(422);
        }

        $this->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])
            ->assertStatus(429)->assertJsonPath('reason', 'locked')->assertJsonStructure(['retry_after']);
    }

    public function test_trusted_device_cookie_skips_the_challenge(): void
    {
        $user = $this->enrolled();
        $cookie = app(TrustedDeviceService::class)->trust($user, Request::create('/'));

        $this->actingAs($user)->withCookie(TrustedDeviceService::COOKIE, $cookie->getValue())
            ->get('/__mfa_probe')->assertOk();
    }

    public function test_correct_code_sends_the_person_to_the_trust_screen_without_a_cookie(): void
    {
        $user = $this->enrolled();

        $response = $this->actingAs($user)->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])
            ->assertOk()->assertJson(['ok' => true, 'redirect' => route('mfa.trust')]);

        $response->assertCookieMissing(TrustedDeviceService::COOKIE);
        $this->assertDatabaseCount('mfa_trusted_devices', 0);
    }

    public function test_trusting_the_browser_sets_the_cookie_and_returns_to_the_intended_page(): void
    {
        $user = $this->enrolled();
        $this->actingAs($user)->withSession(['url.intended' => url('/somewhere')])
            ->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])->assertOk();

        $this->get(route('mfa.trust'))->assertOk();
        $response = $this->postJson(route('mfa.trust.store'))->assertOk()->assertJson(['redirect' => url('/somewhere')]);

        $response->assertCookie(TrustedDeviceService::COOKIE);
        $this->assertDatabaseCount('mfa_trusted_devices', 1);
    }

    public function test_not_now_sets_no_cookie_and_the_screen_does_not_come_back(): void
    {
        $user = $this->enrolled();
        $this->actingAs($user)->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])->assertOk();

        $this->postJson(route('mfa.trust.skip'))->assertOk()->assertCookieMissing(TrustedDeviceService::COOKIE);
        $this->assertDatabaseCount('mfa_trusted_devices', 0);
        $this->get(route('mfa.trust'))->assertRedirect();
    }

    public function test_trust_endpoint_is_refused_without_a_verified_session(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->postJson(route('mfa.trust.store'))->assertStatus(401);
        $this->assertDatabaseCount('mfa_trusted_devices', 0);
    }

    public function test_trust_endpoint_is_refused_when_no_prompt_is_pending(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->withSession([
            EnsureMfa::SESSION_VERIFIED => now()->toIso8601String(),
            EnsureMfa::SESSION_FRESH => now()->toIso8601String(),
        ])->postJson(route('mfa.trust.store'))->assertStatus(403);
        $this->assertDatabaseCount('mfa_trusted_devices', 0);
    }

    public function test_trust_endpoint_is_refused_when_the_code_was_entered_long_ago(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->withSession([
            EnsureMfa::SESSION_VERIFIED => now()->toIso8601String(),
            EnsureMfa::SESSION_FRESH => now()->subMinutes(30)->toIso8601String(),
            'mfa_trust_prompt' => true,
        ])->postJson(route('mfa.trust.store'))->assertStatus(403);
        $this->assertDatabaseCount('mfa_trusted_devices', 0);
    }

    public function test_enforced_unenrolled_user_is_redirected_to_setup(): void
    {
        $this->enforce();

        $this->actingAs($this->employee())->get('/__mfa_probe')->assertRedirect(route('mfa.setup'));
    }

    public function test_remember_me_user_is_challenged_on_enforcement_day(): void
    {
        // Authenticated by a remember-me recaller: no mfa_verified_at in the fresh session.
        $user = $this->enrolled();
        $this->enforce();

        $this->actingAs($user)->get('/__mfa_probe')->assertRedirect(route('mfa.challenge'));
    }

    public function test_exempt_unenrolled_user_passes_when_enforced(): void
    {
        $this->enforce();
        $user = $this->employee();
        app(MfaPolicy::class)->grantExemption($user, 'Waiting on a smartphone', now()->addDays(20), User::factory()->create());

        $this->actingAs($user->fresh())->get('/__mfa_probe')->assertOk();
    }

    public function test_student_account_is_never_challenged_or_forced(): void
    {
        $this->enforce();
        $student = User::factory()->create(['account_type' => 'student', 'status' => 'active']);

        $this->actingAs($student)->get('/__mfa_probe')->assertOk();
    }

    public function test_pending_users_can_still_reach_the_challenge_page_and_log_out(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->get(route('mfa.challenge'))->assertOk();
        $this->actingAs($user)->post(route('logout'))->assertRedirect('/');
    }

    public function test_challenge_page_sends_verified_or_unenrolled_users_onward(): void
    {
        $this->actingAs($this->employee())->get(route('mfa.challenge'))->assertRedirect(route('dashboard'));
    }

    public function test_impersonating_admin_is_not_challenged_as_the_target(): void
    {
        $target = $this->enrolled();
        $this->enforce();

        $impersonation = Mockery::mock(ImpersonationService::class);
        $impersonation->shouldReceive('isActive')->andReturn(true);
        $impersonation->shouldReceive('isImpersonatingEmployee')->andReturn(true);
        $middleware = new EnsureMfa($impersonation, app(MfaPolicy::class), app(TrustedDeviceService::class));

        $request = Request::create('/__mfa_probe');
        $request->setUserResolver(fn () => $target);
        $request->setRouteResolver(fn () => Route::getRoutes()->getByName('mfa_probe'));
        $request->setLaravelSession(app('session.store'));

        $response = $middleware->handle($request, fn () => response('through'));

        $this->assertSame('through', $response->getContent());
    }

    public function test_deactivated_user_cannot_complete_the_challenge(): void
    {
        $user = $this->enrolled(['status' => 'inactive']);

        $this->actingAs($user)->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])
            ->assertStatus(403);

        $this->assertGuest();
    }

    public function test_recovery_code_completes_the_challenge_once(): void
    {
        $user = $this->employee();
        $setup = app(MfaService::class)->beginEnrollment($user);
        $codes = app(MfaService::class)->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        $this->actingAs($user->fresh())->postJson(route('mfa.challenge.recovery'), ['recovery_code' => $codes[0]])
            ->assertOk()->assertJson(['ok' => true]);

        $this->flushSession();
        $this->actingAs($user->fresh())->postJson(route('mfa.challenge.recovery'), ['recovery_code' => $codes[0]])
            ->assertStatus(422);
    }

    public function test_google_callback_clears_a_stale_verified_flag(): void
    {
        $user = User::factory()->create(['email' => 'emp@crc.pshs.edu.ph', 'account_type' => 'employee', 'status' => 'active']);
        $googleUser = (new SocialiteUser())->map(['id' => '1', 'name' => 'Emp', 'email' => 'emp@crc.pshs.edu.ph']);
        $googleUser->user = ['email' => 'emp@crc.pshs.edu.ph', 'email_verified' => true];
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($googleUser);
        $factory = Mockery::mock(SocialiteFactory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        $this->app->instance(SocialiteFactory::class, $factory);

        $this->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()])
            ->get(route('auth.google.callback'))->assertRedirect();

        $this->assertNull(session('mfa_verified_at'));
        $this->assertNull(session('mfa_fresh_at'));
        $this->assertAuthenticatedAs($user);
    }
}
