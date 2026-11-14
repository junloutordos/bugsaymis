<?php

namespace Tests\Feature\Impersonation;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImpersonationRoutesTest extends TestCase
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

        $this->target = User::factory()->create(['name' => 'Maria Santos']);
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
    }

    public function test_administrator_starts_and_is_the_target_on_the_next_request(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk()
            ->assertJsonPath('redirect', route('dashboard'));

        $this->assertAuthenticatedAs($this->target);
        $this->assertSame($this->admin->id, (int) session('impersonator_id'));
    }

    public function test_route_refuses_administrator_inactive_self_and_student_targets(): void
    {
        $otherAdmin = User::factory()->create();
        $otherAdmin->roles()->attach(Role::where('name', 'Administrator')->first()->id);
        $inactive = User::factory()->create(['status' => 'inactive']);
        $student = User::factory()->create(['account_type' => 'student']);

        foreach ([$otherAdmin, $inactive, $this->admin, $student] as $bad) {
            $this->actingAs($this->admin)
                ->postJson(route('impersonate.start'), ['user_id' => $bad->id, 'reason' => 'valid reason'])
                ->assertStatus(422)->assertJsonValidationErrors('user_id');
            $this->assertAuthenticatedAs($this->admin);
        }
    }

    public function test_non_administrator_is_forbidden(): void
    {
        $other = User::factory()->create();
        $other->roles()->attach(Role::where('name', 'Staff')->first()->id);

        $this->actingAs($other)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'trying it out'])
            ->assertForbidden();
    }

    public function test_reason_is_required(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_leave_returns_the_admin_even_though_the_target_lacks_the_permission(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk();

        $this->postJson(route('impersonate.leave'))->assertOk()->assertJsonPath('redirect', route('impersonate.index'));

        $this->assertAuthenticatedAs($this->admin);
        $this->assertNull(session('impersonator_id'));
    }

    public function test_leave_when_not_impersonating_is_a_harmless_noop(): void
    {
        $this->actingAs($this->admin)->postJson(route('impersonate.leave'))->assertOk();
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_start_is_throttled(): void
    {
        $this->actingAs($this->admin);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson(route('impersonate.start'), ['user_id' => $this->admin->id, 'reason' => 'throttle probe']);
        }
        $this->postJson(route('impersonate.start'), ['user_id' => $this->admin->id, 'reason' => 'throttle probe'])
            ->assertStatus(429);
    }

    public function test_logout_while_impersonating_leaves_nothing_behind(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk();

        $this->post(route('logout'));

        $this->assertGuest();
        $this->assertNull(session('impersonator_id'));
        $this->assertNull(session('impersonation_started_at'));
    }

    public function test_candidates_exclude_administrators_and_inactive_users(): void
    {
        User::factory()->create(['name' => 'Maria Inactive', 'status' => 'inactive'])
            ->roles()->attach(Role::where('name', 'Staff')->first()->id);
        $adm = User::factory()->create(['name' => 'Maria Admin']);
        $adm->roles()->attach(Role::where('name', 'Administrator')->first()->id);

        $names = collect($this->actingAs($this->admin)
            ->getJson(route('impersonate.candidates', ['q' => 'Maria']))
            ->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Maria Santos'], $names);
    }

    public function test_candidates_offer_recently_viewed_people_when_nothing_is_typed(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])->assertOk();
        $this->postJson(route('impersonate.leave'))->assertOk();

        $this->getJson(route('impersonate.candidates'))
            ->assertOk()->assertJsonPath('recent.0.id', $this->target->id);
        $this->getJson(route('impersonate.candidates', ['q' => 'Maria']))->assertJsonPath('recent', []);
    }

    public function test_role_preview_picks_an_active_user_holding_the_role(): void
    {
        $this->actingAs($this->admin)
            ->getJson(route('impersonate.role-preview', ['role' => 'Staff']))
            ->assertOk()->assertJsonPath('data.id', $this->target->id);

        $this->getJson(route('impersonate.role-preview', ['role' => 'Nobody Has This']))->assertNotFound();
    }

    public function test_candidates_requires_the_permission(): void
    {
        $this->actingAs($this->target)->getJson(route('impersonate.candidates'))->assertForbidden();
    }
}
