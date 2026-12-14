<?php

namespace App\Http\Controllers\Atlas;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Atlas\AtlasGoUsageService;
use App\Services\Atlas\AtlasWatchTowerCostAllocator;
use App\Services\Atlas\AtlasWatchTowerCostAnalytics;
use App\Services\Atlas\AtlasWatchTowerInfraService;
use App\Services\Atlas\AtlasWatchTowerInsights;
use App\Services\Atlas\AtlasWatchTowerUsageAnalytics;
use App\Services\Atlas\WatchTowerAccess;
use App\Services\AuditLogger;
use App\Services\Mfa\MfaCoverageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Inertia\Inertia;

class AtlasWatchTowerController extends Controller
{
    /**
     * How far back (seconds) to look for the "recent" lists on the dashboard.
     */
    private const WINDOW_SECONDS = 24 * 60 * 60;

    public function __construct(
        private readonly AtlasWatchTowerInfraService $infra,
        private readonly AtlasGoUsageService $atlasGo,
        private readonly MfaCoverageService $mfaCoverage,
        private readonly AtlasWatchTowerCostAnalytics $costAnalytics,
        private readonly AtlasWatchTowerCostAllocator $costAllocator,
        private readonly AtlasWatchTowerUsageAnalytics $usageAnalytics,
        private readonly AtlasWatchTowerInsights $insights,
    ) {}

    public function index(Request $request)
    {
        $since = now()->subSeconds(self::WINDOW_SECONDS)->getTimestamp();
        $user = $request->user();

        return Inertia::render('Atlas/WatchTower', [
            'commandCenter' => WatchTowerAccess::commandCenterEnabled(),
            'can' => [
                'cost' => WatchTowerAccess::canViewCost($user),
                'usage' => WatchTowerAccess::canViewUsage($user),
                'liveAccess' => WatchTowerAccess::liveAccessEnabled(),
                'security' => WatchTowerAccess::canViewSecurity($user),
            ],
            'budgetConfigured' => WatchTowerAccess::budgetUsd() !== null,
            'enabled' => config('pulse.enabled'),
            'windowHours' => 24,
            'infra' => $this->infra->getInfraSummary(),
            'slowRequests' => $this->recentEntries('slow_request', $since, function (array $key, int $value) {
                [$method, $path, $via] = array_pad($key, 3, null);

                return [
                    'method' => $method,
                    'path' => $path,
                    'via' => $via,
                    'duration_ms' => $value,
                ];
            }),
            'exceptions' => $this->recentEntries('exception', $since, function (array $key) {
                [$class, $location] = array_pad($key, 2, null);

                return [
                    'class' => $class,
                    'location' => $location,
                ];
            }),
            'slowQueries' => $this->recentEntries('slow_query', $since, function (array $key, int $value) {
                [$sql, $location] = array_pad($key, 2, null);

                return [
                    'sql' => $sql,
                    'location' => $location,
                    'duration_ms' => $value,
                ];
            }),
            'queueThroughput' => $this->queueThroughput($since),
            // Headline numbers for the Overview card; the full table loads with the MFA tab.
            'mfa' => Cache::remember('atlas.mfa.summary.lite', 30, fn () => $this->mfaCoverage->summary(false)),
        ]);
    }

