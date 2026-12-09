<?php

namespace App\Services\Atlas;

use App\Models\Atlas\AtlasUsageHourly;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Read-only analytics over atlas_usage_hourly. hour_bucket is stored in the application timezone (Asia/Manila),
 * so weekday/hour labels need no conversion. Results are cached 5 minutes per range.
 */
class AtlasWatchTowerUsageAnalytics
{
    private const TTL = 300;

    private const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public function hasData(): bool
    {
        return AtlasUsageHourly::exists();
    }

    /** @return array<int,array{module_key:string,module_name:string,requests:int,users:int,avgMs:int,errorPct:float}> */
    public function topModules(int $days, int $limit = 10): array
    {
        return Cache::remember("atlas.usage.modules.{$days}.{$limit}", self::TTL, function () use ($days, $limit) {
            return AtlasUsageHourly::where('hour_bucket', '>=', $this->since($days))
                ->where('module_key', 'not like', 'generated::%') // rows recorded before unnamed routes were skipped
                ->selectRaw('module_key, SUM(requests) as req, SUM(error_count) as err, SUM(total_ms) as ms, COUNT(DISTINCT user_id) as users')
                ->groupBy('module_key')->orderByDesc('req')->limit($limit)->get()
                ->map(fn ($r) => [
                    'module_key' => $r->module_key,
                    'module_name' => $this->moduleName($r->module_key),
                    'requests' => (int) $r->req,
                    'users' => (int) $r->users,
                    'avgMs' => $r->req > 0 ? (int) round($r->ms / $r->req) : 0,
                    'errorPct' => $r->req > 0 ? round($r->err / $r->req * 100, 1) : 0.0,
                ])->all();
        });
    }

    /** @return array<int,array{user_id:?int,name:string,role:string,requests:int,modules:int,lastSeen:string}> */
    public function topUsers(int $days, int $limit = 15): array
    {
        return Cache::remember("atlas.usage.users.{$days}.{$limit}", self::TTL, function () use ($days, $limit) {
            $rows = AtlasUsageHourly::where('hour_bucket', '>=', $this->since($days))
                ->selectRaw('user_id, MAX(role_name) as role, SUM(requests) as req, COUNT(DISTINCT module_key) as modules, MAX(hour_bucket) as last_seen')
                ->groupBy('user_id')->orderByDesc('req')->limit($limit)->get();

            $names = User::whereIn('id', $rows->pluck('user_id')->filter())->pluck('name', 'id');

            return $rows->map(fn ($r) => [
                'user_id' => $r->user_id ? (int) $r->user_id : null,
                'name' => $r->user_id === null ? 'Students & parents' : ($names[$r->user_id] ?? 'Former user'),
                'role' => $r->user_id === null ? 'Student / Parent' : (string) $r->role,
                'requests' => (int) $r->req,
                'modules' => (int) $r->modules,
                'lastSeen' => Carbon::parse($r->last_seen)->toIso8601String(),
            ])->all();
        });
    }

    /** @return array<int,array{role:string,requests:int,sharePct:float}> */
    public function roleMix(int $days): array
    {
        return Cache::remember("atlas.usage.roles.{$days}", self::TTL, function () use ($days) {
            $rows = AtlasUsageHourly::where('hour_bucket', '>=', $this->since($days))
                ->selectRaw('role_name, SUM(requests) as req')->groupBy('role_name')->orderByDesc('req')->get();
            $total = (float) $rows->sum('req');

            return $rows->map(fn ($r) => [
                'role' => $r->role_name,
                'requests' => (int) $r->req,
                'sharePct' => $total > 0 ? round($r->req / $total * 100, 1) : 0.0,
            ])->all();
        });
    }

    /** @return array{cells:array<int,array<int,int>>,max:int,weekdays:array<int,string>} cells[weekday Mon=0..6][hour 0..23] */
    public function heatmap(int $days): array
    {
        return Cache::remember("atlas.usage.heatmap.{$days}", self::TTL, function () use ($days) {
            $cells = array_fill(0, 7, array_fill(0, 24, 0));
            foreach ($this->hourlyTotals($days) as $bucket => $requests) {
                $at = Carbon::parse($bucket);
                $cells[$at->dayOfWeekIso - 1][$at->hour] += $requests;
            }

            return ['cells' => $cells, 'max' => max(array_map('max', $cells)), 'weekdays' => self::WEEKDAYS];
        });
    }

    /** @return array<int,int> requests per hour of day, 24 entries */
    public function hourlyCurve(int $days): array
    {
        $curve = array_fill(0, 24, 0);
        foreach ($this->heatmap($days)['cells'] as $day) {
            foreach ($day as $hour => $requests) {
                $curve[$hour] += $requests;
            }
        }

        return $curve;
    }

    /** Busiest two-hour window of any weekday. @return ?array{weekday:string,startHour:int,endHour:int,requests:int} */
    public function busiest(int $days): ?array
    {
        $best = null;
        foreach ($this->heatmap($days)['cells'] as $weekday => $hours) {
            for ($h = 0; $h <= 22; $h++) {
                $sum = $hours[$h] + $hours[$h + 1];
                if ($sum > 0 && ($best === null || $sum > $best['requests'])) {
                    $best = ['weekday' => self::WEEKDAYS[$weekday], 'startHour' => $h, 'endHour' => $h + 2, 'requests' => $sum];
                }
            }
        }

        return $best;
    }

    /** @return array<string,int> hour_bucket => requests */
    private function hourlyTotals(int $days): array
    {
        return AtlasUsageHourly::where('hour_bucket', '>=', $this->since($days))
            ->selectRaw('hour_bucket, SUM(requests) as req')->groupBy('hour_bucket')->pluck('req', 'hour_bucket')
            ->map(fn ($v) => (int) $v)->all();
    }

    private function since(int $days): Carbon
    {
        return Carbon::now()->subDays($days - 1)->startOfDay();
    }

    private function moduleName(string $key): string
    {
        $module = collect((array) config('atlas-modules.modules', []))->firstWhere('key', $key);

        return $module['name'] ?? Str::headline($key);
    }
}
