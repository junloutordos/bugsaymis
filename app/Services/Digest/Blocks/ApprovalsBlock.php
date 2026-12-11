<?php

namespace App\Services\Digest\Blocks;

use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Digest\DigestPeriod;

/** What is waiting on this person right now. Counts and tab names only, never item details. */
class ApprovalsBlock implements DigestBlock
{
    public function key(): string { return 'approvals'; }

    public function label(): string { return 'Waiting for your action'; }

    public function view(): string { return 'emails.digest.blocks.approvals'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        $tabs = collect(app()->makeWith(ApprovalInboxService::class, ['user' => $user])->getPendingItems())
            ->filter(fn ($tab) => ($tab['count'] ?? 0) > 0);

        $total = (int) $tabs->sum('count');
        if ($total === 0) {
            return null;
        }

        // Overdue work first, then the longest queues.
        $items = $tabs->map(fn ($tab) => $tab + ['overdue_count' => collect($tab['items'] ?? [])->filter(fn ($i) => ! empty($i['overdue']))->count()])
            ->sortBy([['overdue_count', 'desc'], ['count', 'desc']])
            ->take(5)->map(function ($tab) {
            $overdue = $tab['overdue_count'];

            return [
                'title' => $tab['label'],
                'meta' => $tab['count'].' waiting'.($overdue ? " · {$overdue} overdue" : ''),
                'url' => route('approvals.inbox'),
            ];
        })->values()->all();

        return ['count' => $total, 'items' => $items, 'cta_url' => route('approvals.inbox')];
    }
}
