<?php

namespace Tests\Feature\Mfa;

use App\Http\Middleware\EnsureMfa;
use App\Http\Middleware\RequireFreshMfa;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaResetService;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Fixes from the final whole-branch security review. */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private function employee(string $role = 'Faculty', bool $totp = false, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
        $user->roles()->attach(Role::firstOrCreate(['name' => $role]));
        if ($totp) {
            $mfa = app(MfaService::class);
            $setup = $mfa->beginEnrollment($user);
            $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        }

        return $user->fresh();
    }

    private function request(User $user, bool $verified, ?string $freshAt): Request
    {
        $request = Request::create('/anything', 'POST');
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(fn () => $user);
        $request->setRouteResolver(fn () => Route::getRoutes()->getByName('mfa_probe'));
        $session = app('session.store');
        $session->flush();
        if ($verified) {
            $session->put('mfa_verified_at', now()->toIso8601String());
        }
        if ($freshAt) {
            $session->put('mfa_fresh_at', $freshAt);
        }
        $request->setLaravelSession($session);

        return $request;
    }

    private function studentProxyMock(): ImpersonationService
    {
        $m = Mockery::mock(ImpersonationService::class);
        $m->shouldReceive('isActive')->andReturn(true);
        $m->shouldReceive('isImpersonatingEmployee')->andReturn(false);

        return $m;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth'])->get('/__rf_probe', fn () => response('probe-ok'))->name('mfa_probe');
        Route::middleware(['web', 'auth', 'mfa.fresh:role_ids'])->post('/__rf_roles', fn () => response('roles-ok'))->name('rf_roles');
        Route::middleware(['web', 'auth', 'mfa.fresh:role_ids'])->post('/__rf_roles/{id}', fn () => response('roles-ok'))->name('rf_roles_edit');
    }

    // ── Finding 5: the challenge page must not hand out account data ──

    public function test_the_challenge_page_shares_no_account_data_and_keeps_one_shot_prompts(): void
    {
        $user = $this->employee('Faculty', true, ['position' => 'Registrar of the Campus']);

        $response = $this->actingAs($user)->withSession(['prompt_signature_setup' => true])->get(route('mfa.challenge'));

        $response->assertOk()->assertInertia(fn ($p) => $p
            ->component('Auth/MfaChallenge')
            ->where('auth.user', null)
            ->where('promptSignatureSetup', false));
        $this->assertStringNotContainsString('Registrar of the Campus', json_encode($response->viewData('page')['props']));
        $this->assertTrue((bool) session('prompt_signature_setup'), 'the signature-setup prompt must survive until the real page');
    }

    // ── Finding 4: exemptions end when a guarded role is added ──

    public function test_an_exemption_does_not_survive_promotion_into_a_guarded_role(): void
    {
        $policy = app(MfaPolicy::class);
        $admin = $this->employee('Administrator');
        $policy->setEnforceAt(now()->subMinute(), $admin);
        $user = $this->employee('Faculty');
        $policy->grantExemption($user, 'Waiting for a smartphone', now()->addDays(60), $admin);
        $this->assertTrue($policy->isExempt($user->fresh()));
        $this->assertFalse($policy->mustEnroll($user->fresh()));

        $user->roles()->attach(Role::firstOrCreate(['name' => 'HR']));
        $promoted = $user->fresh();

        $this->assertFalse($policy->isExempt($promoted));
        $this->assertTrue($policy->mustEnroll($promoted));
    }

    // ── Finding 3: only an EMPLOYEE view-as switches the gate off ──

    public function test_a_student_proxy_does_not_switch_off_the_sign_in_gate(): void
    {
        $admin = $this->employee('Administrator', true);
        $middleware = new EnsureMfa($this->studentProxyMock(), app(MfaPolicy::class), app(TrustedDeviceService::class));

        $response = $middleware->handle($this->request($admin, false, null), fn () => response('through'));

        $this->assertNotSame('through', $response->getContent());
        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_a_student_proxy_does_not_switch_off_step_up(): void
    {
        $admin = $this->employee('Administrator', true);
        $middleware = new RequireFreshMfa($this->studentProxyMock(), app(MfaPolicy::class));

        $response = $middleware->handle($this->request($admin, true, now()->subHour()->toIso8601String()), fn () => response('through'));

        $this->assertSame(428, $response->getStatusCode());
    }

    public function test_signing_in_with_google_clears_any_leftover_view_as_state(): void
    {
        $user = $this->employee('Faculty', true, ['email' => 'emp@crc.pshs.edu.ph']);
        $googleUser = (new SocialiteUser())->map(['id' => '1', 'name' => 'Emp', 'email' => 'emp@crc.pshs.edu.ph']);
        $googleUser->user = ['email' => 'emp@crc.pshs.edu.ph', 'email_verified' => true];
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($googleUser);
        $factory = Mockery::mock(SocialiteFactory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        $this->app->instance(SocialiteFactory::class, $factory);

        // The view-as guard has its own tests; here we exercise only what the sign-in callback itself does with leftover state.
        $this->withoutMiddleware(\App\Http\Middleware\EnforceImpersonation::class)->withSession([
            ImpersonationService::KEY_IMPERSONATOR => 999,
            ImpersonationService::KEY_KIND => ImpersonationService::KIND_STUDENT,
            ImpersonationService::KEY_SESSION => 5,
            ImpersonationService::KEY_STUDENT_IMPERSONATOR => 999,
        ])->get(route('auth.google.callback'))->assertRedirect();

        $this->assertNull(session(ImpersonationService::KEY_IMPERSONATOR));
        $this->assertNull(session(ImpersonationService::KEY_KIND));
        $this->assertNull(session(ImpersonationService::KEY_STUDENT_IMPERSONATOR));
        $this->assertAuthenticatedAs($user);
    }

    // ── Finding 2: role changes need a fresh code on every route that can make them ──

    public function test_the_role_aware_step_up_only_asks_when_roles_are_being_changed(): void
    {
        $admin = $this->employee('Administrator', true);
        $stale = ['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->subHour()->toIso8601String()];

        $this->actingAs($admin)->withSession($stale)->postJson('/__rf_roles', ['name' => 'just a name edit'])->assertOk()->assertSee('roles-ok');
        // Creating someone with roles asks; creating with none does not.
        $this->postJson('/__rf_roles', ['role_ids' => [1]])->assertStatus(428)->assertJson(['mfa_step_up' => true]);
        $this->postJson('/__rf_roles', ['role_ids' => []])->assertOk();

        // Editing: resubmitting the SAME roles (a normal profile edit) does not ask; a different set does.
        $target = $this->employee('Faculty');
        $same = $target->roles()->pluck('roles.id')->all();
        $this->postJson('/__rf_roles/'.$target->id, ['role_ids' => $same, 'name' => 'edit'])->assertOk();
        $other = Role::firstOrCreate(['name' => 'HR'])->id;
        $this->postJson('/__rf_roles/'.$target->id, ['role_ids' => [...$same, $other]])->assertStatus(428);
    }

    public function test_every_route_that_can_change_roles_is_wired_for_step_up(): void
    {
        $roleAware = ['users.store', 'users.update', 'hr.employees.store'];
        $plain = ['roles.store', 'roles.update', 'roles.destroy', 'admin.rbac.delegations.store', 'admin.rbac.delegations.end'];

        foreach ($roleAware as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "$name does not exist");
            $this->assertContains('mfa.fresh:role_ids', $route->gatherMiddleware(), "$name can change roles but is not step-up protected");
        }
        foreach ($plain as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "$name does not exist");
            $this->assertContains('mfa.fresh', $route->gatherMiddleware(), "$name is missing mfa.fresh");
        }
    }

    // ── Findings 6, 7, 8 ──

    public function test_a_reset_rotates_the_remember_me_token(): void
    {
        Mail::fake();
        $target = $this->employee('Faculty', true);
        $target->forceFill(['remember_token' => 'old-token-value'])->save();

        app(MfaResetService::class)->reset($target, 'Lost phone, verified in person', $this->employee('Administrator'));

        $this->assertNotSame('old-token-value', $target->fresh()->remember_token);
        $this->assertNotEmpty($target->fresh()->remember_token);
    }

    public function test_second_factor_screens_are_blocked_while_viewing_as_someone(): void
    {
        $blocked = config('impersonation.blocked_routes');

        foreach (['mfa.setup.begin', 'mfa.setup.confirm', 'mfa.recovery.regenerate', 'mfa.devices.destroy', 'mfa.devices.revoke-all',
            'mfa.passkeys.options', 'mfa.passkeys.store', 'mfa.passkeys.update', 'mfa.passkeys.destroy'] as $name) {
            $this->assertContains($name, $blocked, "$name must not run while viewing as someone");
            $this->assertNotNull(Route::getRoutes()->getByName($name), "$name does not exist");
        }
    }

    public function test_getting_new_recovery_codes_signs_out_trusted_browsers(): void
    {
        $user = $this->employee('Faculty', true);
        app(TrustedDeviceService::class)->trust($user, Request::create('/'));
        $this->assertSame(1, \App\Models\MfaTrustedDevice::where('user_id', $user->id)->count());
        $g = new Google2FA();

        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()])
            ->postJson(route('mfa.recovery.regenerate'), ['code' => $g->oathTotp($user->two_factor_secret, $g->getTimestamp() + 1)])
            ->assertOk();

        $this->assertSame(0, \App\Models\MfaTrustedDevice::where('user_id', $user->id)->count());
    }
}
