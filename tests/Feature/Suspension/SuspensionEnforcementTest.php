<?php

namespace Tests\Feature\Suspension;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaGoogleClientFactory;
use App\Services\HR\ActingAsService;
use App\Services\HR\SubstitutionService;
use App\Services\Mfa\MfaPolicy;
use Database\Seeders\ImpersonationPermissionSeeder;
use Google\Client as GoogleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SuspensionEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Route::middleware(['web', 'auth'])->get('/__susp_probe', fn () => response('probe-ok'))->name('susp_probe');
    }

    private function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    private function suspend(User $user, ?\DateTimeInterface $until = null, string $reason = 'Pending investigation'): User
    {
        $user->forceFill([
            'suspended_at' => now(),
            'suspended_until' => $until,
            'suspension_reason' => $reason,
        ])->save();

        return $user->fresh();
    }

    private function enrolled(User $user): User
    {
        $user->forceFill(['two_factor_secret' => (new Google2FA())->generateSecretKey(32), 'two_factor_confirmed_at' => now()])->save();

        return $user->fresh();
    }

    private function codeFor(User $user): string
    {
        $g = new Google2FA();

        return $g->oathTotp($user->two_factor_secret, $g->getTimestamp());
    }

    private function fakeGoogle(string $email): void
    {
        $googleUser = (new SocialiteUser())->map(['id' => '1', 'name' => 'Test Person', 'email' => $email]);
        $googleUser->user = ['email' => $email, 'email_verified' => true];

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($googleUser);
        $provider->shouldReceive('with')->andReturnSelf();

        $factory = Mockery::mock(SocialiteFactory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        $this->app->instance(SocialiteFactory::class, $factory);
    }

    private function mockDynaGoogle(string $email): void
    {
        $googleClient = Mockery::mock(GoogleClient::class);
        $googleClient->shouldReceive('verifyIdToken')->andReturn(['email' => $email]);
        $factory = Mockery::mock(DynaGoogleClientFactory::class);
        $factory->shouldReceive('make')->andReturn($googleClient);
        $this->app->instance(DynaGoogleClientFactory::class, $factory);
    }

    private function dynaUser(): User
    {
        $role = Role::create(['name' => 'Dyna Test '.uniqid()]);
        $permission = Permission::firstOrCreate(['name' => 'atlas.dyna.access'], ['module' => 'Atlas', 'description' => 'atlas.dyna.access']);
        $role->permissions()->attach($permission);
        $user = $this->employee();
        $user->roles()->attach($role);

        return $user->fresh();
    }

    // ── Live sessions ───────────────────────────────────────────────────

    public function test_suspended_user_with_open_session_is_logged_out_on_next_request(): void
    {
        $user = $this->employee();
        $this->actingAs($user)->get('/__susp_probe')->assertOk();

        $this->suspend($user);

        $this->get('/__susp_probe')->assertStatus(403)->assertDontSee('probe-ok');
        $this->assertGuest();
    }

    public function test_suspended_page_shows_reason(): void
    {
        $until = now()->addDays(10)->startOfSecond();
        $user = $this->suspend($this->employee(), $until, 'Unreturned laptop');

        $this->actingAs($user)->get('/__susp_probe')
            ->assertStatus(403)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Suspended')
                ->where('reason', 'Unreturned laptop')
                ->where('until', $user->suspended_until->toIso8601String()));
    }

    public function test_suspended_page_until_is_null_for_indefinite_suspension(): void
    {
        $user = $this->suspend($this->employee());

        $this->actingAs($user)->get('/__susp_probe')
            ->assertStatus(403)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/Suspended')->where('until', null));
    }

    public function test_json_request_from_suspended_session_gets_403_json(): void
    {
        $user = $this->suspend($this->employee(), null, 'Policy breach');

        $this->actingAs($user)->getJson('/__susp_probe')
            ->assertStatus(403)
            ->assertJson(['reason' => 'Policy breach', 'until' => null])
            ->assertJsonStructure(['message', 'reason', 'until']);
        $this->assertGuest();
    }

    public function test_suspension_past_until_allows_access(): void
    {
        $user = $this->employee();
        $user->forceFill(['suspended_at' => now()->subDays(3), 'suspended_until' => now()->subDay(), 'suspension_reason' => 'Old'])->save();

        $this->actingAs($user->fresh())->get('/__susp_probe')->assertOk()->assertSee('probe-ok');
        $this->assertAuthenticatedAs($user);
    }

    public function test_suspension_message_includes_reason_and_end_date(): void
    {
        $user = $this->suspend($this->employee(), now()->setDate(2026, 12, 15)->setTime(12, 0), 'Pending investigation');

        $message = $user->suspensionMessage();

        $this->assertStringContainsString('suspended', $message);
        $this->assertStringContainsString('December 15, 2026', $message);
        $this->assertStringContainsString('Pending investigation', $message);
        $this->assertStringContainsString('MIS office', $message);
    }

    // ── Web sign-in ─────────────────────────────────────────────────────

    public function test_suspended_user_rejected_at_google_callback(): void
    {
        $user = $this->suspend($this->employee(['email' => 'susp@crc.pshs.edu.ph']));
        $this->fakeGoogle('susp@crc.pshs.edu.ph');

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', $user->suspensionMessage());

        $this->assertGuest();
    }

    public function test_suspended_user_rejected_at_mfa_challenge(): void
    {
        $user = $this->enrolled($this->employee());
        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), User::factory()->create());
        $this->actingAs($user)->get('/__susp_probe')->assertRedirect(route('mfa.challenge'));

        $this->suspend($user);

        $this->postJson(route('mfa.challenge.verify'), ['code' => $this->codeFor($user)])
            ->assertStatus(403)
            ->assertJsonMissing(['ok' => true]);
        $this->assertGuest();
    }

    public function test_suspended_user_rejected_at_mfa_passkey_verify(): void
    {
        $user = $this->suspend($this->enrolled($this->employee()));

        $this->actingAs($user)->postJson(route('mfa.challenge.passkey.verify'), ['credential' => ['id' => 'x']])
            ->assertStatus(403);
        $this->assertGuest();
    }

    // ── Sanctum / API ───────────────────────────────────────────────────

    public function test_suspended_user_cannot_use_sanctum_token(): void
    {
        $user = $this->dynaUser();
        $token = $user->createToken('Dyna.app', ['dyna'])->plainTextToken;
        $this->suspend($user, null, 'Under review');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/dyna/conversations')
            ->assertStatus(403)
            ->assertJson(['reason' => 'Under review', 'until' => null])
            ->assertJsonStructure(['message', 'reason', 'until']);
    }

    public function test_suspended_user_cannot_get_dyna_token_via_google(): void
    {
        $user = $this->suspend($this->dynaUser());
        $this->mockDynaGoogle($user->email);

        $this->postJson('/api/dyna/login/google', ['id_token' => 'x', 'device_name' => 'Dyna.app'])
            ->assertStatus(403)
            ->assertJson(['message' => $user->suspensionMessage()]);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_suspended_user_cannot_get_dyna_token_via_mfa_ticket(): void
    {
        $user = $this->enrolled($this->dynaUser());
        Cache::put('dyna_mfa_ticket:abc', ['user_id' => $user->id, 'device_name' => 'Dyna.app'], now()->addMinutes(5));
        $this->suspend($user);

        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => 'abc', 'code' => $this->codeFor($user)])
            ->assertStatus(403);

        $this->assertSame(0, $user->tokens()->count());
    }

    // ── View as / acting as ─────────────────────────────────────────────

    private function admin(): User
    {
        $this->seed(ImpersonationPermissionSeeder::class);
        $admin = $this->employee();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $admin->fresh();
    }

    public function test_admin_cannot_view_as_a_suspended_user(): void
    {
        $admin = $this->admin();
        $target = $this->employee();
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
        $this->suspend($target);

        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');

        $this->assertAuthenticatedAs($admin);
    }

    public function test_view_as_session_ends_when_target_is_suspended_without_logging_the_admin_out(): void
    {
        $admin = $this->admin();
        $target = $this->employee();
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk();
        $this->assertAuthenticatedAs($target);

        $this->suspend($target);
        $this->app['auth']->forgetGuards(); // a real request re-loads the user from the session

        $this->get('/__susp_probe')->assertRedirect(route('dashboard'))->assertSessionHas('warning');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_view_as_session_ends_and_signs_out_when_the_admin_is_suspended(): void
    {
        $admin = $this->admin();
        $target = $this->employee();
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk();

        $this->suspend($admin);

        $this->get('/__susp_probe')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function approvedSubstitution(): array
    {
        $chief = User::factory()->create();
        $division = Division::create([
            'division_name' => 'Test Division', 'acronym' => 'TD',
            'division_chief_id' => $chief->id, 'status' => 'active',
        ]);
        $original = $this->employee(['division_id' => $division->id]);
        $substitute = $this->employee();
        $leaveType = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15,
            'is_creditable' => true, 'is_deductible' => true, 'requires_approval' => false,
            'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);
        $leave = LeaveApplication::create([
            'user_id' => $original->id, 'leave_type_id' => $leaveType->id,
            'date_from' => now()->toDateString(), 'date_to' => now()->addDays(2)->toDateString(),
            'dates' => [], 'days_applied' => 3, 'status' => 'approved',
        ]);
        $service = app(SubstitutionService::class);
        $substitution = $service->approve($service->nominate($original, $substitute, $leave), $chief);

        return [$substitution, $original, $substitute];
    }

    private function startActingAs($substitution, User $substitute): void
    {
        $this->actingAs($substitute);
        $request = \Illuminate\Http\Request::create('/dashboard', 'GET');
        $request->setLaravelSession($this->app['session']->driver());
        app(ActingAsService::class)->start($substitution, $substitute, $request);
    }

    public function test_cannot_start_acting_as_a_suspended_user(): void
    {
        [$substitution, $original, $substitute] = $this->approvedSubstitution();
        $this->suspend($original);

        $this->expectException(ValidationException::class);
        $this->startActingAs($substitution->fresh(), $substitute);
    }

    public function test_acting_as_session_ends_when_the_original_user_is_suspended(): void
    {
        [$substitution, $original, $substitute] = $this->approvedSubstitution();
        $this->startActingAs($substitution, $substitute);
        $this->assertAuthenticatedAs($original);

        $this->suspend($original);

        $this->get('/__susp_probe')->assertRedirect();
        $this->assertAuthenticatedAs($substitute);
    }

    public function test_suspended_substitute_loses_access_while_acting_as(): void
    {
        [$substitution, $original, $substitute] = $this->approvedSubstitution();
        $this->startActingAs($substitution, $substitute);
        $this->assertAuthenticatedAs($original);

        $this->suspend($substitute);

        $this->get('/__susp_probe');
        $this->get('/__susp_probe')->assertStatus(403);
        $this->assertGuest();
    }
}
