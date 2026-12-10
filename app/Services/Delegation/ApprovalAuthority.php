<?php

namespace App\Services\Delegation;

use App\Models\AccessDelegation;
use App\Models\DelegationAction;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Rbac\DelegationService;
use Illuminate\Database\Eloquent\Model;

/**
 * "May this person act on this approver's item, and as whom?" — the one place the answer lives.
 *
 * Capacities: 'own' (they are the approver), 'delegated' (they cover the approver under an in-force
 * approvals delegation) or 'none'. Own authority wins; nobody decides their own request; delegation is
 * not transitive (only delegations naming THIS person count).
 */
class ApprovalAuthority
{
    public function __construct(private DelegationService $delegations) {}

    /** Ids of the approvers whose approval authority $user currently holds by delegation. @return array<int,int> */
    public function actingForIds(User $user): array
    {
        return $this->delegations->coveredUserIds($user, AccessDelegation::MODULE_APPROVALS);
    }

    /** @return array{capacity:'own'|'delegated'|'none', delegation:?AccessDelegation} */
    public function capacityFor(User $actor, int $approverId, ?int $requesterId = null): array
    {
        if ($requesterId !== null && $requesterId === (int) $actor->id) {
            return ['capacity' => 'none', 'delegation' => null];
        }

        if ((int) $actor->id === $approverId) {
            return $this->pausedFor($approverId)
                ? ['capacity' => 'none', 'delegation' => null]
                : ['capacity' => 'own', 'delegation' => null];
        }

        if (in_array($approverId, $this->actingForIds($actor), true)) {
            $delegation = AccessDelegation::inForce()->approvals()
                ->where('delegate_id', $actor->id)->where('delegator_id', $approverId)->first();

            return $delegation ? ['capacity' => 'delegated', 'delegation' => $delegation] : ['capacity' => 'none', 'delegation' => null];
        }

        return ['capacity' => 'none', 'delegation' => null];
    }

    /** Ledger + audit row for one action a delegate took under a delegation. */
    public function record(User $actor, AccessDelegation $delegation, string $action, object $subject, string $subjectLabel, ?string $stage = null): DelegationAction
    {
        // Some inbox records are plain query rows (gate passes), not Eloquent models.
        $subjectType = $subject instanceof Model ? $subject::class : 'row:'.($subject->table ?? 'gatepass');
        $subjectId = $subject instanceof Model ? $subject->getKey() : $subject->id;

        $row = DelegationAction::create([
            'delegation_id' => $delegation->id,
            'delegate_id'   => $actor->id,
            'delegator_id'  => $delegation->delegator_id,
            'action'        => $action,
            'subject_type'  => $subjectType,
            'subject_id'    => $subjectId,
            'subject_label' => mb_substr($subjectLabel, 0, 255),
            'stage'         => $stage,
            'occurred_at'   => now(),
        ]);

        AuditLogger::log([
            'user_id'        => $actor->id,
            'action'         => 'delegation.acted',
            'auditable_type' => $subjectType,
            'auditable_id'   => $subjectId,
            'old_values'     => null,
            'new_values'     => [
                'action' => $action, 'stage' => $stage, 'for' => $delegation->delegator()->value('name'),
                'so_number' => $delegation->so_number, 'delegation_id' => $delegation->id,
            ],
        ]);

        return $row;
    }

    /** Signature metadata for a signature made under a delegation (the signer stays the delegate). @return array<string,mixed> */
    public function signatureMeta(AccessDelegation $delegation): array
    {
        $delegator = $delegation->delegator()->first(['id', 'name']);

        return [
            'on_behalf_of'      => $delegator?->id,
            'on_behalf_of_name' => $delegator?->name,
            'delegation_id'     => $delegation->id,
            'so_number'         => $delegation->so_number,
        ];
    }

    /** The approver has an in-force approvals delegation that pauses their own approvals. */
    private function pausedFor(int $approverId): bool
    {
        return AccessDelegation::inForce()->approvals()
            ->where('delegator_id', $approverId)->where('pause_delegator', true)->exists();
    }
}
