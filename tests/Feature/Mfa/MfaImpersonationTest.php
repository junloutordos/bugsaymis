<?php

namespace Tests\Feature\Mfa;

use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);
        Route::middleware(['web', 'auth'])->get('/__imp_probe', fn () => response('probe-ok'))->name('imp_probe');
        Route::middleware(['web', 'auth', 'mfa.fresh'])->post('/__imp_fresh', fn () => response('fresh-ok'))->name('imp_fresh');

        $this->admin = $this->enrol(User::factory()->create(['account_type' => 'employee', 'status' => 'active']));
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->admin = $this->admin->fresh();
    }

    private function enrol(User $user): User
    {
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    private function staff(array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        return $user->fresh();
    }

    private function adminSession(bool $fresh): self
    {
        return $this->actingAs($this->admin)->withSession([
            'mfa_verified_at' => now()->subHour()->toIso8601String(),
            'mfa_fresh_at' => ($fresh ? now() : now()->subMinutes(30))->toIso8601String(),
        ]);
    }

    public function test_starting_a_proxy_session_needs_a_fresh_code(): void
    {
        $target = $this->staff();

        $this->adminSession(false)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR repro'])
            ->assertStatus(428)->assertJson(['mfa_step_up' => true]);
        $this->assertAuthenticatedAs($this->admin);

        $this->adminSession(true)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR repro'])->assertOk();
        $this->assertAuthenticatedAs($target);
    }

    public function test_viewing_as_someone_not_enrolled_never_forces_the_admin_into_their_enrolment(): void
    {
        $target = $this->staff();
        $this->adminSession(true)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR repro'])->assertOk();

        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), $this->admin);

        $this->get('/__imp_probe')->assertOk()->assertSee('probe-ok');
    }

    public function test_viewing_as_an_enrolled_person_does_not_ask_for_their_code_or_expose_their_secret(): void
    {
        $target = $this->enrol($this->staff());
        $this->adminSession(true)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR repro'])->assertOk();

        // Even a session that lost its verified stamp is not challenged as the target.
        session()->forget('mfa_verified_at');
        $this->get('/__imp_probe')->assertOk();

        $json = $this->get(route('profile.edit'))->getContent();
        $this->assertStringNotContainsString($target->two_factor_secret, $json);
        $this->assertStringNotContainsString('two_factor_secret', $json);
    }

    public function test_step_up_is_not_asked_of_the_target_while_viewing_as_them(): void
    {
        $target = $this->enrol($this->staff());
        $this->adminSession(true)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR repro'])->assertOk();

        $this->travel(20)->minutes();

        $this->postJson('/__imp_fresh')->assertOk()->assertSee('fresh-ok');
    }

    public function test_leaving_returns_to_the_admins_own_standing(): void
    {
        $target = $this->enrol($this->staff());
        $this->adminSession(true)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR repro'])->assertOk();

        $this->postJson(route('impersonate.leave'))->assertOk();
        $this->assertAuthenticatedAs($this->admin);

        // Back as the enrolled admin, a stale step-up is asked for again.
        $this->travel(20)->minutes();
        $this->postJson('/__imp_fresh')->assertStatus(428);
    }
}
