<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ErrorReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportDashboardStatsTest extends TestCase
{
    use RefreshDatabase;

    private function misUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user = User::factory()->create(['name' => 'Michael Francisco']);
        $user->roles()->attach($role);

        return $user;
    }

    /**
     * `created_at` is not in ErrorReport::$fillable, so create() silently
     * ignores it (Eloquent auto-stamps "now" instead). Backdate explicitly
     * with timestamps disabled so date-range filtering can be tested.
     */
    private function createBackdated(array $attributes, Carbon $createdAt): ErrorReport
    {
        $report = ErrorReport::create($attributes);
        $report->timestamps = false;
        $report->created_at = $createdAt;
        $report->save();

        return $report;
    }

    public function test_counts_by_status_and_priority_within_custom_range(): void
    {
        $this->misUser();
        $reporter = User::factory()->create();
        $today    = Carbon::today();

        $this->createBackdated(['report_no' => 'ERR-2026-0001', 'user_id' => $reporter->id, 'title' => 'A', 'description' => 'd', 'status' => 'open', 'priority' => 'critical'], $today);
        $this->createBackdated(['report_no' => 'ERR-2026-0002', 'user_id' => $reporter->id, 'title' => 'B', 'description' => 'd', 'status' => 'resolved', 'priority' => 'low', 'resolved_at' => $today->copy()->addHours(4)], $today);
        // Outside the range — must be excluded
        $this->createBackdated(['report_no' => 'ERR-2026-0003', 'user_id' => $reporter->id, 'title' => 'C', 'description' => 'd', 'status' => 'open', 'priority' => 'high'], $today->copy()->subDays(60));

        $stats = app(ErrorReportService::class)->dashboardStats([
            'date_from' => $today->copy()->subDays(3)->toDateString(),
            'date_to'   => $today->toDateString(),
        ]);

        $this->assertSame(2, $stats['summary']['total']);
        $this->assertSame(1, $stats['summary']['open']);
        $this->assertSame(1, $stats['summary']['resolved']);
        $this->assertSame(1, $stats['summary']['critical_or_high_open']);
        $this->assertSame(4.0, $stats['summary']['avg_resolution_hours']);
    }

    public function test_avg_resolution_hours_is_null_when_nothing_resolved_in_range(): void
    {
        $reporter = User::factory()->create();
        $today    = Carbon::today();

        ErrorReport::create(['report_no' => 'ERR-2026-0010', 'user_id' => $reporter->id, 'title' => 'A', 'description' => 'd', 'status' => 'open', 'created_at' => $today]);

        $stats = app(ErrorReportService::class)->dashboardStats([
            'date_from' => $today->toDateString(),
            'date_to'   => $today->toDateString(),
        ]);

        $this->assertNull($stats['summary']['avg_resolution_hours']);
    }

    public function test_trend_is_zero_filled_for_days_with_no_reports(): void
    {
        $reporter = User::factory()->create();
        $today    = Carbon::today();

        $this->createBackdated(['report_no' => 'ERR-2026-0020', 'user_id' => $reporter->id, 'title' => 'A', 'description' => 'd'], $today);

        $stats = app(ErrorReportService::class)->dashboardStats([
            'date_from' => $today->copy()->subDays(2)->toDateString(),
            'date_to'   => $today->toDateString(),
        ]);

        $this->assertCount(3, $stats['trend']);
        $this->assertSame(0, $stats['trend'][0]['count']);
        $this->assertSame(0, $stats['trend'][1]['count']);
        $this->assertSame(1, $stats['trend'][2]['count']);
    }
}
