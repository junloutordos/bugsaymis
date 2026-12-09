<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasUsageHourly;
use App\Models\User;
use App\Services\Atlas\AtlasWatchTowerUsageAnalytics;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AtlasWatchTowerUsageAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(string $hour, string $module, ?int $userId, string $role, int $requests, int $errors = 0, int $ms = 0): void
    {
        AtlasUsageHourly::create(['hour_bucket' => $hour, 'module_key' => $module, 'user_id' => $userId, 'role_name' => $role, 'requests' => $requests, 'error_count' => $errors, 'total_ms' => $ms, 'db_ms' => 0]);
    }

    private function svc(): AtlasWatchTowerUsageAnalytics
    {
        return new AtlasWatchTowerUsageAnalytics();
    }

    public function test_empty_returns_no_data_and_empty_structures(): void
    {
        $this->assertFalse($this->svc()->hasData());
        $this->assertSame([], $this->svc()->topModules(30));
        $this->assertSame([], $this->svc()->topUsers(30));
        $this->assertSame([], $this->svc()->roleMix(30));
        $this->assertSame(0, $this->svc()->heatmap(30)['max']);
        $this->assertSame(array_fill(0, 24, 0), $this->svc()->hourlyCurve(30));
        $this->assertNull($this->svc()->busiest(30));
    }

    public function test_top_modules_ranks_by_requests_with_users_and_error_pct(): void
    {
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();
        $this->row('2026-12-10 09:00:00', 'leave', $u1->id, 'Faculty', 8, 2, 800);
        $this->row('2026-12-10 09:00:00', 'leave', $u2->id, 'Faculty', 2, 0, 200);
        $this->row('2026-12-10 09:00:00', 'dtr', $u1->id, 'Faculty', 5);

        $modules = $this->svc()->topModules(30);

        $this->assertSame(['leave', 'dtr'], array_column($modules, 'module_key'));
        $this->assertSame(10, $modules[0]['requests']);
        $this->assertSame(2, $modules[0]['users']);
        $this->assertSame(100, $modules[0]['avgMs']);
        $this->assertSame(20.0, $modules[0]['errorPct']);
    }

    public function test_top_modules_hides_rows_recorded_under_generated_route_names(): void
    {
        $this->row('2026-12-10 09:00:00', 'leave', null, 'Faculty', 3);
        $this->row('2026-12-10 09:00:00', 'generated::h8UoURHnD6U9Au6V', null, 'Faculty', 99);

        $this->assertSame(['leave'], array_column($this->svc()->topModules(30), 'module_key'));
    }

    public function test_null_and_deleted_user_labels(): void
    {
        $this->row('2026-12-10 09:00:00', 'leave', null, 'Student', 9);
        $this->row('2026-12-10 09:00:00', 'leave', 999999, 'Faculty', 4); // user no longer exists

        $users = $this->svc()->topUsers(30);

        $this->assertSame('Students & parents', $users[0]['name']);
        $this->assertSame('Former user', $users[1]['name']);
    }

    public function test_top_users_resolve_names(): void
    {
        $u = User::factory()->create();
        $this->row('2026-12-10 09:00:00', 'leave', $u->id, 'Faculty', 4);
        $this->row('2026-12-10 10:00:00', 'dtr', $u->id, 'Faculty', 6);

        $users = $this->svc()->topUsers(30);

        $this->assertSame($u->name, $users[0]['name']);
        $this->assertSame(10, $users[0]['requests']);
        $this->assertSame(2, $users[0]['modules']);
    }

    public function test_heatmap_buckets_in_manila_time(): void
    {
        $this->assertSame('Asia/Manila', config('app.timezone'));
        $this->row('2026-12-07 09:00:00', 'leave', null, 'Faculty', 7); // Monday 09:00 Manila

        $heatmap = $this->svc()->heatmap(30);

        $this->assertSame(7, $heatmap['cells'][0][9]);
        $this->assertSame(7, $heatmap['max']);
    }

    public function test_heatmap_single_week_range_renders(): void
    {
        $this->row('2026-12-14 10:00:00', 'leave', null, 'Faculty', 3); // Monday, inside a 7-day range

        $this->assertSame(3, $this->svc()->heatmap(7)['cells'][0][10]);
    }

    public function test_busiest_two_hour_window(): void
    {
        $this->row('2026-12-08 08:00:00', 'leave', null, 'Faculty', 5); // Tuesday
        $this->row('2026-12-08 09:00:00', 'leave', null, 'Faculty', 6);
        $this->row('2026-12-08 15:00:00', 'leave', null, 'Faculty', 4);

        $this->assertSame(['weekday' => 'Tue', 'startHour' => 8, 'endHour' => 10, 'requests' => 11], $this->svc()->busiest(30));
    }

    public function test_role_mix_sums_to_100(): void
    {
        $this->row('2026-12-10 09:00:00', 'leave', null, 'Faculty', 1);
        $this->row('2026-12-10 09:00:00', 'dtr', null, 'Staff', 1);
        $this->row('2026-12-10 09:00:00', 'dtr', null, 'Student', 1);

        $this->assertEqualsWithDelta(100.0, array_sum(array_column($this->svc()->roleMix(30), 'sharePct')), 0.2);
    }

    public function test_rows_outside_the_range_are_excluded(): void
    {
        $this->row('2026-10-01 09:00:00', 'old', null, 'Faculty', 50);
        $this->row('2026-12-10 09:00:00', 'leave', null, 'Faculty', 1);

        $this->assertSame(['leave'], array_column($this->svc()->topModules(30), 'module_key'));
    }
}
