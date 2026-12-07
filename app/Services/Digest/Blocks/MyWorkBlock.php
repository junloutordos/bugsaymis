<?php

namespace App\Services\Digest\Blocks;

use App\Models\User;
use App\Services\Digest\DigestPeriod;
use App\Services\Digest\RequestStats;
use App\Services\PersonalDashboardService;
use Carbon\Carbon;

/** The person's own requests that changed in the period. Quarterly/annual add filed totals against the previous period. */
class MyWorkBlock implements DigestBlock
{
    public function __construct(private RequestStats $stats) {}

    public function key(): string { return 'my_work'; }

    public function label(): string { return 'Your requests'; }

    public function view(): string { return 'emails.digest.blocks.my_work'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        $from = $period->start->startOfDay();
        $to = $period->end->endOfDay();

        $rows = collect(app(PersonalDashboardService::class)->myRequests($user))
            ->filter(fn ($r) => ! empty($r['updated_at']) && Carbon::parse($r['updated_at'])->between($from, $to))
            ->values();

        $rollup = in_array($typeKey, ['quarterly', 'annual'], true) ? $this->stats->filed($period, $user->id) : null;
        $hasRollup = $rollup && ($rollup['filed'] > 0 || $rollup['previous'] > 0);

        if ($rows->isEmpty() && ! $hasRollup) {
            return null;
        }

        $data = [
            'count' => $rows->count(),
            'items' => $rows->take(5)->map(fn ($r) => [
                'title' => $r['title'],
                'meta' => $r['module'].' · '.$r['status'],
                'url' => $r['url'],
            ])->all(),
            'cta_url' => route('jobrequests.index'),
        ];
        if ($hasRollup) {
            $data['rollup'] = $rollup;
        }

        return $data;
    }
}
