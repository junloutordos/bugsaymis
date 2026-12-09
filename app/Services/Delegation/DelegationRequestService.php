<?php

namespace App\Services\Delegation;

use App\Models\AccessDelegation;
use App\Models\DelegationRequest;
use App\Models\DelegationRequestEvent;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Rbac\DelegationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Workflow for delegating an approver's authority under a Special Order:
 * file → delegate accepts → Administrator decides → (expires | revoked).
 */
class DelegationRequestService
{
    public function __construct(
        private ApproverEligibility $eligibility,
        private SpecialOrderEvidence $evidence,
        private DelegationNotifier $notifier,
    ) {}

    /**
     * @param  array<string,mixed>  $so  ['source'=>'issuance','issuance_id'=>int] | ['source'=>'upload','number','date','file','filename']
     *
     * @throws ValidationException
     */
    public function file(User $filer, User $delegator, User $delegate, ?string $startsOn, ?string $endsOn, ?string $reason, bool $pauseDelegator, array $so): DelegationRequest
    {
        $this->validateFiling($filer, $delegator, $delegate, $startsOn, $endsOn);

        $request = DB::transaction(function () use ($filer, $delegator, $delegate, $startsOn, $endsOn, $reason, $pauseDelegator, $so) {
            $request = DelegationRequest::create([
                'request_no'      => DelegationRequest::nextRequestNo(),
                'delegator_id'    => $delegator->id,
                'delegate_id'     => $delegate->id,
                'filed_by'        => $filer->id,
                'starts_on'       => $startsOn,
                'ends_on'         => $endsOn,
                'reason'          => $reason,
                'pause_delegator' => $pauseDelegator,
                'so_source'       => $so['source'] ?? DelegationRequest::SO_UPLOAD,
                'status'          => DelegationRequest::STATUS_PENDING_ACCEPTANCE,
            ]);

            $this->evidence->attach($request, $so);

            $this->record($request, $filer, 'filed', null, ['so_number' => $request->so_number]);
            $this->audit('delegation.request_filed', $filer, $request);

            return $request->fresh();
        });

        $this->notifier->filed($request);

        return $request;
    }

    // ─── Transitions ────────────────────────────────────────────────────────

    /** The named delegate accepts (→ pending_review) or declines with a reason (→ rejected). */
    public function respond(User $delegate, DelegationRequest $r, bool $accept, ?string $note): DelegationRequest
    {
        $r = DB::transaction(function () use ($delegate, $r, $accept, $note) {
            $r = $this->lock($r, [DelegationRequest::STATUS_PENDING_ACCEPTANCE]);
            if ($r->delegate_id !== $delegate->id) {
                throw $this->refuse('Only the named delegate can respond to this request.');
            }
            if (! $accept && trim((string) $note) === '') {
                throw ValidationException::withMessages(['note' => 'Say why you are declining.']);
            }

            $r->update([
                'status'                 => $accept ? DelegationRequest::STATUS_PENDING_REVIEW : DelegationRequest::STATUS_REJECTED,
                'delegate_responded_at'  => now(),
                'delegate_response_note' => $note ? trim($note) : null,
            ]);
            $event = $accept ? 'accepted' : 'declined';
            $this->record($r, $delegate, $event, $note);
            $this->audit('delegation.request_'.$event, $delegate, $r);

            return $r->fresh();
        });

        $accept ? $this->notifier->accepted($r) : $this->notifier->declined($r);

        return $r;
    }

    /** The filer or the approver withdraws a request that has not been approved. */
    public function cancel(User $actor, DelegationRequest $r): DelegationRequest
    {
        $r = DB::transaction(function () use ($actor, $r) {
            $r = $this->lock($r, [DelegationRequest::STATUS_PENDING_ACCEPTANCE, DelegationRequest::STATUS_PENDING_REVIEW, DelegationRequest::STATUS_RETURNED]);
            if (! in_array($actor->id, [$r->filed_by, $r->delegator_id], true) && ! $actor->isSuperAdmin()) {
                throw $this->refuse('Only the person who filed this request, or the approver, can cancel it.');
            }

            $r->update(['status' => DelegationRequest::STATUS_CANCELLED]);
            $this->record($r, $actor, 'cancelled');
            $this->audit('delegation.request_cancelled', $actor, $r);

            return $r->fresh();
        });

        $this->notifier->cancelled($r);

        return $r;
    }