    /** Command tab summary: health strip, spend (cost permission only) and the attention feed. */
    public function command(Request $request)
    {
        $since = now()->subSeconds(self::WINDOW_SECONDS)->getTimestamp();
        $infra = $this->infra->getInfraSummary();
        $last = fn (?array $points) => $points ? ($points[count($points) - 1]['value'] ?? null) : null;

        $exceptions = count($this->recentEntries('exception', $since, fn (array $key) => $key));
        $failedJobs = (int) ($this->queueThroughput($since)['failed'] ?? 0);
        // CloudWatch returns only the hours that had errors, so the last point can be hours old: count 5xx from the
        // last two hours only (an hourly bucket that began inside that window overlaps the last hour).
        $recentSince = now()->subHours(2)->getTimestamp();
        $errors5xx = (int) collect($infra['alb']['errors5xx'] ?? [])
            ->filter(fn ($point) => ($point['timestamp'] ?? 0) >= $recentSince)
            ->sum('value');
        $p99 = $last($infra['alb']['latencyP99'] ?? null);

        $status = ($failedJobs > 0 || $errors5xx > 0) ? 'danger' : (($exceptions > 0 || ($p99 !== null && $p99 >= 2)) ? 'warning' : 'ok');

        $spend = null;
        if (WatchTowerAccess::canViewCost($request->user())) {
            $summary = $this->costAnalytics->summary(30);
            $spend = [
                'hasData' => $summary['hasData'],
                'monthToDate' => $summary['monthToDate'],
                'forecast' => $summary['forecast'],
                'budget' => $summary['budget'],
                'asOf' => $summary['asOf'],
            ];
        }

        return response()->json([
            'health' => compact('status', 'failedJobs', 'exceptions', 'errors5xx', 'p99'),
            'spend' => $spend,
            'attention' => $this->insights->attention(
                compact('failedJobs', 'exceptions', 'errors5xx'),
                WatchTowerAccess::canViewCost($request->user()),
                WatchTowerAccess::canViewUsage($request->user()),
            ),
        ]);
    }

    /** Cost tab: AWS cost by service, trend, movers, anomalies, estimated per-module cost. */
    public function cost(Request $request)
    {
        abort_unless(WatchTowerAccess::canViewCost($request->user()), 403);
        $days = $this->days($request);
        $this->auditOncePerHour($request->user(), 'cost');

        return response()->json([
            'summary' => $this->costAnalytics->summary($days),
            'byService' => $this->costAnalytics->byService($days),
            'trend' => $this->costAnalytics->dailyTrend($days),
            'movers' => $this->costAnalytics->topMovers(),
            'anomalies' => $this->costAnalytics->anomalies(),
            'modules' => $this->costAllocator->allocate($days),
        ]);
    }

    /** Usage tab: top modules/users, role mix, peak-time heatmap. */
    public function usage(Request $request)
    {
        abort_unless(WatchTowerAccess::canViewUsage($request->user()), 403);
        $days = $this->days($request);
        $this->auditOncePerHour($request->user(), 'usage');

        return response()->json([
            'hasData' => $this->usageAnalytics->hasData(),
            'topModules' => $this->usageAnalytics->topModules($days),
            'topUsers' => $this->usageAnalytics->topUsers($days),
            'roleMix' => $this->usageAnalytics->roleMix($days),
            'heatmap' => $this->usageAnalytics->heatmap($days),
            'hourly' => $this->usageAnalytics->hourlyCurve($days),
            'busiest' => $this->usageAnalytics->busiest($days),
        ]);
    }

