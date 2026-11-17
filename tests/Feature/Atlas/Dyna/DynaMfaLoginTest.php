<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\AuditLog;
use App\Models\MfaPolicyRow;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaGoogleClientFactory;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use Google\Client as GoogleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class DynaMfaLoginTest extends TestCase
{
    use RefreshDatabase;

    private function dynaUser(bool $enrolled = false): User
    {
        $role = Role::create(['name' => 'Dyna MFA '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'atlas.dyna.access'], ['module' => 'Atlas', 'description' => 'x']));
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach($role);

        if ($enrolled) {
            $mfa = app(MfaService::class);
            $setup = $mfa->beginEnrollment($user);
            $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        }

        return $user->fresh();
    }

    private function mockGoogle(User $user): void
    {
        $client = Mockery::mock(GoogleClient::class);
        $client->shouldReceive('verifyIdToken')->andReturn(['email' => $user->email]);
        $factory = Mockery::mock(DynaGoogleClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaGoogleClientFactory::class, $factory);
    }

    private function googleLogin(User $user)
    {
        $this->mockGoogle($user);

        return $this->postJson('/api/dyna/login/google', ['id_token' => 'fake', 'device_name' => 'Dyna.app on MacBook Pro']);
    }

    private function nextCode(User $user): string
    {
        $g = new Google2FA();

        return $g->oathTotp($user->two_factor_secret, $g->getTimestamp() + 1);
    }

    private function enforce(): void
    {
        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), User::factory()->create());
    }

    public function test_an_enrolled_user_gets_a_ticket_and_no_token(): void
    {
        $user = $this->dynaUser(true);

        $this->googleLogin($user)->assertStatus(202)
            ->assertJson(['mfa_required' => true])->assertJsonStructure(['mfa_ticket'])
            ->assertJsonMissingPath('token');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_the_correct_code_exchanges_the_ticket_for_a_dyna_token(): void
    {
        $user = $this->dynaUser(true);
        $ticket = $this->googleLogin($user)->json('mfa_ticket');

        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticket, 'code' => $this->nextCode($user)])
            ->assertOk()->assertJsonStructure(['token', 'user' => ['name', 'email']]);

        $this->assertSame(1, $user->tokens()->count());
        $this->assertTrue($user->tokens()->first()->can('dyna'));
        $this->assertSame('Dyna.app on MacBook Pro', $user->tokens()->first()->name);
    }

    public function test_a_wrong_code_is_422_and_repeated_failures_lock(): void
    {
        $user = $this->dynaUser(true);
        $ticket = $this->googleLogin($user)->json('mfa_ticket');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticket, 'code' => '000000'])->assertStatus(422);
        }

        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticket, 'code' => $this->nextCode($user)])
            ->assertStatus(429)->assertJsonPath('reason', 'locked');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_ticket_works_once_and_expires(): void
    {
        $user = $this->dynaUser(true);
        $ticket = $this->googleLogin($user)->json('mfa_ticket');
        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticket, 'code' => $this->nextCode($user)])->assertOk();

        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticket, 'code' => $this->nextCode($user)])->assertStatus(401);

        $second = $this->googleLogin($user)->json('mfa_ticket');
        $this->travel(6)->minutes();
        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $second, 'code' => $this->nextCode($user)])->assertStatus(401);
    }

    public function test_a_ticket_cannot_be_completed_with_someone_elses_code(): void
    {
        $a = $this->dynaUser(true);
        $b = $this->dynaUser(true);
        $ticketForA = $this->googleLogin($a)->json('mfa_ticket');

        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticketForA, 'code' => $this->nextCode($b)])->assertStatus(422);

        $this->assertSame(0, $a->tokens()->count());
        $this->assertSame(0, $b->tokens()->count());
    }

    public function test_an_unknown_ticket_is_401(): void
    {
        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => str_repeat('x', 40), 'code' => '123456'])->assertStatus(401);
    }

    public function test_a_recovery_code_also_completes_the_login(): void
    {
        $user = $this->dynaUser();
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $codes = $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        $ticket = $this->googleLogin($user->fresh())->json('mfa_ticket');

        $this->postJson('/api/dyna/login/mfa', ['mfa_ticket' => $ticket, 'recovery_code' => $codes[0]])
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_an_unenrolled_user_still_gets_a_token_while_voluntary(): void
    {
        $this->googleLogin($this->dynaUser())->assertOk()->assertJsonStructure(['token']);
    }

    public function test_enforced_and_unenrolled_is_told_to_set_up_on_the_web_first(): void
    {
        $user = $this->dynaUser();
        $this->enforce();

        $this->googleLogin($user)->assertStatus(403)
            ->assertJsonStructure(['message', 'setup_url'])->assertJsonMissingPath('token');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_an_exempt_user_still_gets_a_token_when_enforced(): void
    {
        $user = $this->dynaUser();
        $this->enforce();
        app(MfaPolicy::class)->grantExemption($user, 'No smartphone for now', now()->addDays(20), User::factory()->create());

        $this->googleLogin($user->fresh())->assertOk()->assertJsonStructure(['token']);
    }

    public function test_cutover_revokes_dyna_tokens_once_when_enforcement_starts(): void
    {
        $user = $this->dynaUser();
        $user->createToken('Old Mac', ['dyna']);
        $other = $this->dynaUser();
        $other->createToken('Other', ['something-else']);

        // Not enforced yet: nothing happens.
        $this->artisan('mfa:cutover')->assertExitCode(0);
        $this->assertSame(1, $user->tokens()->count());

        $this->enforce();
        $this->artisan('mfa:cutover')->assertExitCode(0);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $other->tokens()->count(), 'non-Dyna tokens are left alone');
        $this->assertNotNull(MfaPolicyRow::current()->cutover_at);
        $this->assertSame(1, AuditLog::where('action', 'mfa.dyna_cutover')->count());

        // A token issued after the cutover survives a second run (idempotent).
        $user->createToken('New Mac', ['dyna']);
        $this->artisan('mfa:cutover')->assertExitCode(0);
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame(1, AuditLog::where('action', 'mfa.dyna_cutover')->count());
    }

    public function test_moving_the_date_forward_rearms_the_cutover(): void
    {
        $user = $this->dynaUser();
        $admin = User::factory()->create();
        $this->enforce();
        $this->artisan('mfa:cutover');

        app(MfaPolicy::class)->setEnforceAt(now()->addDays(3), $admin);
        $this->assertNull(MfaPolicyRow::current()->cutover_at);

        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), $admin);
        $user->createToken('Mac', ['dyna']);
        $this->artisan('mfa:cutover');
        $this->assertSame(0, $user->tokens()->count());
    }
}
