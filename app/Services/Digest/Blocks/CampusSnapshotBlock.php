<?php

namespace App\Services\Digest\Blocks;

use App\Models\Division;
use App\Models\User;
use App\Services\Digest\DigestPeriod;
use App\Services\Digest\RequestStats;
use App\Services\ExecutiveDashboardService;

/** Campus-wide counts for leadership only: Administrator, OCD (Director), and division chiefs. Counts, no people. */
class CampusSnapshotBlock implements DigestBlock
{
    public function __construct(private ExecutiveDashboardService $dashboard, private RequestStats $stats) {}

    public function key(): string { return 'campus_snapshot'; }

    public function label(): string { return 'Campus snapshot'; }

    public function view(): string { return 'emails.digest.blocks.campus_snapshot'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        if (! $this->isLeadership($user)) {
            return null;
        }

        $d = $this->dashboard->build(null);
        $n = fn ($v) => number_format((int) $v);

        $data = [
            'kpis' => [
                ['label' => 'Staff headcount', 'value' => $n($d['workforce']['headcount'] ?? 0)],
                ['label' => 'Open requests', 'value' => $n($d['requests']['totalOpen'] ?? 0)],
                ['label' => 'Open over 7 days', 'value' => $n($d['requests']['openOver7d'] ?? 0)],
                ['label' => 'Leave awaiting approval', 'value' => $n(collect($d['workforce']['leaveByStatus'] ?? [])->get('pending', 0))],
            ],
            'cta_url' => route('dashboard'),
        ];

        if (in_array($typeKey, ['quarterly', 'annual'], true)) {
            $data['rollup'] = $this->stats->filed($period);
        }

        return $data;
    }

    private function isLeadership(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasRole('OCD')
            || Division::where('division_chief_id', $user->id)->exists();
    }
}
