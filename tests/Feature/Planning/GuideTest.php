<?php

namespace Tests\Feature\Planning;

use App\Models\User;
use App\Services\HelpCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_calendar_page_resolves_to_the_calendar_guide_with_the_right_task(): void
    {
        $svc = app(HelpCenterService::class);

        foreach (['planning.calendar.index' => 'view-calendar', 'planning.calendar.manage' => 'encode-calendar', 'planning.calendar.budget-report' => 'budget-report'] as $route => $task) {
            $guide = $svc->forRoute($route);
            $this->assertSame('calendar-of-activities', $guide['slug'], $route);
            $this->assertSame($task, $guide['task'] ?? null, $route);
        }
    }

    public function test_the_guide_is_open_to_every_employee_and_lists_in_the_help_center(): void
    {
        $user = User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
        $slugs = collect(app(HelpCenterService::class)->tree($user, false))->flatMap(fn ($g) => collect($g['modules'])->pluck('slug'))->all();

        $this->assertContains('calendar-of-activities', $slugs);
    }

    public function test_the_module_monitor_knows_the_calendar_module(): void
    {
        $keys = array_column(config('atlas-modules.modules'), 'key');

        $this->assertContains('calendar_of_activities', $keys);
        $this->assertContains('calendar_of_activities', array_column(array_filter(config('atlas-modules.modules'), fn ($m) => in_array('document_tracking', $m['dependencies'] ?? [], true)), 'key'));
    }
}
