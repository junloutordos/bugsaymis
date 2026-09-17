<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportIndexPaginationTest extends TestCase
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

    public function test_index_paginates_at_twenty_with_remainder_on_second_page(): void
    {
        $mis      = $this->misUser();
        $reporter = User::factory()->create();

        for ($i = 1; $i <= 25; $i++) {
            ErrorReport::create([
                'report_no'   => sprintf('ERR-2026-%04d', $i),
                'user_id'     => $reporter->id,
                'title'       => "Bug {$i}",
                'description' => 'Description',
            ]);
        }

        $page1 = $this->actingAs($mis)->get(route('error-reports.index'));
        $page1->assertInertia(fn ($page) => $page
            ->component('ErrorReports/Index')
            ->where('reports.total', 25)
            ->where('reports.last_page', 2)
            ->has('reports.data', 20));

        $page2 = $this->actingAs($mis)->get(route('error-reports.index', ['page' => 2]));
        $page2->assertInertia(fn ($page) => $page->has('reports.data', 5));
    }
}
