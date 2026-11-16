<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\Document;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use App\Services\DocumentTracking\DocumentVisibility;

/** Document Tracking: the documents the person may see (same rule as the list), those waiting on them, or one by tracking number. */
class GetDocumentsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 20;

    public function name(): string { return 'get_documents'; }

    public function description(): string
    {
        return 'Looks up documents in Document Tracking (internal and external), limited to the documents the user may see in '
             . 'Document Tracking. By default it lists them newest first. Use scope "awaiting_me" for documents waiting on the '
             . 'user\'s action. Pass tracking_no for one document with who holds it. Filter by status (for example In-Transit, '
             . 'Completed, Rejected, Cancelled), origin (internal or external) or a search word (subject, sender, office, number).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => ['type' => 'string', 'enum' => ['all', 'awaiting_me']],
                'tracking_no' => ['type' => 'string'],
                'status' => ['type' => 'string'],
                'origin' => ['type' => 'string', 'enum' => ['internal', 'external']],
                'search' => ['type' => 'string'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $rules = app(DocumentVisibility::class);
        $visible = $rules->visibleTo($user);

        if (! empty($input['tracking_no'])) {
            $one = (clone $visible)->with(['documentType:id,name', 'currentHolder:id,name'])->where('tracking_no', trim((string) $input['tracking_no']))->first();
            if (! $one) {
                return ['error' => "I couldn't find that document among the ones you can see."];
            }

            return ['document' => [
                'tracking_no' => $one->tracking_no, 'subject' => $one->subject, 'type' => $one->documentType?->name,
                'origin' => $one->origin_type, 'status' => $one->overall_status, 'priority' => $one->priority,
                'current_holder' => $one->currentHolder?->name, 'filed' => $one->created_at?->format('Y-m-d'),
                'completed' => $one->completed_at?->format('Y-m-d'), 'url' => route('document-tracking.show', $one),
            ]];
        }

        $query = (clone $visible)
            ->when(($input['scope'] ?? 'all') === 'awaiting_me', fn ($q) => $rules->awaitingAction($q, $user->id))
            ->when(in_array($input['origin'] ?? null, ['internal', 'external'], true), fn ($q) => $q->where('origin_type', $input['origin']))
            ->when(! empty($input['status']), fn ($q) => $q->where('overall_status', (string) $input['status']))
            ->when(! empty($input['search']), function ($q) use ($input) {
                $like = '%'.addcslashes(trim((string) $input['search']), '\\%_').'%';
                $q->where(fn ($w) => $w->where('tracking_no', 'like', $like)->orWhere('subject', 'like', $like)
                    ->orWhere('source_office', 'like', $like)->orWhere('sender_name', 'like', $like)->orWhere('document_number', 'like', $like));
            });

        $total = (clone $query)->count();
        if ($total === 0) {
            return ['total' => 0, 'note' => 'No documents match.'];
        }

        $rows = (clone $query)->with(['documentType:id,name', 'currentHolder:id,name'])->orderByDesc('created_at')->limit(self::LIMIT)->get()->map(fn (Document $d) => [
            'tracking_no' => $d->tracking_no, 'subject' => $d->subject, 'type' => $d->documentType?->name ?? '—',
            'status' => $d->overall_status, 'holder' => $d->currentHolder?->name ?? '—', 'filed' => $d->created_at?->format('Y-m-d'),
        ])->all();

        return [
            'total' => $total,
            'count_by_status' => (clone $query)->selectRaw('overall_status, count(*) c')->groupBy('overall_status')->pluck('c', 'overall_status')->map(fn ($c) => (int) $c)->all(),
            'showing' => count($rows),
            'ui' => [$this->tableCard(($input['scope'] ?? 'all') === 'awaiting_me' ? 'Documents waiting on you' : 'Documents', [
                ['key' => 'tracking_no', 'label' => 'Tracking no.'], ['key' => 'subject', 'label' => 'Subject'], ['key' => 'type', 'label' => 'Type'],
                ['key' => 'status', 'label' => 'Status'], ['key' => 'holder', 'label' => 'With'], ['key' => 'filed', 'label' => 'Filed', 'format' => 'date'],
            ], $rows, null, 'Newest first', 'documents')],
        ];
    }
}
