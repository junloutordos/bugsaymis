<?php

namespace App\Services\Atlas;

use App\Services\Mfa\MfaCoverageService;
use Illuminate\Support\Facades\Cache;

/** Rule-based, plain-language callouts for the Command tab. No LLM. */
class AtlasWatchTowerInsights
{
    private const TONE_ORDER = ['danger' => 0, 'warning' => 1, 'info' => 2];

    private const ATTENTION_MAX = 8;

    public function __construct(
        private readonly AtlasWatchTowerCostAnalytics $cost,
        private readonly AtlasWatchTowerUsageAnalytics $usage,
        private readonly MfaCoverageService $mfa,
    ) {}

    /** @return array<int,array{id:string,tone:string,title:string,detail:string}> */
    public function insights(bool $canCost, bool $canUsage): array
    {
        $out = [];

        if ($canUsage && ($busiest = $this->usage->busiest(30))) {
            $out[] = [
                'id' => 'peak',
                'tone' => 'info',
                'title' => sprintf('Peak is %s %02d:00–%02d:00', $busiest['weekday'], $busiest['startHour'], $busiest['endHour']),
                'detail' => 'The busiest two-hour window over the last 30 days. Plan deployments and scaling around it.',
            ];
        }

        if ($canCost) {
            foreach ($this->cost->anomalies() as $a) {
                $out[] = [
                    'id' => 'cost-anomaly-'.md5($a['service']),
                    'tone' => 'warning',
                    'title' => sprintf('%s is up %s%% vs the prior 14 days', $a['service'], rtrim(rtrim(number_format($a['deltaPct'], 1), '0'), '.')),
                    'detail' => sprintf('$%s/day over the last 3 days vs $%s/day before.', number_format($a['avg3d'], 2), number_format($a['avg14d'], 2)),
                ];
            }

            $summary = $this->cost->summary(30);
            if ($budget = $summary['budget']) {
                if ($budget['burnPct'] >= 100) {
                    $out[] = ['id' => 'budget-over', 'tone' => 'danger', 'title' => 'Monthly budget exceeded', 'detail' => sprintf('Month-to-date $%s is %s%% of the $%s budget.', number_format($summary['monthToDate'], 2), $budget['burnPct'], number_format($budget['limit'], 2))];
                } elseif ($budget['burnPct'] >= 80) {
                    $out[] = ['id' => 'budget-80', 'tone' => 'warning', 'title' => sprintf('Budget %s%% used', $budget['burnPct']), 'detail' => sprintf('Month-to-date $%s of $%s.', number_format($summary['monthToDate'], 2), number_format($budget['limit'], 2))];
                } elseif (($summary['forecast']['amount'] ?? 0) > $budget['limit']) {
                    $out[] = ['id' => 'budget-forecast', 'tone' => 'warning', 'title' => 'Projected to exceed the monthly budget', 'detail' => sprintf('Month-end forecast $%s vs $%s budget.', number_format($summary['forecast']['amount'], 2), number_format($budget['limit'], 2))];
                }
            }
        }

        $notEnrolled = (int) (Cache::remember('atlas.mfa.summary.lite', 30, fn () => $this->mfa->summary(false))['notEnrolled'] ?? 0);
        if ($notEnrolled > 0) {
            $out[] = ['id' => 'mfa', 'tone' => 'warning', 'title' => sprintf('%d staff have not set up two-step sign-in', $notEnrolled), 'detail' => 'See the Security & Fleet tab for the list.'];
        }

        return $out;
    }

    /**
     * Insights plus live problems, danger first, at most 8.
     *
     * @param  array{failedJobs?:int,exceptions?:int,errors5xx?:int}  $health
     * @return array<int,array{id:string,tone:string,title:string,detail:string}>
     */
    public function attention(array $health, bool $canCost, bool $canUsage): array
    {
        $items = [];
        if (($health['failedJobs'] ?? 0) > 0) {
            $items[] = ['id' => 'failed-jobs', 'tone' => 'danger', 'title' => sprintf('%d failed job(s) in the last 24 h', $health['failedJobs']), 'detail' => 'Open Application → Queue Throughput.'];
        }
        if (($health['errors5xx'] ?? 0) > 0) {
            $items[] = ['id' => '5xx', 'tone' => 'danger', 'title' => sprintf('%d server error(s) in the last hour', $health['errors5xx']), 'detail' => 'The load balancer is returning 5xx responses.'];
        }
        if (($health['exceptions'] ?? 0) > 0) {
            $items[] = ['id' => 'exceptions', 'tone' => 'warning', 'title' => sprintf('%d exception type(s) in the last 24 h', $health['exceptions']), 'detail' => 'Open Application → Exceptions.'];
        }

        $items = array_merge($items, $this->insights($canCost, $canUsage));
        usort($items, fn ($a, $b) => self::TONE_ORDER[$a['tone']] <=> self::TONE_ORDER[$b['tone']]);

        return array_slice($items, 0, self::ATTENTION_MAX);
    }
}
