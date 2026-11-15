<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Carbon;

/** What is waiting for the signed-in person's approval (their Approvals Inbox, already scoped to them by Atlas). */
class GetMyApprovalsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 15;

    public function name(): string { return 'get_my_approvals'; }

    public function description(): string
    {
        return "Lists what is waiting for the user's own approval in their Approvals Inbox: how many items per type and the newest "
             . 'items (reference, requester, status). Use it for "what do I need to approve". Approving itself is done in the '
             . 'Approvals Inbox, where the person signs; this tool only reads.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function execute(User $user, array $input): array
    {
        $tabs = app(ApprovalInboxService::class, ['user' => $user])->getPendingItems();

        $total = 0;
        $byType = [];
        $rows = [];
        foreach ($tabs as $tab) {
            $total += (int) ($tab['count'] ?? 0);
            $byType[$tab['label']] = (int) ($tab['count'] ?? 0);
            foreach ($tab['items'] ?? [] as $item) {
                $rows[] = [
                    'type' => $tab['label'],
                    'reference' => $item['reference_no'] ?? '—',
                    'requester' => $item['requester_name'] ?? '—',
                    'filed' => isset($item['filed_at']) ? Carbon::parse($item['filed_at'])->setTimezone('Asia/Manila')->format('Y-m-d') : null,
                    'status' => $item['status'] ?? '—',
                    'about' => $item['summary'] ?? '',
                ];
            }
        }

        if ($total === 0) {
            return ['total_waiting' => 0, 'note' => 'Nothing is waiting for your approval.'];
        }

        $rows = array_slice($rows, 0, self::LIMIT);

        return [
            'total_waiting' => $total,
            'by_type' => $byType,
            'next_step' => 'Open the Approvals Inbox (route approvals.inbox) to review and sign.',
            'ui' => [
                $this->metricsCard([['label' => 'Waiting for you', 'value' => (string) $total], ...array_map(fn ($label, $n) => ['label' => $label, 'value' => (string) $n], array_keys($byType), $byType)]),
                $this->tableCard('Waiting for your approval', [
                    ['key' => 'type', 'label' => 'Type'],
                    ['key' => 'reference', 'label' => 'Reference'],
                    ['key' => 'requester', 'label' => 'Requester'],
                    ['key' => 'filed', 'label' => 'Filed', 'format' => 'date'],
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'about', 'label' => 'About'],
                ], $rows, null, count($rows) < $total ? 'Showing '.count($rows)." of {$total}" : null, 'my-approvals'),
            ],
        ];
    }
}
