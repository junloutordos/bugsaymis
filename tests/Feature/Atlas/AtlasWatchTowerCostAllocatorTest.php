<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use App\Models\Atlas\AtlasUsageHourly;
use App\Services\Atlas\AtlasWatchTowerCostAllocator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AtlasWatchTowerCostAllocatorTest extends TestCase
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

    private function cost(string $service, float $amount): void
    {
        AtlasCostDaily::create(['usage_date' => '2026-12-10', 'service' => $service, 'amount' => $amount, 'fetched_at' => now()]);
    }

    private function usage(string $module, int $ms, int $dbms): void
    {
        AtlasUsageHourly::create(['hour_bucket' => '2026-12-10 10:00:00', 'module_key' => $module, 'user_id' => null, 'role_name' => 'Faculty', 'requests' => 1, 'total_ms' => $ms, 'db_ms' => $dbms]);
    }

    private function rowFor(array $result, string $key): ?array
    {
        return collect($result['rows'])->firstWhere('module_key', $key);
    }

    public function test_not_ready_when_no_usage_rows(): void
    {
        $this->cost('Amazon Elastic Container Service', 100);

        $result = (new AtlasWatchTowerCostAllocator())->allocate(30);

        $this->assertFalse($result['ready']);
        $this->assertSame([], $result['rows']);
        $this->assertSame(100.0, $result['unallocated']);
    }

    public function test_zero_total_ms_is_not_ready_and_does_not_divide_by_zero(): void
    {
        $this->cost('Amazon Elastic Container Service', 100);
        $this->usage('leave', 0, 0);

        $result = (new AtlasWatchTowerCostAllocator())->allocate(30);

        $this->assertFalse($result['ready']);
    }

    public function test_shares_sum_to_total_cost(): void
    {
        $this->cost('Amazon Elastic Container Service', 100);
        $this->cost('Amazon Relational Database Service', 50);
        $this->cost('Amazon Rekognition', 10);
        $this->usage('leave', 300, 100);
        $this->usage('dtr', 100, 300);

        $result = (new AtlasWatchTowerCostAllocator())->allocate(30);

        $this->assertTrue($result['ready']);
        $this->assertEqualsWithDelta(160.0, array_sum(array_column($result['rows'], 'total')) + $result['unallocated'], 0.01);
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($result['rows'], 'sharePct')), 0.3);
    }

    public function test_database_split_uses_db_ms_and_shared_uses_total_ms(): void
    {
        $this->cost('Amazon Elastic Container Service', 100);
        $this->cost('Amazon Relational Database Service', 40);
        $this->usage('leave', 300, 100);
        $this->usage('dtr', 100, 300);

        $result = (new AtlasWatchTowerCostAllocator())->allocate(30);

        $leave = $this->rowFor($result, 'leave');
        $dtr = $this->rowFor($result, 'dtr');
        $this->assertSame(75.0, $leave['shared']);
        $this->assertSame(10.0, $leave['database']);
        $this->assertSame(25.0, $dtr['shared']);
        $this->assertSame(30.0, $dtr['database']);
    }

    public function test_direct_service_goes_only_to_its_module(): void
    {
        $this->cost('Amazon Elastic Container Service', 100);
        $this->cost('Amazon Rekognition', 12);
        $this->usage('leave', 300, 100);

        $result = (new AtlasWatchTowerCostAllocator())->allocate(30);

        $this->assertSame(12.0, $this->rowFor($result, 'online_punch')['direct']);
        $this->assertSame(0.0, $this->rowFor($result, 'leave')['direct']);
    }
}