    /** Administrator approves: puts an approvals delegation in force. */
    public function approve(User $admin, DelegationRequest $r, ?string $note): AccessDelegation
    {
        $this->assertAdministrator($admin);

        $delegation = DB::transaction(function () use ($admin, $r, $note) {
            $r = $this->lock($r, [DelegationRequest::STATUS_PENDING_REVIEW]);
            if ($r->ends_on->lt(now()->startOfDay())) {
                throw $this->refuse('This request\'s end date has already passed. Ask for a new request.');
            }

            $d = AccessDelegation::create([
                'delegator_id'    => $r->delegator_id,
                'delegate_id'     => $r->delegate_id,
                'modules'         => [AccessDelegation::MODULE_APPROVALS],
                'kind'            => AccessDelegation::KIND_APPROVALS,
                'request_id'      => $r->id,
                'so_number'       => $r->so_number,
                'pause_delegator' => $r->pause_delegator,
                'starts_on'       => $r->starts_on,
                'ends_on'         => $r->ends_on,
                'status'          => AccessDelegation::STATUS_ACTIVE,
                'reason'          => $r->reason,
                'created_by'      => $admin->id,
            ]);

            $r->update(['status' => DelegationRequest::STATUS_APPROVED, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note, 'delegation_id' => $d->id]);
            $this->record($r, $admin, 'approved', $note, ['delegation_id' => $d->id]);
            $this->audit('delegation.request_approved', $admin, $r, ['delegation_id' => $d->id]);

            return $d;
        });

        app(DelegationService::class)->flush();
        $this->notifier->approved($r->fresh());

        return $delegation;
    }

    public function returnForRevision(User $admin, DelegationRequest $r, string $reason): DelegationRequest
    {
        return $this->decideWithReason($admin, $r, $reason, DelegationRequest::STATUS_RETURNED, 'returned');
    }

    public function reject(User $admin, DelegationRequest $r, string $reason): DelegationRequest
    {
        return $this->decideWithReason($admin, $r, $reason, DelegationRequest::STATUS_REJECTED, 'rejected');
    }

    /** Administrator ends an approved delegation before its end date. */
    public function revoke(User $admin, DelegationRequest $r, string $reason): DelegationRequest
    {
        $this->assertAdministrator($admin);
        $this->requireReason($reason);

        $r = DB::transaction(function () use ($admin, $r, $reason) {
            $r = $this->lock($r, [DelegationRequest::STATUS_APPROVED]);
            $this->endDelegation($r, $admin, $reason);
            $r->update(['status' => DelegationRequest::STATUS_REVOKED, 'decision_note' => $reason]);
            $this->record($r, $admin, 'revoked', $reason);
            $this->audit('delegation.request_revoked', $admin, $r, ['end_reason' => $reason]);

            return $r->fresh();
        });

        app(DelegationService::class)->flush();
        $this->notifier->revoked($r);

        return $r;
    }

    /** Marks approved requests whose end date has passed as expired. @return int how many */
    public function expireDue(): int
    {
        $count = 0;
        $expired = [];
        DelegationRequest::where('status', DelegationRequest::STATUS_APPROVED)
            ->where('ends_on', '<', now()->toDateString())->pluck('id')
            ->each(function ($id) use (&$count) {
                DB::transaction(function () use ($id, &$count) {
                    $r = DelegationRequest::lockForUpdate()->find($id);
                    if (! $r || $r->status !== DelegationRequest::STATUS_APPROVED) {
                        return;
                    }
                    $this->endDelegation($r, null, 'Period ended');
                    $r->update(['status' => DelegationRequest::STATUS_EXPIRED]);
                    $this->record($r, null, 'expired');
                    $this->audit('delegation.request_expired', null, $r);
                    $count++;
                    $expired[] = $r->id;
                });
            });

        app(DelegationService::class)->flush();
        DelegationRequest::whereIn('id', $expired)->get()->each(fn ($r) => $this->notifier->expired($r));

        return $count;
    }

    /** Warns the approver and delegate once, three days before an approved delegation ends. @return int how many */
    public function expiryWarnings(): int
    {
        $count = 0;
        DelegationRequest::where('status', DelegationRequest::STATUS_APPROVED)
            ->where('ends_on', now()->addDays(3)->toDateString())->get()
            ->each(function (DelegationRequest $r) use (&$count) {
                if ($r->events()->where('event', 'expiring_warned')->exists()) {
                    return;
                }
                $this->record($r, null, 'expiring_warned');
                $this->notifier->expiringSoon($r);
                $count++;
            });

        return $count;
    }

    // ─── Shared helpers (used by every transition) ──────────────────────────

    public function record(DelegationRequest $r, ?User $actor, string $event, ?string $note = null, array $meta = []): DelegationRequestEvent
    {
        return DelegationRequestEvent::create([
            'request_id' => $r->id,
            'actor_id'   => $actor?->id,
            'event'      => $event,
            'note'       => $note,
            'meta'       => $meta ?: null,
            'created_at' => now(),
        ]);
    }

