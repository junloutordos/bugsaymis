<?php

namespace App\Services\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use Aws\CostExplorer\CostExplorerClient;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Copies AWS Cost Explorer (daily, by service, UnblendedCost, USD) into atlas_cost_daily.
 * Only ever called by the scheduled `atlas:cost-sync` command — never from a page request.
 */
class AtlasWatchTowerCostSyncService
{
    private const MIN_AMOUNT = 0.0001;

    private const HTTP_TIMEOUT = 10;

    public function __construct(private readonly ?CostExplorerClient $client = null) {}

    /** @return array{rows:int, ok:bool, error:?string} */
    public function sync(int $days = 14): array
    {
        try {
            $client = $this->client ?? $this->makeClient();
            $start = Carbon::now('UTC')->subDays($days)->toDateString();
            $end = Carbon::now('UTC')->addDay()->toDateString(); // End is exclusive

            $result = $client->getCostAndUsage([
                'TimePeriod' => ['Start' => $start, 'End' => $end],
                'Granularity' => 'DAILY',
                'Metrics' => ['UnblendedCost'],
                'GroupBy' => [['Type' => 'DIMENSION', 'Key' => 'SERVICE']],
            ]);

            $rows = 0;
            $now = now();
            foreach ($result['ResultsByTime'] ?? [] as $period) {
                $date = substr($period['TimePeriod']['Start'], 0, 10);
                foreach ($period['Groups'] ?? [] as $group) {
                    $amount = (float) ($group['Metrics']['UnblendedCost']['Amount'] ?? 0);
                    if (abs($amount) < self::MIN_AMOUNT) {
                        continue;
                    }
                    AtlasCostDaily::updateOrCreate(
                        ['usage_date' => $date, 'service' => $group['Keys'][0]],
                        ['amount' => $amount, 'unit' => 'USD', 'fetched_at' => $now],
                    );
                    $rows++;
                }
            }

            $this->storeForecast($client);

            return ['rows' => $rows, 'ok' => true, 'error' => null];
        } catch (Throwable $e) {
            Log::warning('atlas cost sync failed: '.$e->getMessage());

            return ['rows' => 0, 'ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function fetchedAt(): ?Carbon
    {
        $value = AtlasCostDaily::max('fetched_at');

        return $value ? Carbon::parse($value) : null;
    }

    /** AWS's forecast covers only the REMAINING days of the month; month-end total = month-to-date + this. */
    private function storeForecast(CostExplorerClient $client): void
    {
        try {
            $tomorrow = Carbon::now('UTC')->addDay();
            $monthEnd = Carbon::now('UTC')->addMonthNoOverflow()->startOfMonth();
            if ($tomorrow->gte($monthEnd)) {
                return; // last day of the month — nothing left to forecast
            }

            $result = $client->getCostForecast([
                'TimePeriod' => ['Start' => $tomorrow->toDateString(), 'End' => $monthEnd->toDateString()],
                'Metric' => 'UNBLENDED_COST',
                'Granularity' => 'MONTHLY',
            ]);

            Cache::forever('atlas.cost.forecast', [
                'amount' => (float) ($result['Total']['Amount'] ?? 0),
                'month' => Carbon::now('UTC')->format('Y-m'),
                'asOf' => now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            Log::info('atlas cost forecast unavailable: '.$e->getMessage());
        }
    }

    private function makeClient(): CostExplorerClient
    {
        return new CostExplorerClient([
            'version' => 'latest',
            'region' => 'us-east-1', // Cost Explorer is a global service served from us-east-1
            'http' => ['timeout' => self::HTTP_TIMEOUT, 'connect_timeout' => self::HTTP_TIMEOUT],
        ]);
    }
}
