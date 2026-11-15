<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaToolAccessFilterTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $roles = [], array $permissions = []): User
    {
        $user = User::factory()->create();
        foreach ($roles as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            foreach ($permissions as $p) {
                $perm = Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p]);
                $role->permissions()->syncWithoutDetaching([$perm->id]);
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    private function names(array $config): array
    {
        return array_column(array_column($config['tools'] ?? [], 'toolSpec'), 'name');
    }

    public function test_every_registered_tool_has_an_access_entry(): void
    {
        $registry = app(DynaToolRegistry::class);
        $missing = array_values(array_diff($registry->toolNames(), array_keys(config('dyna.tool_access', []))));

        $this->assertSame([], $missing, 'Add these tools to config/dyna.php tool_access: '.implode(', ', $missing));
    }

    public function test_user_without_permission_does_not_see_restricted_tools(): void
    {
        $staff = $this->userWith(['Staff']);
        $names = $this->names(app(DynaToolRegistry::class)->forUser($staff)->toBedrockToolConfig());

        $this->assertNotContains('get_headcount', $names);
        $this->assertNotContains('get_employee_info', $names);
        $this->assertNotContains('get_finance_stats', $names);
    }

    public function test_hr_permission_unlocks_the_employee_tool_only(): void
    {
        $hr = $this->userWith(['HR Officer'], ['hr.employees.manage']);
        $names = $this->names(app(DynaToolRegistry::class)->forUser($hr)->toBedrockToolConfig());

        $this->assertContains('get_employee_info', $names);
        $this->assertNotContains('get_finance_stats', $names);
    }

    public function test_execute_rejects_a_forbidden_tool_even_if_the_model_names_it(): void
    {
        $staff = $this->userWith(['Staff']);
        $result = app(DynaToolRegistry::class)->forUser($staff)->execute('get_headcount', [], $staff);

        $this->assertSame(['error' => "This isn't available for your role."], $result);
    }

    public function test_administrator_sees_all_tools(): void
    {
        $admin = $this->userWith(['Administrator']);
        $registry = app(DynaToolRegistry::class);

        $this->assertEqualsCanonicalizing($registry->toolNames(), $this->names($registry->forUser($admin)->toBedrockToolConfig()));
    }

    public function test_a_tool_missing_from_config_is_denied(): void
    {
        $staff = $this->userWith(['Staff']);
        $tool = new class implements \App\Services\Atlas\Dyna\Tools\DynaTool {
            public function name(): string { return 'unlisted'; }
            public function description(): string { return 'x'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { return ['ran' => true]; }
        };

        $this->assertSame([], $this->names((new DynaToolRegistry([$tool]))->forUser($staff)->toBedrockToolConfig()));
    }

    public function test_execute_on_the_unfiltered_registry_still_enforces_access(): void
    {
        $staff = $this->userWith(['Staff']);

        $result = app(DynaToolRegistry::class)->execute('get_headcount', [], $staff);

        $this->assertSame(['error' => "This isn't available for your role."], $result);
    }

    public function test_a_filtered_copy_refuses_a_different_user(): void
    {
        $admin = $this->userWith(['Administrator']);
        $staff = $this->userWith(['Staff']);
        $adminScoped = app(DynaToolRegistry::class)->forUser($admin);

        $result = $adminScoped->execute('get_headcount', [], $staff);

        $this->assertSame(['error' => "This isn't available for your role."], $result);
    }
}
