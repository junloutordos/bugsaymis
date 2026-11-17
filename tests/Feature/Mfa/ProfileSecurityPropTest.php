<?php

namespace Tests\Feature\Mfa;

use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ProfileSecurityPropTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    public function test_unenrolled_user_sees_a_not_enabled_status(): void
    {
        $this->actingAs($this->employee())->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Profile/Index')
                ->where('mfa.enabled', false)
                ->where('mfa.state', 'voluntary')
                ->where('mfa.recoveryRemaining', 0)
                ->where('mfa.devices', []));
    }

    public function test_enrolled_user_sees_counts_and_devices_but_never_secret_material(): void
    {
        $user = $this->employee();
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        app(TrustedDeviceService::class)->trust($user->fresh(), Request::create('/'));

        $response = $this->actingAs($user->fresh())->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->get(route('profile.edit'));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('mfa.enabled', true)
            ->where('mfa.recoveryRemaining', 10)
            ->has('mfa.devices', 1)
            ->has('mfa.confirmedAt'));

        $json = json_encode($response->viewData('page')['props']);
        $this->assertStringNotContainsString($setup['secret'], $json);
        $this->assertStringNotContainsString('two_factor_secret', $json);
        $this->assertStringNotContainsString('token_hash', $json);
    }

    public function test_exemption_and_enforcement_date_are_surfaced(): void
    {
        $admin = User::factory()->create();
        $user = $this->employee();
        $policy = app(MfaPolicy::class);
        $policy->setEnforceAt(now()->addDays(10), $admin);
        $policy->grantExemption($user, 'Waiting for a smartphone', now()->addDays(20), $admin);

        $this->actingAs($user->fresh())->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mfa.state', 'announced')
                ->whereNot('mfa.enforceAt', null)
                ->where('mfa.exemptUntil', now()->addDays(20)->toDateString()));
    }
}
