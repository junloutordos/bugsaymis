<?php

namespace Tests\Feature\Mfa;

use App\Mail\MfaResetMail;
use App\Models\MfaPasskey;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaCoverageService;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaResetService;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\VirtualAuthenticator;
use Tests\TestCase;

class PasskeyPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
        Route::middleware(['web', 'auth'])->get('/__pk_probe', fn () => response('probe-ok'))->name('pk_probe');
    }

    private function user(string $role = 'Faculty', bool $totp = true): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role]));
        if ($totp) {
            $mfa = app(MfaService::class);
            $setup = $mfa->beginEnrollment($user);
            $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        }

        return $user->fresh();
    }

    private function device(): VirtualAuthenticator
    {
        return new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
    }

    private function addPasskey(User $user): VirtualAuthenticator
    {
        $auth = $this->device();
        $service = app(PasskeyService::class);
        $service->register($user, $auth->createCredential($service->registrationOptions($user)), 'Laptop');

        return $auth;
    }

    private function verified(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    private function require(array $roles): void
    {
        config(['mfa.passkeys.required_roles' => $roles]);
    }

    public function test_nobody_is_required_by_default(): void
    {
        $admin = $this->user('Administrator');

        $this->assertSame([], config('mfa.passkeys.required_roles'));
        $this->assertFalse(app(MfaPolicy::class)->mustRegisterPasskey($admin));
    }

    public function test_required_roles_can_be_set_from_the_environment_without_a_deploy(): void
    {
        $config = require base_path('config/mfa.php');

        $this->assertSame([], $config['passkeys']['required_roles']);
        $this->assertStringContainsString('MFA_PASSKEY_REQUIRED_ROLES', file_get_contents(base_path('config/mfa.php')));
    }

    public function test_a_listed_role_without_a_passkey_must_register_one(): void
    {
        $this->require(['Administrator']);
        $policy = app(MfaPolicy::class);
        $admin = $this->user('Administrator');

        $this->assertTrue($policy->mustRegisterPasskey($admin));

        $this->addPasskey($admin);
        $this->assertFalse($policy->mustRegisterPasskey($admin->fresh()));
    }

    public function test_other_roles_the_flag_and_missing_totp_never_trigger_it(): void
    {
        $this->require(['Administrator']);
        $policy = app(MfaPolicy::class);

        $this->assertFalse($policy->mustRegisterPasskey($this->user('Faculty')));
        $this->assertFalse($policy->mustRegisterPasskey($this->user('Administrator', false)), 'TOTP comes first');

        config(['mfa.passkeys.enabled' => false]);
        $this->assertFalse(app(MfaPolicy::class)->mustRegisterPasskey($this->user('Administrator')));
    }

    public function test_a_required_user_is_sent_to_set_one_up_but_can_still_reach_the_way_out(): void
    {
        $this->require(['Administrator']);
        $admin = $this->user('Administrator');

        $this->verified($admin)->get('/__pk_probe')->assertRedirect(route('mfa.setup'));

        // The registration endpoints themselves must stay reachable, or they could never comply.
        $options = $this->postJson(route('mfa.passkeys.options'))->assertOk()->json();
        $this->postJson(route('mfa.passkeys.store'), ['credential' => $this->device()->createCredential($options), 'name' => 'Admin laptop'])->assertOk();

        $this->get('/__pk_probe')->assertOk()->assertSee('probe-ok');
    }

    public function test_the_setup_page_shows_passkey_mode_for_a_required_user_only(): void
    {
        $this->require(['Administrator']);
        $admin = $this->user('Administrator');

        $this->verified($admin)->get(route('mfa.setup'))
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/MfaSetup')->where('mode', 'passkey')->where('passkeysEnabled', true));

        $this->verified($this->user('Faculty'))->get(route('mfa.setup'))->assertRedirect(route('dashboard'));
    }

    public function test_an_admin_reset_removes_passkeys_too(): void
    {
        Mail::fake();
        $target = $this->user('Faculty');
        $this->addPasskey($target);
        $this->assertSame(1, MfaPasskey::count());

        app(MfaResetService::class)->reset($target, 'Lost both devices', $this->user('Administrator'));

        $this->assertSame(0, MfaPasskey::count());
        $this->assertFalse($target->fresh()->hasMfaEnabled());
        Mail::assertSent(MfaResetMail::class);
    }

    public function test_the_coverage_summary_counts_people_with_a_passkey(): void
    {
        $a = $this->user('Faculty');
        $this->addPasskey($a);
        $this->addPasskey($a);
        $this->addPasskey($this->user('Faculty'));
        $this->user('Faculty');

        $summary = app(MfaCoverageService::class)->summary(false);

        $this->assertSame(2, $summary['withPasskey']);
        $this->assertTrue($summary['passkeysEnabled']);

        config(['mfa.passkeys.enabled' => false]);
        $this->assertFalse(app(MfaCoverageService::class)->summary(false)['passkeysEnabled']);
    }

    public function test_the_admin_policy_page_shows_the_passkey_count(): void
    {
        $role = Role::create(['name' => 'MFA Manager '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'mfa.policy.manage'], ['module' => 'Administration', 'description' => 'x']));
        $manager = $this->user('Faculty');
        $manager->roles()->attach($role);
        $this->addPasskey($manager->fresh());

        $this->verified($manager->fresh())->get(route('admin.mfa-policy.index'))
            ->assertInertia(fn (Assert $p) => $p->where('counts.withPasskey', 1)->where('passkeysEnabled', true));
    }
}
