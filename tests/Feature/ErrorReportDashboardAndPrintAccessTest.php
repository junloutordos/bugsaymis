<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportDashboardAndPrintAccessTest extends TestCase
{
    use RefreshDatabase;

    private function misUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    public function test_mis_user_can_access_dashboard(): void
    {
        $response = $this->actingAs($this->misUser())->get(route('error-reports.dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('ErrorReports/Dashboard'));
    }

    public function test_mis_user_can_access_print_log(): void
    {
        $response = $this->actingAs($this->misUser())->get(route('error-reports.print.log'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('ErrorReports/PrintLog'));
    }

    public function test_mis_user_can_access_print_summary(): void
    {
        $response = $this->actingAs($this->misUser())->get(route('error-reports.print.summary'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->component('ErrorReports/PrintSummary'));
    }

    public function test_non_mis_user_is_forbidden_from_dashboard_and_print_routes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('error-reports.dashboard'))->assertForbidden();
        $this->actingAs($user)->get(route('error-reports.print.log'))->assertForbidden();
        $this->actingAs($user)->get(route('error-reports.print.summary'))->assertForbidden();
    }
}
