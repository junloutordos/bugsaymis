<?php

namespace App\Services\Delegation;

use App\Models\DelegationAction;
use App\Models\DelegationRequest;
use App\Models\DelegationRequestEvent;
use App\Models\User;

/** Shapes a delegation request for the Vue pages and the Approvals Inbox. */
class DelegationRequestPresenter
{
    public const STATUS_LABELS = [
        DelegationRequest::STATUS_PENDING_ACCEPTANCE => 'Awaiting the delegate',
        DelegationRequest::STATUS_PENDING_REVIEW     => 'Awaiting Administrator review',
        DelegationRequest::STATUS_APPROVED           => 'Approved',
        DelegationRequest::STATUS_RETURNED           => 'Returned for revision',
        DelegationRequest::STATUS_REJECTED           => 'Rejected',
        DelegationRequest::STATUS_CANCELLED          => 'Cancelled',
        DelegationRequest::STATUS_REVOKED            => 'Revoked',
        DelegationRequest::STATUS_EXPIRED            => 'Expired',
    ];

    private const EVENT_LABELS = [
        'filed' => 'Request filed', 'accepted' => 'Delegate accepted', 'declined' => 'Delegate declined', 'cancelled' => 'Request cancelled',
        'approved' => 'Approved by the Administrator', 'returned' => 'Returned for revision', 'rejected' => 'Rejected',
        'revoked' => 'Delegation revoked', 'expired' => 'Period ended', 'expiring_warned' => 'Expiry reminder sent',
    ];

    public function request(DelegationRequest $r): array
    {
        $r->loadMissing(['delegator:id,name,position', 'delegate:id,name,position', 'filer:id,name', 'decider:id,name']);
        $today = now()->toDateString();

        return [
            'id'            => $r->id,
            'request_no'    => $r->request_no,
            'status'        => $r->status,
            'status_label'  => self::STATUS_LABELS[$r->status] ?? $r->status,
            'in_force'      => $r->status === DelegationRequest::STATUS_APPROVED && $r->starts_on->toDateString() <= $today && $r->ends_on->toDateString() >= $today,
            'delegator'     => $this->person($r->delegator),
            'delegate'      => $this->person($r->delegate),
            'filed_by'      => $r->filer?->name,
            'starts_on'     => $r->starts_on?->toDateString(),
            'ends_on'       => $r->ends_on?->toDateString(),
            'reason'        => $r->reason,
            'pause_delegator' => $r->pause_delegator,
            'so'            => [
                'source'      => $r->so_source,
                'number'      => $r->so_number,
                'date'        => $r->so_date?->toDateString(),
                'title'       => $r->so_title,
                'issuance_id' => $r->so_issuance_id,
                'file_name'   => $r->so_file_name,
                'file_mime'   => $r->so_file_mime,
                'file_url'    => $r->so_file_path ? route('delegation.so.file', $r) : null,
            ],
            'delegate_responded_at' => $r->delegate_responded_at?->toIso8601String(),
            'delegate_response_note' => $r->delegate_response_note,
            'decided_by'    => $r->decider?->name,
            'decided_at'    => $r->decided_at?->toIso8601String(),
            'decision_note' => $r->decision_note,
            'created_at'    => $r->created_at?->toIso8601String(),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function events(DelegationRequest $r): array
    {
        return $r->events()->with('actor:id,name')->get()->map(fn (DelegationRequestEvent $e) => [
            'event' => $e->event, 'label' => self::EVENT_LABELS[$e->event] ?? $e->event, 'actor' => $e->actor?->name ?? 'System',
            'note' => $e->note, 'at' => $e->created_at?->toIso8601String(),
        ])->all();
    }

    /** @return array<int,array<string,mixed>> */
    public function ledger(DelegationRequest $r, int $limit = 200): array
    {
        if (! $r->delegation_id) {
            return [];
        }

        return DelegationAction::where('delegation_id', $r->delegation_id)->with('delegate:id,name')
            ->orderByDesc('occurred_at')->limit($limit)->get()->map(fn (DelegationAction $a) => [
                'id' => $a->id, 'action' => $a->action, 'subject' => $a->subject_label, 'stage' => $a->stage,
                'by' => $a->delegate?->name, 'at' => $a->occurred_at?->toIso8601String(),
            ])->all();
    }

    private function person(?User $u): ?array
    {
        return $u ? ['id' => $u->id, 'name' => $u->name, 'position' => $u->position] : null;
    }
}
