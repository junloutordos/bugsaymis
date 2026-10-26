<?php

namespace Tests\Feature\Rbac;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The role_user pivot is the single source of truth for reads. The legacy
 * users.role_id CSV may be stale or empty and must not decide who holds a role.
 */
class RolePivotReadSideTest extends TestCase
{
    use RefreshDatabase;

    public function test_having_role_id_reads_the_pivot_not_the_legacy_csv(): void
    {
        $nurse = Role::firstOrCreate(['name' => 'Nurse']);
        $other = Role::firstOrCreate(['name' => 'Staff']);

        // Pivot only, role_id column empty (e.g. assigned by the new RBAC screens).
        $pivotOnly = User::factory()->create(['role_id' => null]);
        $pivotOnly->roles()->attach($nurse);

        // Stale CSV claiming Nurse, but no pivot row.
        $staleCsv = User::factory()->create(['role_id' => (string) $nurse->id]);
        $staleCsv->roles()->attach($other);

        $ids = User::havingRoleId($nurse->id)->pluck('id')->all();

        $this->assertContains($pivotOnly->id, $ids);
        $this->assertNotContains($staleCsv->id, $ids);
    }

    public function test_users_list_exposes_all_pivot_roles(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        $multi = User::factory()->create(['role_id' => null, 'name' => 'Multi Role Person']);
        $multi->roles()->attach([
            Role::firstOrCreate(['name' => 'DivisionChief'])->id,
            Role::firstOrCreate(['name' => 'Staff'])->id,
        ]);

        $this->actingAs($admin)->get(route('users.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where(
                'users',
                fn ($users) => collect($users)->firstWhere('id', $multi->id)['roles'] !== null
                    && count(collect($users)->firstWhere('id', $multi->id)['roles']) === 2
            ));
    }
}
