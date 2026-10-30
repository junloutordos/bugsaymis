<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\User;
use App\Services\HelpCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeFunctionsHelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_pm_and_legacy_routes_resolve_to_the_employee_functions_guide(): void
    {
        $svc = app(HelpCenterService::class);

        foreach (['pm-employee-functions.index', 'pm-employee-functions.show', 'pm-function-catalog.apply', 'employee-functions.index'] as $route) {
            $this->assertSame('employee-functions', $svc->forRoute($route)['slug'] ?? null, $route);
        }
    }

    public function test_guide_is_open_to_any_signed_in_user_because_heads_are_data_defined(): void
    {
        $svc = app(HelpCenterService::class);

        $this->assertTrue($svc->canAccess(User::factory()->create(), $svc->find('employee-functions')));
    }

    public function test_guide_opens_the_right_task_for_each_page(): void
    {
        $module = app(HelpCenterService::class)->find('employee-functions');

        $this->assertSame('review-functions', $module['page_tasks']['pm-employee-functions.index']);
        $this->assertSame('edit-functions', $module['page_tasks']['pm-employee-functions.show']);
        $taskIds = array_column($module['tasks'], 'id');
        foreach ($module['page_tasks'] as $taskId) {
            $this->assertContains($taskId, $taskIds);
        }
    }
}
