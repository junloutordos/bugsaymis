<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\Atlas\Dyna\DynaGoogleClientFactory;
use Google\Client as GoogleClient;
use Mockery;
use Tests\TestCase;

class DynaAccessMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_without_access_is_refused_on_chat(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/dyna/chat', ['message' => 'hi'])
            ->assertStatus(403)
            ->assertJsonFragment(['message' => "Dyna isn't enabled for your account. Ask an administrator."]);
    }

    public function test_allow_override_lets_an_employee_chat(): void
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('reply')->once()->andReturn('ok'));

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/dyna/chat', ['message' => 'hi'])
            ->assertOk();
    }

    public function test_kill_switch_refuses_everyone_with_a_switched_off_message(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        DynaSetting::put('enabled', false);

        $this->actingAs($admin->fresh(), 'sanctum')
            ->postJson('/api/dyna/chat', ['message' => 'hi'])
            ->assertStatus(403)
            ->assertJsonFragment(['message' => 'Dyna is switched off right now.']);
    }

    public function test_login_refuses_an_employee_who_was_blocked_by_override(): void
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'deny']);
        $this->mockGoogleIdentity($user->email);

        $this->postJson('/api/dyna/login/google', [
            'id_token' => 'good-token', 'device_name' => 'Mac',
        ])->assertStatus(403);
    }

    public function test_login_accepts_an_employee_granted_by_override(): void
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        $this->mockGoogleIdentity($user->email);

        $this->postJson('/api/dyna/login/google', [
            'id_token' => 'good-token', 'device_name' => 'Mac',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    private function mockGoogleIdentity(string $email): void
    {
        $googleClient = Mockery::mock(GoogleClient::class);
        $googleClient->shouldReceive('verifyIdToken')->once()->andReturn(['email' => $email]);
        $factory = Mockery::mock(DynaGoogleClientFactory::class);
        $factory->shouldReceive('make')->andReturn($googleClient);
        $this->app->instance(DynaGoogleClientFactory::class, $factory);
    }
}