    public function exportCost(Request $request)
    {
        abort_unless(WatchTowerAccess::canViewCost($request->user()), 403);
        $days = $this->days($request);
        $services = $this->costAnalytics->byService($days);
        $modules = $this->costAllocator->allocate($days);

        return response()->streamDownload(function () use ($services, $modules) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Service', 'Amount (USD)', 'Share %']);
            foreach ($services as $r) {
                fputcsv($out, [$this->csvSafe($r['service']), $r['amount'], $r['sharePct']]);
            }
            if ($modules['ready']) {
                fputcsv($out, []);
                fputcsv($out, ['Module (ESTIMATED)', 'Direct (USD)', 'Shared (USD)', 'Database (USD)', 'Total (USD)', 'Share %']);
                foreach ($modules['rows'] as $r) {
                    fputcsv($out, [$this->csvSafe($r['module_name']), $r['direct'], $r['shared'], $r['database'], $r['total'], $r['sharePct']]);
                }
            }
            fclose($out);
        }, 'watchtower-cost-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function exportUsage(Request $request)
    {
        abort_unless(WatchTowerAccess::canViewUsage($request->user()), 403);
        $days = $this->days($request);
        $modules = $this->usageAnalytics->topModules($days, 100);
        $users = $this->usageAnalytics->topUsers($days, 100);

        return response()->streamDownload(function () use ($modules, $users) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Module', 'Requests', 'Users', 'Avg ms', 'Error %']);
            foreach ($modules as $r) {
                fputcsv($out, [$this->csvSafe($r['module_name']), $r['requests'], $r['users'], $r['avgMs'], $r['errorPct']]);
            }
            fputcsv($out, []);
            fputcsv($out, ['User', 'Role', 'Requests', 'Modules', 'Last seen']);
            foreach ($users as $r) {
                fputcsv($out, [$this->csvSafe($r['name']), $this->csvSafe($r['role']), $r['requests'], $r['modules'], $r['lastSeen']]);
            }
            fclose($out);
        }, 'watchtower-usage-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function days(Request $request): int
    {
        $request->validate(['days' => 'nullable|in:7,30,90']);

        return (int) ($request->query('days') ?: 30);
    }

    /** Viewing cost/usage data is itself audit-logged, at most once per user per hour per tab. */
    private function auditOncePerHour(User $user, string $tab): void
    {
        if (Cache::add("atlas.watchtower.audit.{$tab}.{$user->id}", 1, 3600)) {
            AuditLogger::log(['action' => "watchtower.{$tab}.viewed", 'auditable_type' => User::class, 'auditable_id' => $user->id]);
        }
    }

    /** Two-step sign-in coverage: JSON for the MFA tab, or a CSV of everyone who hasn't set it up. */
    public function mfaCoverage(Request $request)
    {
        $filters = $request->only(['search', 'division_id', 'role', 'status']);
        $rows = $this->mfaCoverage->people($filters);

        if ($request->query('export') === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Name', 'Email', 'Division', 'Role', 'Last sign-in', 'Last reminded', 'Status', 'Set up on', 'Exempt until']);
                foreach ($rows as $r) {
                    fputcsv($out, [$r['name'], $r['email'], $r['division'], $r['role'], $r['last_login_at'], $r['last_reminded_at'], $r['status'], $r['enrolled_at'], $r['exempt_until']]);
                }
                fclose($out);
            }, 'two-step-signin-'.($filters['status'] ?? 'not_enrolled').'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
        }

        $viewer = $request->user();

        return response()->json([
            'summary' => Cache::remember('atlas.mfa.summary', 30, fn () => $this->mfaCoverage->summary()),
            'rows' => $rows,
            'filters' => $this->mfaCoverage->filterOptions(),
            'activity' => $this->mfaCoverage->recentActivity(),
            'canManage' => $viewer->hasPermission('mfa.policy.manage'),
            'canReset' => $viewer->hasPermission('users.mfa.reset'),
        ]);
    }

    public function activeUsers()
    {
        $data = Cache::remember('atlas.active_users', 30, function () {
            $fiveMinAgo   = now()->subMinutes(5)->timestamp;
            $thirtyMinAgo = now()->subMinutes(30)->timestamp;
            $todayStart   = today('Asia/Manila')->startOfDay()->timestamp;

            try {
                // Redis sorted set: member=user_id, score=last_activity unix timestamp.
                // Sessions table is not used here because prod runs SESSION_DRIVER=redis.
                // Students and parents live in the AtlasGo card, so keep this one to employees.
                $recentIds = $this->employeeIds(Redis::zrangebyscore('atlas:active_users', $thirtyMinAgo, '+inf'));
                $todayIds  = $this->employeeIds(Redis::zrangebyscore('atlas:active_users', $todayStart, '+inf'));

                $users = [];
                if (! empty($recentIds)) {
                    $userRows = User::whereIn('id', $recentIds)
                        ->where('status', '<>', 'inactive')
                        ->get(['id', 'name'])
                        ->keyBy('id');

                    foreach ($recentIds as $userId) {
                        if (! isset($userRows[$userId])) {
                            continue;
                        }
                        $meta         = Redis::hgetall("atlas:user_meta:{$userId}");
                        $recentModules = $this->recentModules((int) $userId);
                        $lastActivity = (int) ($meta['last_activity'] ?? 0);
                        $user         = $userRows[$userId];
                        $users[]      = [
                            'id'            => $user->id,
                            'name'          => $user->name,
                            'initials'      => $this->initials($user->name),
                            'last_activity' => $lastActivity,
                            'last_seen_at'  => $lastActivity ? date('Y-m-d\TH:i:s\Z', $lastActivity) : null,
                            'ip_address'    => $meta['ip_address'] ?? null,
                            'browser'       => $this->parseBrowser($meta['user_agent'] ?? ''),
                            'is_online'     => $lastActivity >= $fiveMinAgo,
                            'recent_modules' => $recentModules,
                        ];
                    }

                    usort($users, fn ($a, $b) => $b['last_activity'] <=> $a['last_activity']);
                }

                $onlineNow  = collect($users)->where('is_online', true)->count();
                $dailyTotal = count(array_unique($todayIds));

            } catch (\Throwable) {
                // Fallback to sessions table (works in dev with database session driver)
                $sessions = DB::table('sessions')
                    ->join('users', 'sessions.user_id', '=', 'users.id')
                    ->where('sessions.last_activity', '>=', $thirtyMinAgo)
                    ->whereNotNull('sessions.user_id')
                    ->where('users.status', '<>', 'inactive')
                    ->whereIn('users.id', User::employees()->select('users.id'))
                    ->orderByDesc('sessions.last_activity')
                    ->get(['users.id', 'users.name', 'sessions.ip_address', 'sessions.user_agent', 'sessions.last_activity']);

                $users = $sessions->unique('id')->map(fn ($s) => [
                    'id'            => $s->id,
                    'name'          => $s->name,
                    'initials'      => $this->initials($s->name),
                    'last_activity' => $s->last_activity,
                    'last_seen_at'  => date('Y-m-d\TH:i:s\Z', $s->last_activity),
                    'ip_address'    => $s->ip_address,
                    'browser'       => $this->parseBrowser($s->user_agent ?? ''),
                    'is_online'     => $s->last_activity >= $fiveMinAgo,
                ])->values()->toArray();

                $onlineNow  = collect($users)->where('is_online', true)->count();
                $dailyTotal = DB::table('sessions')
                    ->where('last_activity', '>=', $todayStart)
                    ->whereNotNull('user_id')
                    ->whereIn('user_id', User::employees()->select('users.id'))
                    ->distinct('user_id')
                    ->count('user_id');
            }

            return [
                'users'        => $users,
                'counts'       => [
                    'now'    => $onlineNow,
                    'recent' => count($users),
                    'today'  => $dailyTotal,
                ],
                'refreshed_at' => now()->toISOString(),
            ];
        });

        return response()->json($data);
    }

    /**
     * Students and parents using AtlasGo: who has signed in, who is active now
     * or recently, and who has not signed in yet.
     */
    public function atlasGoUsers()
    {
        return response()->json(Cache::remember('atlas.atlasgo_users', 30, fn () => $this->atlasGo->summary()));
    }

    /** Narrow a list of user ids to employee accounts (drops Student/Parent web accounts). */
    private function employeeIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return User::employees()->whereIn('users.id', $ids)->pluck('users.id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Last ~15 audit-log actions for one active user, for the expandable
     * panel in the Active Users card. Notification rows are excluded — a
     * user's request creates notifications addressed to other people, which
     * would pollute their own trail.
     */
    public function userActivity(User $user)
    {
        $data = Cache::remember("atlas.user_activity.{$user->id}", 30, function () use ($user) {
            return DB::table('audit_logs')
                ->where('user_id', $user->id)
                ->where(function ($q) {
                    $q->whereNull('auditable_type')
                        ->orWhere('auditable_type', '<>', \Illuminate\Notifications\DatabaseNotification::class);
                })
                ->orderByDesc('id')
                ->limit(15)
                ->get(['action', 'auditable_type', 'auditable_id', 'url', 'created_at'])
                ->map(fn ($row) => [
                    'action'     => $row->action,
                    'subject'    => $this->subjectLabel($row->auditable_type),
                    'subject_id' => $row->auditable_id,
                    'path'       => $row->url ? (parse_url($row->url, PHP_URL_PATH) ?: null) : null,
                    'time'       => Carbon::parse($row->created_at)->toISOString(),
                ])
                ->all();
        });

        return response()->json(['activities' => $data]);
    }

    /**
     * Newest-first modules the user opened in the last 24h (see
     * AtlasRequestStatsMiddleware::recordModuleVisit).
     */
    private function recentModules(int $userId): array
    {
        try {
            $rows = Redis::zrevrange("atlas:user_modules:{$userId}", 0, 5, ['withscores' => true]);
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $member => $score) {
            [$key, $name] = array_pad(explode('|', (string) $member, 2), 2, null);
            $out[] = [
                'key'  => $key,
                'name' => $name ?? $key,
                'at'   => date('Y-m-d\TH:i:s\Z', (int) $score),
            ];
        }

        return $out;
    }

    private function initials(string $name): string
    {
        $parts = explode(' ', trim($name));
        if (count($parts) >= 2) {
            return strtoupper(mb_substr($parts[0], 0, 1) . mb_substr(end($parts), 0, 1));
        }
        return strtoupper(mb_substr($name, 0, 2));
    }

    private function parseBrowser(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'Edg')     => 'Edge',
            str_contains($ua, 'Chrome')  => 'Chrome',
            str_contains($ua, 'Firefox') => 'Firefox',
            str_contains($ua, 'Safari')  => 'Safari',
            default                       => 'Other',
        };
    }

