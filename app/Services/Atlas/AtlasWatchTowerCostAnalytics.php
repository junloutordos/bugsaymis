<?php

namespace App\Services\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only analytics over atlas_cost_daily. Never calls AWS. All dates are UTC (as Cost Explorer reports them).
 * Results are cached 6 hours.
 */
class AtlasWatchTowerCostAnalytics
{
    private const TTL = 21600;

    private const OTHER = 'Other';

    private const ANOMALY_MIN_PCT = 40.0;

    private const ANOMALY_MIN_USD_PER_DAY = 2.0;

    /** @return array{hasData:bool, monthToDate:float, forecast:?array{amount:float,source:string}, lastMonth:float, monthOverMonthPct:?float, budget:?array{limit:float,burnPct:float}, asOf:?string} */
    public function summary(int $days): array
    {
        return Cache::remember("atlas.cost.summary.{$days}", self::TTL, function () {
            $today = $this->today();
            $monthStart = $today->copy()->startOfMonth();

            $monthRows = AtlasCostDaily::where('usage_date', '>=', $monthStart->toDateString())->get();
            $mtd = round((float) $monthRows->sum('amount'), 2);
            $daysWithData = $monthRows->pluck('usage_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->count();

            $lastMonthStart = $monthStart->copy()->subMonthNoOverflow();
            $lastMonth = round((float) AtlasCostDaily::whereBetween('usage_date', [$lastMonthStart->toDateString(), $monthStart->copy()->subDay()->toDateString()])->sum('amount'), 2);

            $forecast = $this->forecast($mtd, $daysWithData, $today);
            $mom = ($forecast && $lastMonth > 0) ? round(($forecast['amount'] - $lastMonth) / $lastMonth * 100, 1) : null;

            $limit = WatchTowerAccess::budgetUsd();
            $fetchedAt = AtlasCostDaily::max('fetched_at');

            return [
                'hasData' => AtlasCostDaily::exists(),
                'monthToDate' => $mtd,
                'forecast' => $forecast,
                'lastMonth' => $lastMonth,
                'monthOverMonthPct' => $mom,
                'budget' => $limit ? ['limit' => $limit, 'burnPct' => round($mtd / $limit * 100, 1)] : null,
                'asOf' => $fetchedAt ? Carbon::parse($fetchedAt)->toIso8601String() : null,
            ];
        });
    }

    /** @return array<int,array{service:string,amount:float,sharePct:float}> sorted desc; services under 1% folded into "Other" */
    public function byService(int $days): array
    {
        return Cache::remember("atlas.cost.byService.{$days}", self::TTL, function () use ($days) {
            $totals = AtlasCostDaily::where('usage_date', '>=', $this->since($days))
                ->selectRaw('service, SUM(amount) as total')->groupBy('service')->pluck('total', 'service')
                ->map(fn ($v) => (float) $v)->sortDesc();

            $grand = $totals->sum();
            if ($grand <= 0) {
                return [];
            }

            $rows = [];
            $other = 0.0;
            foreach ($totals as $service => $amount) {
                if ($amount / $grand < 0.01) {
                    $other += $amount;
                    continue;
                }
                $rows[] = ['service' => $service, 'amount' => round($amount, 4), 'sharePct' => round($amount / $grand * 100, 1)];
            }
            if ($other > 0) {
                $rows[] = ['service' => self::OTHER, 'amount' => round($other, 4), 'sharePct' => round($other / $grand * 100, 1)];
            }

            return $rows;
        });
    }

    /** @return array<int,array{date:string,total:float,services:array<string,float>}> */
    public function dailyTrend(int $days): array
    {
        return Cache::remember("atlas.cost.trend.{$days}", self::TTL, function () use ($days) {
            $byDate = [];
            foreach (AtlasCostDaily::where('usage_date', '>=', $this->since($days))->orderBy('usage_date')->get() as $row) {
                $date = Carbon::parse($row->usage_date)->toDateString();
                $byDate[$date]['services'][$row->service] = (float) $row->amount;
            }

            $trend = [];
            foreach ($byDate as $date => $data) {
                $trend[] = ['date' => $date, 'total' => round(array_sum($data['services']), 4), 'services' => $data['services']];
            }

            return $trend;
        });
    }

    /** @return array<int,array{service:string,current:float,previous:float,deltaUsd:float,deltaPct:?float}> top 5 by absolute change, last 7 days vs the 7 before */
    public function topMovers(): array
    {
        return Cache::remember('atlas.cost.movers', self::TTL, function () {
            $today = $this->today();
            $current = $this->sumByService($today->copy()->subDays(6), $today);
            $previous = $this->sumByService($today->copy()->subDays(13), $today->copy()->subDays(7));

            $movers = [];
            foreach (array_unique(array_merge(array_keys($current), array_keys($previous))) as $service) {
                $cur = $current[$service] ?? 0.0;
                $prev = $previous[$service] ?? 0.0;
                $movers[] = [
                    'service' => $service,
                    'current' => round($cur, 2),
                    'previous' => round($prev, 2),
                    'deltaUsd' => round($cur - $prev, 2),
                    'deltaPct' => $prev > 0 ? round(($cur - $prev) / $prev * 100, 1) : null,
                ];
            }
            usort($movers, fn ($a, $b) => abs($b['deltaUsd']) <=> abs($a['deltaUsd']));

            return array_values(array_slice(array_filter($movers, fn ($m) => $m['deltaUsd'] != 0.0), 0, 5));
        });
    }

    /**
     * Service whose 3-day daily average is more than 40% AND more than $2/day above its prior 14-day daily average.
     *
     * @return array<int,array{service:string,avg3d:float,avg14d:float,deltaUsd:float,deltaPct:float}>
     */
    public function anomalies(): array
    {
        return Cache::remember('atlas.cost.anomalies', self::TTL, function () {
            $today = $this->today();
            $recent = $this->sumByService($today->copy()->subDays(2), $today);
            $prior = $this->sumByService($today->copy()->subDays(16), $today->copy()->subDays(3));

            $found = [];
            foreach ($recent as $service => $sum) {
                $avg3 = $sum / 3;
                $avg14 = ($prior[$service] ?? 0.0) / 14;
                $delta = $avg3 - $avg14;
                $pct = $avg14 > 0 ? $delta / $avg14 * 100 : null;
                // A brand-new service with no history counts as a +∞% change; only the dollar floor applies.
                if ($delta > self::ANOMALY_MIN_USD_PER_DAY && ($pct === null || $pct > self::ANOMALY_MIN_PCT)) {
                    $found[] = [
                        'service' => $service,
                        'avg3d' => round($avg3, 2),
                        'avg14d' => round($avg14, 2),
                        'deltaUsd' => round($delta, 2),
                        'deltaPct' => $pct === null ? 100.0 : round($pct, 1),
                    ];
                }
            }
            usort($found, fn ($a, $b) => $b['deltaUsd'] <=> $a['deltaUsd']);

            return $found;
        });
    }

    private function forecast(float $mtd, int $daysWithData, Carbon $today): ?array
    {
        if ($daysWithData === 0) {
            return null;
        }

        $aws = Cache::get('atlas.cost.forecast');
        if (is_array($aws) && ($aws['month'] ?? null) === $today->format('Y-m')) {
            return ['amount' => round($mtd + (float) $aws['amount'], 2), 'source' => 'aws'];
        }

        return ['amount' => round($mtd / $daysWithData * $today->daysInMonth, 2), 'source' => 'projected'];
    }

    /** @return array<string,float> */
    private function sumByService(Carbon $from, Carbon $to): array
    {
        return AtlasCostDaily::whereBetween('usage_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('service, SUM(amount) as total')->groupBy('service')->pluck('total', 'service')
            ->map(fn ($v) => (float) $v)->all();
    }

    private function since(int $days): string
    {
        return $this->today()->copy()->subDays($days - 1)->toDateString();
    }

    private function today(): Carbon
    {
        return Carbon::now('UTC')->startOfDay();
    }
}
