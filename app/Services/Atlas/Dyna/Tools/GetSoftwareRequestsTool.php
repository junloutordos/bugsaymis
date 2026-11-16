<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;

/** Software requests (SWR-YYYY-NNNN): the person's own, one by number, or the review queue for reviewers. */
class GetSoftwareRequestsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 20;

    public function name(): string { return 'get_software_requests'; }

    public function description(): string
    {
        return 'Looks up software requests (new module, enhancement or modification requests, numbered SWR-YYYY-NNNN). '
             . 'By default it lists the user\'s OWN requests with status and urgency. Pass request_no (for example SWR-2026-0049) '
             . 'for one request with its timeline. People who review software requests may pass scope "queue" to see everyone\'s '
             . 'requests, filtered by status or a search word. Statuses: submitted, triaged, needs_info, approved, declined, '
             . 'deferred, in_development, released.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => ['type' => 'string', 'enum' => ['mine', 'queue'], 'description' => '"mine" (default) or "queue" (reviewers only).'],
                'request_no' => ['type' => 'string', 'description' => 'One request, for example SWR-2026-0049.'],
                'status' => ['type' => 'string', 'enum' => SoftwareRequest::STATUSES],
                'search' => ['type' => 'string', 'description' => 'A word in the title or number.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        if (! User::employees()->whereKey($user->id)->exists()) {
            return ['error' => 'Software requests are for employees.'];
        }

        $isReviewer = $user->isSuperAdmin() || $user->hasPermission('software-requests.manage');
        $queue = ($input['scope'] ?? 'mine') === 'queue';
        if ($queue && ! $isReviewer) {
            return ['error' => 'The review queue is only for software request reviewers.'];
        }

        $visible = SoftwareRequest::query()->when(! $queue, fn ($q) => $q->where('user_id', $user->id));

        if (! empty($input['request_no'])) {
            $one = SoftwareRequest::where('request_no', strtoupper(trim((string) $input['request_no'])))->first();
            if (! $one || (! $isReviewer && $one->user_id !== $user->id)) {
                return ['error' => "I couldn't find that software request among the ones you can see."];
            }

            return $this->detail($one);
        }

        $filtered = (clone $visible)
            ->when(in_array($input['status'] ?? null, SoftwareRequest::STATUSES, true), fn ($q) => $q->where('status', $input['status']))
            ->when(! empty($input['search']), fn ($q) => $q->where(function ($w) use ($input) {
                $like = '%'.addcslashes(trim((string) $input['search']), '%_\\').'%';
                $w->where('title', 'like', $like)->orWhere('request_no', 'like', $like);
            }));

        $total = (clone $filtered)->count();
        if ($total === 0) {
            return ['total' => 0, 'note' => $queue ? 'No software requests match.' : 'You have no software requests that match.'];
        }

        $rows = (clone $filtered)->with('reporter:id,name')->orderByDesc('created_at')->limit(self::LIMIT)->get()->map(fn (SoftwareRequest $r) => array_filter([
            'request_no' => $r->request_no,
            'title' => $r->title,
            'type' => str_replace('_', ' ', $r->type),
            'status' => str_replace('_', ' ', $r->status),
            'urgency' => $r->urgency,
            'requester' => $queue ? $r->reporter?->name : null,
            'filed' => $r->created_at?->format('Y-m-d'),
        ], fn ($v) => $v !== null))->all();

        $columns = array_values(array_filter([
            ['key' => 'request_no', 'label' => 'Number'],
            ['key' => 'title', 'label' => 'Title'],
            ['key' => 'type', 'label' => 'Type'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'urgency', 'label' => 'Urgency'],
            $queue ? ['key' => 'requester', 'label' => 'Requester'] : null,
            ['key' => 'filed', 'label' => 'Filed', 'format' => 'date'],
        ]));

        return [
            'total' => $total,
            'count_by_status' => (clone $visible)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all(),
            'showing' => count($rows),
            'ui' => [$this->tableCard($queue ? 'Software request queue' : 'My software requests', $columns, $rows, null, 'Newest first', 'software-requests')],
        ];
    }

    private function detail(SoftwareRequest $r): array
    {
        $timeline = $r->events()->orderBy('created_at')->limit(15)->get()->map(fn ($e) => [
            'when' => $e->created_at?->format('Y-m-d H:i'),
            'event' => str_replace('_', ' ', $e->type),
            'note' => $e->body ? mb_substr((string) $e->body, 0, 240) : null,
        ])->all();

        return [
            'request' => [
                'request_no' => $r->request_no,
                'title' => $r->title,
                'type' => str_replace('_', ' ', $r->type),
                'status' => str_replace('_', ' ', $r->status),
                'urgency' => $r->urgency,
                'filed' => $r->created_at?->format('Y-m-d'),
                'decision_note' => $r->decision_note,
                'timeline' => $timeline,
                'url' => route('software-requests.show', $r),
            ],
            'ui' => [$this->tableCard($r->request_no.' timeline', [
                ['key' => 'when', 'label' => 'When'], ['key' => 'event', 'label' => 'Event'], ['key' => 'note', 'label' => 'Note'],
            ], array_map(fn ($t) => $t + ['note' => $t['note'] ?? '—'], $timeline), null, $r->title, $r->request_no)],
        ];
    }
}
