<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\ErrorReport;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;

/** Error reports and help requests (ERR-YYYY-NNNN): the person's own, one by number, or the whole queue for the MIS team. */
class GetErrorReportsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 20;
    private const STATUSES = ['open', 'in_progress', 'resolved'];

    public function name(): string { return 'get_error_reports'; }

    public function description(): string
    {
        return 'Looks up error reports and help requests (numbered ERR-YYYY-NNNN). By default it lists the user\'s OWN reports with '
             . 'status and priority. Pass report_no for one report. The MIS team may pass scope "queue" to see everyone\'s reports, '
             . 'filtered by status (open, in_progress, resolved), priority or a search word.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => ['type' => 'string', 'enum' => ['mine', 'queue']],
                'report_no' => ['type' => 'string', 'description' => 'One report, for example ERR-2026-0190.'],
                'status' => ['type' => 'string', 'enum' => self::STATUSES],
                'priority' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']],
                'search' => ['type' => 'string'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $isMis = $user->isSuperAdmin() || $user->hasPermission('error-reports.manage');
        $queue = ($input['scope'] ?? 'mine') === 'queue';
        if ($queue && ! $isMis) {
            return ['error' => 'The error report queue is only for the MIS team.'];
        }

        if (! empty($input['report_no'])) {
            $one = ErrorReport::where('report_no', strtoupper(trim((string) $input['report_no'])))->first();
            if (! $one || (! $isMis && $one->user_id !== $user->id)) {
                return ['error' => "I couldn't find that report among the ones you can see."];
            }

            return [
                'report' => [
                    'report_no' => $one->report_no, 'title' => $one->title, 'status' => str_replace('_', ' ', $one->status),
                    'priority' => $one->priority, 'kind' => $one->kind, 'filed' => $one->created_at?->format('Y-m-d'),
                    'action_taken' => $one->action_taken, 'resolved_at' => $one->resolved_at?->format('Y-m-d'),
                ],
            ];
        }

        $visible = ErrorReport::query()->when(! $queue, fn ($q) => $q->where('user_id', $user->id));
        $filtered = (clone $visible)
            ->when(in_array($input['status'] ?? null, self::STATUSES, true), fn ($q) => $q->where('status', $input['status']))
            ->when(in_array($input['priority'] ?? null, ['low', 'medium', 'high', 'critical'], true), fn ($q) => $q->where('priority', $input['priority']))
            ->when(! empty($input['search']), fn ($q) => $q->where(function ($w) use ($input) {
                $like = '%'.addcslashes(trim((string) $input['search']), '%_\\').'%';
                $w->where('title', 'like', $like)->orWhere('report_no', 'like', $like);
            }));

        $total = (clone $filtered)->count();
        if ($total === 0) {
            return ['total' => 0, 'note' => $queue ? 'No error reports match.' : 'You have no error reports that match.'];
        }

        $rows = (clone $filtered)->orderByDesc('created_at')->limit(self::LIMIT)->get()->map(fn (ErrorReport $r) => [
            'report_no' => $r->report_no, 'title' => $r->title, 'status' => str_replace('_', ' ', $r->status),
            'priority' => $r->priority, 'filed' => $r->created_at?->format('Y-m-d'),
        ])->all();

        return [
            'total' => $total,
            'count_by_status' => (clone $visible)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all(),
            'showing' => count($rows),
            'ui' => [$this->tableCard($queue ? 'Error report queue' : 'My error reports', [
                ['key' => 'report_no', 'label' => 'Number'], ['key' => 'title', 'label' => 'Title'], ['key' => 'status', 'label' => 'Status'],
                ['key' => 'priority', 'label' => 'Priority'], ['key' => 'filed', 'label' => 'Filed', 'format' => 'date'],
            ], $rows, null, 'Newest first', 'error-reports')],
        ];
    }
}
