<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use App\Models\Atlas\AtlasUsageHourly;
use App\Models\SystemSetting;
use App\Services\Atlas\AtlasWatchTowerInsights;
use App\Services\Mfa\MfaCoverageService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AtlasWatchTowerInsightsTest extends TestCase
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

    private function insights(int $notEnrolled = 0): AtlasWatchTowerInsights
    {
        $this->mock(MfaCoverageService::class, fn ($m) => $m->shouldReceive('summary')->with(false)->andReturn(['notEnrolled' => $notEnrolled]));

        return app(AtlasWatchTowerInsights::class);
    }

    private function spike(string $service): void
    {
        foreach (range(3, 16) as $ago) {
            AtlasCostDaily::create(['usage_date' => Carbon::now('UTC')->subDays($ago)->toDateString(), 'service' => $service, 'amount' => 5, 'fetched_at' => now()]);
        }
        foreach (range(0, 2) as $ago) {
            AtlasCostDaily::create(['usage_date' => Carbon::now('UTC')->subDays($ago)->toDateString(), 'service' => $service, 'amount' => 9, 'fetched_at' => now()]);
        }
    }

    public function test_no_data_returns_empty_not_error(): void
    {
        $this->assertSame([], $this->insights()->insights(true, true));
        $this->assertSame([], $this->insights()->attention([], true, true));
    }

    public function test_peak_insight_text(): void
    {
        AtlasUsageHourly::create(['hour_bucket' => '2026-12-08 08:00:00', 'module_key' => 'leave', 'user_id' => null, 'role_name' => 'Faculty', 'requests' => 5]);
        AtlasUsageHourly::create(['hour_bucket' => '2026-12-08 09:00:00', 'module_key' => 'leave', 'user_id' => null, 'role_name' => 'Faculty', 'requests' => 6]);

        $items = $this->insights()->insights(false, true);

        $this->assertSame('Peak is Tue 08:00–10:00', $items[0]['title']);
    }

    public function test_cost_and_usage_insights_hidden_without_permission(): void
    {
        $this->spike('Amazon Rekognition');
        AtlasUsageHourly::create(['hour_bucket' => '2026-12-08 08:00:00', 'module_key' => 'leave', 'user_id' => null, 'role_name' => 'Faculty', 'requests' => 5]);

        $this->assertSame([], $this->insights()->insights(false, false));
    }

    public function test_anomaly_insight_per_service(): void
    {
        $this->spike('Amazon Rekognition');

        $items = $this->insights()->insights(true, false);

        $this->assertCount(1, $items);
        $this->assertSame('warning', $items[0]['tone']);
        $this->assertStringContainsString('Amazon Rekognition is up 80% vs the prior 14 days', $items[0]['title']);
    }

    public function test_budget_80_and_100_thresholds(): void
    {
        SystemSetting::create(['key' => 'watchtower.monthly_budget_usd', 'value' => 100, 'group' => 'watchtower']);
        AtlasCostDaily::create(['usage_date' => '2026-12-02', 'service' => 'A', 'amount' => 85, 'fetched_at' => now()]);
        $this->assertSame('warning', $this->insights()->insights(true, false)[0]['tone']);

        Cache::flush();
        AtlasCostDaily::create(['usage_date' => '2026-12-03', 'service' => 'A', 'amount' => 20, 'fetched_at' => now()]);
        $this->assertSame('danger', $this->insights()->insights(true, false)[0]['tone']);
    }

    public function test_mfa_insight_when_staff_not_enrolled(): void
    {
        $items = $this->insights(71)->insights(false, false);

        $this->assertStringContainsString('71 staff have not set up two-step sign-in', $items[0]['title']);
    }

    public function test_attention_is_ordered_by_tone_and_capped_at_8(): void
    {
        foreach (range(1, 9) as $i) {
            $this->spike("Service $i");
        }

        $items = $this->insights()->attention(['failedJobs' => 2, 'exceptions' => 1], true, false);

        $this->assertCount(8, $items);
        $this->assertSame('danger', $items[0]['tone']);
        $this->assertSame('failed-jobs', $items[0]['id']);
        $tones = array_column($items, 'tone');
        $sorted = $tones;
        usort($sorted, fn ($a, $b) => ['danger' => 0, 'warning' => 1, 'info' => 2][$a] <=> ['danger' => 0, 'warning' => 1, 'info' => 2][$b]);
        $this->assertSame($sorted, $tones);
    }
}
