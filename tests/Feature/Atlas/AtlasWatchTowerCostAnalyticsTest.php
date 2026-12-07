<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use App\Models\SystemSetting;
use App\Services\Atlas\AtlasWatchTowerCostAnalytics;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AtlasWatchTowerCostAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cost(string $date, string $service, float $amount): void
    {
        AtlasCostDaily::create(['usage_date' => $date, 'service' => $service, 'amount' => $amount, 'fetched_at' => now()]);
    }

    private function svc(): AtlasWatchTowerCostAnalytics
    {
        return new AtlasWatchTowerCostAnalytics();
    }

    public function test_empty_table_returns_has_data_false_without_errors(): void
    {
        $summary = $this->svc()->summary(30);

        $this->assertFalse($summary['hasData']);
        $this->assertSame(0.0, $summary['monthToDate']);
        $this->assertNull($summary['forecast']);
        $this->assertNull($summary['monthOverMonthPct']);
        $this->assertNull($summary['asOf']);
        $this->assertSame([], $this->svc()->byService(30));
        $this->assertSame([], $this->svc()->dailyTrend(30));
        $this->assertSame([], $this->svc()->topMovers());
        $this->assertSame([], $this->svc()->anomalies());
    }

    public function test_month_to_date_sums_current_month_only(): void
    {
        $this->cost('2026-12-01', 'A', 10);
        $this->cost('2026-12-10', 'A', 5);
        $this->cost('2026-11-30', 'A', 100);

        $this->assertSame(15.0, $this->svc()->summary(30)['monthToDate']);
    }

    public function test_projection_when_no_aws_forecast(): void
    {
        $this->cost('2026-12-01', 'A', 10);
        $this->cost('2026-12-02', 'A', 10);

        $summary = $this->svc()->summary(30);

        $this->assertSame('projected', $summary['forecast']['source']);
        $this->assertSame(310.0, $summary['forecast']['amount']); // 20 / 2 days * 31 days
    }

    public function test_aws_forecast_is_added_to_month_to_date(): void
    {
        $this->cost('2026-12-01', 'A', 20);
        Cache::forever('atlas.cost.forecast', ['amount' => 100.0, 'month' => '2026-12', 'asOf' => now()->toIso8601String()]);

        $summary = $this->svc()->summary(30);

        $this->assertSame('aws', $summary['forecast']['source']);
        $this->assertSame(120.0, $summary['forecast']['amount']);
    }

    public function test_stale_aws_forecast_from_another_month_is_ignored(): void
    {
        $this->cost('2026-12-01', 'A', 20);
        Cache::forever('atlas.cost.forecast', ['amount' => 999.0, 'month' => '2026-11', 'asOf' => now()->toIso8601String()]);

        $this->assertSame('projected', $this->svc()->summary(30)['forecast']['source']);
    }

    public function test_mom_is_null_when_last_month_is_zero_and_computed_otherwise(): void
    {
        $this->cost('2026-12-01', 'A', 10);
        $this->assertNull($this->svc()->summary(30)['monthOverMonthPct']);

        Cache::flush();
        $this->cost('2026-11-10', 'A', 155); // last month total 155; December projects to 10/1*31 = 310
        $this->assertSame(100.0, $this->svc()->summary(30)['monthOverMonthPct']);
    }

    public function test_budget_burn_pct(): void
    {
        SystemSetting::create(['key' => 'watchtower.monthly_budget_usd', 'value' => 100, 'group' => 'watchtower']);
        $this->cost('2026-12-02', 'A', 25);

        $budget = $this->svc()->summary(30)['budget'];

        $this->assertSame(100.0, $budget['limit']);
        $this->assertSame(25.0, $budget['burnPct']);
    }

    public function test_by_service_folds_under_one_percent_into_other_and_sums_to_total(): void
    {
        $this->cost('2026-12-10', 'Big', 100);
        $this->cost('2026-12-10', 'Tiny1', 0.5);
        $this->cost('2026-12-10', 'Tiny2', 0.4);

        $rows = $this->svc()->byService(30);

        $this->assertSame(['Big', 'Other'], array_column($rows, 'service'));
        $this->assertEqualsWithDelta(100.9, array_sum(array_column($rows, 'amount')), 0.001);
        $this->assertEqualsWithDelta(0.9, $rows[1]['amount'], 0.001);
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($rows, 'sharePct')), 0.2);
    }

    public function test_daily_trend_groups_services_per_day(): void
    {
        $this->cost('2026-12-10', 'A', 3);
        $this->cost('2026-12-10', 'B', 2);
        $this->cost('2026-12-11', 'A', 4);

        $trend = $this->svc()->dailyTrend(30);

        $this->assertSame(['2026-12-10', '2026-12-11'], array_column($trend, 'date'));
        $this->assertSame(5.0, $trend[0]['total']);
        $this->assertSame(['A' => 3.0, 'B' => 2.0], $trend[0]['services']);
    }

    public function test_top_movers_compare_last_7_days_with_previous_7(): void
    {
        $this->cost('2026-12-14', 'Up', 10);   // current window (Dec 9..15)
        $this->cost('2026-12-05', 'Up', 4);    // previous window (Dec 2..8)
        $this->cost('2026-12-14', 'Flat', 1);
        $this->cost('2026-12-05', 'Flat', 1);

        $movers = $this->svc()->topMovers();

        $this->assertSame('Up', $movers[0]['service']);
        $this->assertSame(6.0, $movers[0]['deltaUsd']);
        $this->assertSame(150.0, $movers[0]['deltaPct']);
    }

    public function test_anomaly_flags_service_over_40_pct_and_2_usd(): void
    {
        foreach (range(3, 16) as $ago) { // previous 14 days: 5/day
            $this->cost(Carbon::now('UTC')->subDays($ago)->toDateString(), 'Spiky', 5);
        }
        foreach (range(0, 2) as $ago) {  // last 3 days: 9/day
            $this->cost(Carbon::now('UTC')->subDays($ago)->toDateString(), 'Spiky', 9);
        }

        $anomalies = $this->svc()->anomalies();

        $this->assertSame(['Spiky'], array_column($anomalies, 'service'));
        $this->assertEqualsWithDelta(4.0, $anomalies[0]['deltaUsd'], 0.001);
        $this->assertEqualsWithDelta(80.0, $anomalies[0]['deltaPct'], 0.001);
    }

    public function test_anomaly_ignores_small_dollar_change_even_when_percentage_is_large(): void
    {
        foreach (range(3, 16) as $ago) {
            $this->cost(Carbon::now('UTC')->subDays($ago)->toDateString(), 'Small', 0.1);
        }
        foreach (range(0, 2) as $ago) {
            $this->cost(Carbon::now('UTC')->subDays($ago)->toDateString(), 'Small', 0.4);
        }

        $this->assertSame([], $this->svc()->anomalies());
    }
}
