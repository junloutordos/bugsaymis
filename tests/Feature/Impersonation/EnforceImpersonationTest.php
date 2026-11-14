<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EnforceImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->target = User::factory()->create();
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        Route::middleware(['web', 'auth'])->group(function () {
            Route::get('/_imp/probe', fn () => 'ok')->name('imp.probe');
            Route::post('/_imp/blocked', fn () => 'did it')->name('imp.blocked');
        });
        config(['impersonation.blocked_routes' => ['imp.blocked']]);

        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_requests_pass_through_while_the_session_is_valid(): void
    {
        $this->get('/_imp/probe')->assertOk();
        $this->assertAuthenticatedAs($this->target);
    }

    public function test_session_expires_after_the_cap_and_returns_the_admin(): void
    {
        Carbon::setTestNow(now()->addMinutes(61));

        $this->get('/_imp/probe')->assertRedirect(route('dashboard'))->assertSessionHas('warning');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertTrue(AuditLog::where('action', 'impersonation.expired')->exists());
    }

    public function test_session_ends_when_the_admin_is_no_longer_an_administrator(): void
    {
        $this->admin->roles()->detach();

        $this->get('/_imp/probe')->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_session_ends_when_the_admin_is_deactivated(): void
    {
        User::whereKey($this->admin->id)->update(['status' => 'inactive']);

        $this->get('/_imp/probe')->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_session_ends_when_the_target_becomes_inactive(): void
    {
        User::whereKey($this->target->id)->update(['status' => 'inactive']);
        $this->app['auth']->forgetGuards(); // a real request re-loads the user from the session

        $this->get('/_imp/probe')->assertRedirect(route('dashboard'))->assertSessionHas('warning');

        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_blocked_route_is_refused_and_audited_while_impersonating(): void
    {
        $this->post('/_imp/blocked')->assertForbidden();

        $this->assertTrue(AuditLog::where('action', 'impersonation.blocked')->exists());
    }

    public function test_blocked_route_works_normally_for_the_admin_when_not_impersonating(): void
    {
        $this->postJson(route('impersonate.leave'))->assertOk();

        $this->post('/_imp/blocked')->assertOk();
    }

    public function test_every_configured_blocked_route_name_exists(): void
    {
        config(['impersonation.blocked_routes' => (require base_path('config/impersonation.php'))['blocked_routes']]);

        foreach (config('impersonation.blocked_routes') as $name) {
            $this->assertTrue(Route::has($name), "Blocked route name no longer exists: {$name}");
        }
        $this->assertNotEmpty(config('impersonation.blocked_routes'));
    }

    public function test_leave_is_never_blocked(): void
    {
        config(['impersonation.blocked_routes' => ['imp.blocked', 'impersonate.leave']]);

        $this->postJson(route('impersonate.leave'))->assertOk();
        $this->assertAuthenticatedAs($this->admin);
    }
}
