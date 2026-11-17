<?php

namespace Tests\Feature\Mfa;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Mfa\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class StepUpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth', 'mfa.fresh'])->match(['GET', 'POST'], '/__fresh_probe', fn () => response('fresh-ok'))->name('fresh_probe');
    }

    private function enrolled(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    private function nextCode(User $user): string
    {
        $g = new Google2FA();

        return $g->oathTotp($user->two_factor_secret, $g->getTimestamp() + 1);
    }

    private function verifiedButStale(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->subHour()->toIso8601String(), 'mfa_fresh_at' => now()->subMinutes(30)->toIso8601String()]);
    }

    public function test_a_stale_session_gets_428_on_json_requests(): void
    {
        $this->verifiedButStale($this->enrolled())->postJson('/__fresh_probe')
            ->assertStatus(428)->assertJson(['mfa_step_up' => true]);
    }

    public function test_a_session_without_any_fresh_stamp_is_also_asked(): void
    {
        $this->actingAs($this->enrolled())->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->postJson('/__fresh_probe')->assertStatus(428);
    }

    public function test_a_fresh_session_passes_straight_away(): void
    {
        $this->actingAs($this->enrolled())->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->subMinutes(2)->toIso8601String()])
            ->postJson('/__fresh_probe')->assertOk()->assertSee('fresh-ok');
    }

    public function test_it_goes_stale_again_after_ten_minutes(): void
    {
        $user = $this->enrolled();
        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
        $this->postJson('/__fresh_probe')->assertOk();

        $this->travel(11)->minutes();

        $this->postJson('/__fresh_probe')->assertStatus(428);
    }

    public function test_a_correct_code_refreshes_and_audits(): void
    {
        $user = $this->enrolled();
        $this->verifiedButStale($user);

        $this->postJson(route('mfa.step-up.verify'), ['code' => $this->nextCode($user)])->assertOk()->assertJson(['ok' => true]);

        $this->postJson('/__fresh_probe')->assertOk();
        $this->assertTrue(AuditLog::where('action', 'mfa.step_up_passed')->exists());
    }

    public function test_a_wrong_code_is_422_and_stays_stale(): void
    {
        $this->verifiedButStale($this->enrolled());

        $this->postJson(route('mfa.step-up.verify'), ['code' => '000000'])->assertStatus(422)->assertJsonPath('reason', 'invalid');
        $this->postJson('/__fresh_probe')->assertStatus(428);
    }

    public function test_someone_without_a_second_factor_is_not_blocked(): void
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        $this->actingAs($user)->postJson('/__fresh_probe')->assertOk();
    }

    public function test_inertia_requests_are_sent_to_the_full_page_step_up(): void
    {
        $version = (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());

        $this->verifiedButStale($this->enrolled())
            ->post('/__fresh_probe', [], ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('mfa.step-up'));
    }

    public function test_browser_navigation_is_redirected_and_returns_after_the_code(): void
    {
        $user = $this->enrolled();
        $this->verifiedButStale($user)->get('/__fresh_probe')->assertRedirect(route('mfa.step-up'));

        $this->postJson(route('mfa.step-up.verify'), ['code' => $this->nextCode($user)])
            ->assertOk()->assertJson(['redirect' => url('/__fresh_probe')]);
    }

    public function test_the_step_up_page_renders_in_step_up_mode(): void
    {
        $this->verifiedButStale($this->enrolled())->get(route('mfa.step-up'))
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/MfaChallenge')->where('stepUp', true));
    }

    public function test_an_unverified_session_cannot_use_step_up_to_skip_the_challenge(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->postJson(route('mfa.step-up.verify'), ['code' => $this->nextCode($user)])
            ->assertStatus(401)->assertJson(['mfa_required' => true]);
    }

    public function test_every_sensitive_route_is_wired_with_the_step_up_middleware(): void
    {
        $protected = [
            'impersonate.start', 'impersonate.student.start', 'admin.mfa.reset', 'admin.mfa-policy.update', 'admin.mfa-policy.exempt',
            'admin.rbac.roles.store', 'admin.rbac.roles.update', 'admin.rbac.roles.destroy', 'admin.rbac.roles.permissions.sync',
            'admin.rbac.permissions.store', 'admin.rbac.permissions.update', 'admin.rbac.permissions.destroy',
            'admin.rbac.users.roles.sync', 'admin.rbac.matrix.save', 'students.export', 'payroll.workbench.sign',
        ];

        foreach ($protected as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "$name does not exist");
            $this->assertContains('mfa.fresh', $route->gatherMiddleware(), "$name is missing mfa.fresh");
        }
    }
}