    /**
     * "App\Models\HR\LeaveApplication" → "Leave Application".
     */
    private function subjectLabel(?string $class): ?string
    {
        if (! $class) {
            return null;
        }
        return trim(preg_replace('/(?<!^)[A-Z]/', ' $0', class_basename($class)));
    }

    /**
     * Fetch the most recent raw entries for a Pulse recorder type and decode
     * their JSON-encoded key into a display-friendly shape.
     */
    private function recentEntries(string $type, int $since, callable $shape): array
    {
        return DB::table('pulse_entries')
            ->where('type', $type)
            ->where('timestamp', '>=', $since)
            ->orderByDesc('timestamp')
            ->limit(25)
            ->get()
            ->map(function ($row) use ($shape) {
                $key = json_decode($row->key, true) ?? [];

                return array_merge($shape($key, (int) $row->value), [
                    'timestamp' => (int) $row->timestamp,
                ]);
            })
            ->all();
    }

    /**
     * Sum queue event counts (queued/processing/processed/released/failed)
     * from the bucketed aggregates table over the window.
     */
    private function queueThroughput(int $since): array
    {
        // Pulse stores count-aggregate totals in `value` (`count` is only
        // populated for avg aggregates) and writes every event into four
        // period buckets (60/360/1440/10080) — sum a single period matching
        // the 24h window or the totals quadruple.
        return DB::table('pulse_aggregates')
            ->select('type', DB::raw('SUM(value) as total'))
            ->whereIn('type', ['queued', 'processing', 'processed', 'released', 'failed'])
            ->where('aggregate', 'count')
            ->where('period', 1440)
            ->where('bucket', '>=', $since)
            ->groupBy('type')
            ->pluck('total', 'type')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /** Stop spreadsheet apps treating a cell as a formula (names are user-controlled). */
    private function csvSafe(?string $v): string
    {
        $v = (string) $v;

        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'".$v : $v;
    }
}
