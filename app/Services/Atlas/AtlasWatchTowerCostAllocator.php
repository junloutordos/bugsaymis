<?php

namespace App\Services\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use App\Models\Atlas\AtlasUsageHourly;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * ESTIMATED cost per Atlas module. AWS bills per service, not per module, so shared infrastructure is split by
 * each module's share of request time (RDS by database time) and a few services are assigned directly.
 */
class AtlasWatchTowerCostAllocator
{
    private const TTL = 21600;

    /**
     * @return array{ready:bool, rows:array<int,array{module_key:string,module_name:string,direct:float,shared:float,database:float,total:float,sharePct:float}>, unallocated:float, method:array<int,string>}
     */
    public function allocate(int $days): array
    {
        return Cache::remember("atlas.cost.allocation.{$days}", self::TTL, fn () => $this->compute($days));
    }

    private function compute(int $days): array
    {
        $method = (array) config('watchtower-cost.method', []);
        $since = Carbon::now('UTC')->startOfDay()->subDays($days - 1);

        $costs = AtlasCostDaily::where('usage_date', '>=', $since->toDateString())
            ->selectRaw('service, SUM(amount) as total')->groupBy('service')->pluck('total', 'service')
            ->map(fn ($v) => (float) $v);
        $totalCost = round($costs->sum(), 4);

        $usage = AtlasUsageHourly::where('hour_bucket', '>=', $since->copy()->setTimezone(config('app.timezone'))->startOfDay())
            ->selectRaw('module_key, SUM(total_ms) as ms, SUM(db_ms) as dbms')->groupBy('module_key')->get();
        $sumMs = (float) $usage->sum('ms');
        $sumDb = (float) $usage->sum('dbms');

        if ($totalCost <= 0 || $sumMs <= 0) {
            return ['ready' => false, 'rows' => [], 'unallocated' => $totalCost, 'method' => $method];
        }

        $rows = [];
        $blank = fn () => ['direct' => 0.0, 'shared' => 0.0, 'database' => 0.0];
        foreach ($usage as $u) {
            $rows[$u->module_key] = $blank();
        }

        foreach ($costs as $service => $amount) {
            $directModule = $this->directModule($service);
            if ($directModule !== null) {
                $rows[$directModule] ??= $blank();
                $rows[$directModule]['direct'] += $amount;
                continue;
            }

            $isDb = in_array($service, (array) config('watchtower-cost.database_services', []), true);
            $useDb = $isDb && $sumDb > 0;
            foreach ($usage as $u) {
                $share = $useDb ? ((float) $u->dbms / $sumDb) : ((float) $u->ms / $sumMs);
                $rows[$u->module_key][$isDb ? 'database' : 'shared'] += $amount * $share;
            }
        }

        $allocated = 0.0;
        $out = [];
        foreach ($rows as $key => $r) {
            $total = $r['direct'] + $r['shared'] + $r['database'];
            $allocated += $total;
            $out[] = [
                'module_key' => $key,
                'module_name' => $this->moduleName($key),
                'direct' => round($r['direct'], 2),
                'shared' => round($r['shared'], 2),
                'database' => round($r['database'], 2),
                'total' => round($total, 2),
                'sharePct' => 0.0,
            ];
        }
        foreach ($out as &$row) {
            $row['sharePct'] = $allocated > 0 ? round($row['total'] / $allocated * 100, 1) : 0.0;
        }
        unset($row);
        usort($out, fn ($a, $b) => $b['total'] <=> $a['total']);

        return ['ready' => true, 'rows' => $out, 'unallocated' => round($totalCost - $allocated, 2), 'method' => $method];
    }

    private function directModule(string $service): ?string
    {
        foreach ((array) config('watchtower-cost.direct', []) as $pattern => $module) {
            if (Str::is($pattern, $service)) {
                return $module;
            }
        }

        return null;
    }

    private function moduleName(string $key): string
    {
        $module = collect((array) config('atlas-modules.modules', []))->firstWhere('key', $key);

        return $module['name'] ?? Str::headline($key);
    }
}
