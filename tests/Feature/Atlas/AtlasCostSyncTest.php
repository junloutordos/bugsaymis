<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use App\Services\Atlas\AtlasWatchTowerCostSyncService;
use Aws\CommandInterface;
use Aws\CostExplorer\CostExplorerClient;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AtlasCostSyncTest extends TestCase
{
    use RefreshDatabase;

    private MockHandler $mock;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->mock = new MockHandler();
    }

    private function service(): AtlasWatchTowerCostSyncService
    {
        $client = new CostExplorerClient([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'x', 'secret' => 'y'],
            'handler' => $this->mock,
        ]);

        return new AtlasWatchTowerCostSyncService($client);
    }

    private function costResult(array $days): Result
    {
        $results = [];
        foreach ($days as $date => $services) {
            $groups = [];
            foreach ($services as $service => $amount) {
                $groups[] = ['Keys' => [$service], 'Metrics' => ['UnblendedCost' => ['Amount' => (string) $amount, 'Unit' => 'USD']]];
            }
            $results[] = ['TimePeriod' => ['Start' => $date, 'End' => $date], 'Groups' => $groups];
        }

        return new Result(['ResultsByTime' => $results]);
    }

    private function forecastResult(string $amount): Result
    {
        return new Result(['Total' => ['Amount' => $amount, 'Unit' => 'USD']]);
    }

    public function test_sync_upserts_rows_by_day_and_service(): void
    {
        $this->mock->append($this->costResult([
            '2026-12-01' => ['Amazon Elastic Container Service' => 4.5, 'Amazon Relational Database Service' => 2.25],
            '2026-12-02' => ['Amazon Elastic Container Service' => 4.75],
        ]));
        $this->mock->append($this->forecastResult('120.50'));

        $result = $this->service()->sync(14);

        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['rows']);
        $this->assertSame(3, AtlasCostDaily::count());
        $this->assertSame(2.25, (float) AtlasCostDaily::where('service', 'Amazon Relational Database Service')->value('amount'));
    }

    public function test_sync_twice_does_not_duplicate_and_overwrites_changed_amounts(): void
    {
        $this->mock->append($this->costResult(['2026-12-01' => ['Amazon S3' => 1.00]]), $this->forecastResult('10'));
        $this->service()->sync(14);
        $this->mock->append($this->costResult(['2026-12-01' => ['Amazon S3' => 1.40]]), $this->forecastResult('10'));
        $this->service()->sync(14);

        $this->assertSame(1, AtlasCostDaily::count());
        $this->assertSame(1.4, (float) AtlasCostDaily::first()->amount);
    }

    public function test_sync_skips_zero_amounts(): void
    {
        $this->mock->append($this->costResult(['2026-12-01' => ['Amazon S3' => 0.00001, 'AWS Support' => 3]]), $this->forecastResult('10'));
        $this->service()->sync(14);

        $this->assertSame(['AWS Support'], AtlasCostDaily::pluck('service')->all());
    }

    public function test_sync_stores_aws_forecast_and_survives_forecast_failure(): void
    {
        $this->mock->append($this->costResult(['2026-12-01' => ['Amazon S3' => 1]]), $this->forecastResult('120.50'));
        $this->service()->sync(14);
        $this->assertSame(120.5, (float) Cache::get('atlas.cost.forecast')['amount']);

        $this->mock->append($this->costResult(['2026-12-01' => ['Amazon S3' => 1]]), new AwsException('forecast denied', $this->createMock(CommandInterface::class)));
        $result = $this->service()->sync(14);
        $this->assertTrue($result['ok']);
    }

    public function test_sync_failure_keeps_existing_rows_and_reports_error(): void
    {
        AtlasCostDaily::create(['usage_date' => '2026-12-01', 'service' => 'Amazon S3', 'amount' => 1.5, 'fetched_at' => now()]);
        $this->mock->append(new AwsException('AccessDenied', $this->createMock(CommandInterface::class)));

        $result = $this->service()->sync(14);

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['error']);
        $this->assertSame(1, AtlasCostDaily::count());
    }

    public function test_command_exits_zero_on_aws_error(): void
    {
        $this->mock->append(new AwsException('AccessDenied', $this->createMock(CommandInterface::class)));
        $this->app->instance(AtlasWatchTowerCostSyncService::class, $this->service());

        $this->artisan('atlas:cost-sync')->assertExitCode(0);
    }
}