    public function audit(string $action, ?User $actor, DelegationRequest $r, array $extra = []): void
    {
        AuditLogger::log([
            'user_id'        => $actor?->id,
            'action'         => $action,
            'auditable_type' => DelegationRequest::class,
            'auditable_id'   => $r->id,
            'old_values'     => null,
            'new_values'     => [
                'request_no' => $r->request_no,
                'delegator'  => $r->delegator()->value('name'),
                'delegate'   => $r->delegate()->value('name'),
                'starts_on'  => $r->starts_on?->toDateString(),
                'ends_on'    => $r->ends_on?->toDateString(),
                'so_number'  => $r->so_number,
                'status'     => $r->status,
            ] + $extra,
        ]);
    }

    // ─── Validation ─────────────────────────────────────────────────────────

    private function validateFiling(User $filer, User $delegator, User $delegate, ?string $startsOn, ?string $endsOn): void
    {
        $errors = [];

        if (! $filer->is($delegator) && ! $filer->hasPermission('delegation.request.file_for_others')) {
            $errors['delegator_id'][] = 'You can only file a delegation for yourself.';
        }
        if (! $this->eligibility->isApprover($delegator)) {
            $errors['delegator_id'][] = 'This person does not hold approval authority that can be delegated.';
        }
        if ($delegator->is($delegate)) {
            $errors['delegate_id'][] = 'A person cannot delegate to themselves.';
        }
        if ($delegator->status === 'inactive') {
            $errors['delegator_id'][] = 'The approver must be an active employee.';
        }
        if ($delegate->status === 'inactive' || ! $delegate->isEmployeeAccount()) {
            $errors['delegate_id'][] = 'The delegate must be an active employee.';
        }

        $start = $this->date($startsOn);
        $end = $this->date($endsOn);
        if (! $start) {
            $errors['starts_on'][] = 'Choose a start date.';
        } elseif ($start->lt(now()->startOfDay())) {
            $errors['starts_on'][] = 'The start date cannot be in the past.';
        }
        if (! $end) {
            $errors['ends_on'][] = 'An end date is required.';
        } elseif ($start && $end->lt($start)) {
            $errors['ends_on'][] = 'The end date cannot be before the start date.';
        }

        if (! $errors && $this->overlapsOpen($delegator, $start, $end)) {
            $errors['delegate_id'][] = 'This approver already has a delegation request or delegation covering these dates.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function date(?string $value): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /** An open request, or an approvals delegation, for the same delegator whose period overlaps. */
    private function overlapsOpen(User $delegator, Carbon $start, Carbon $end): bool
    {
        $request = DelegationRequest::where('delegator_id', $delegator->id)
            ->whereIn('status', DelegationRequest::OPEN_STATUSES)
            ->where('starts_on', '<=', $end->toDateString())
            ->where('ends_on', '>=', $start->toDateString())
            ->exists();

        $delegation = AccessDelegation::approvals()
            ->where('delegator_id', $delegator->id)
            ->where('status', AccessDelegation::STATUS_ACTIVE)
            ->where('starts_on', '<=', $end->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $start->toDateString()))
            ->exists();

        return $request || $delegation;
    }

    // ─── Transition helpers ─────────────────────────────────────────────────

    /** Re-reads the row under lock and refuses unless it is in one of $statuses. */
    private function lock(DelegationRequest $r, array $statuses): DelegationRequest
    {
        $fresh = DelegationRequest::lockForUpdate()->findOrFail($r->id);
        if (! in_array($fresh->status, $statuses, true)) {
            throw $this->refuse('This request is '.str_replace('_', ' ', $fresh->status).' and cannot be changed that way.');
        }

        return $fresh;
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['request' => $message]);
    }

    private function assertAdministrator(User $actor): void
    {
        if (! $actor->isSuperAdmin()) {
            throw $this->refuse('Only an Administrator can do this.');
        }
    }

    private function requireReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }
    }

    private function decideWithReason(User $admin, DelegationRequest $r, string $reason, string $status, string $event): DelegationRequest
    {
        $this->assertAdministrator($admin);
        $this->requireReason($reason);

        $r = DB::transaction(function () use ($admin, $r, $reason, $status, $event) {
            $r = $this->lock($r, [DelegationRequest::STATUS_PENDING_REVIEW]);
            $r->update(['status' => $status, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $reason]);
            $this->record($r, $admin, $event, $reason);
            $this->audit('delegation.request_'.$event, $admin, $r);

            return $r->fresh();
        });

        $event === 'returned' ? $this->notifier->returned($r) : $this->notifier->rejected($r);

        return $r;
    }

    private function endDelegation(DelegationRequest $r, ?User $by, string $reason): void
    {
        AccessDelegation::where('id', $r->delegation_id)->where('status', AccessDelegation::STATUS_ACTIVE)->update([
            'status' => AccessDelegation::STATUS_ENDED, 'ended_by' => $by?->id, 'ended_at' => now(), 'end_reason' => $reason,
        ]);
    }
}
