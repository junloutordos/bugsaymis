<?php

namespace App\Services\Delegation;

use App\Models\AccessDelegation;
use App\Models\DelegationRequest;
use App\Models\DelegationRequestEvent;
use App\Models\User;
use App\Services\AuditLogger;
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
    ) {}

    /**
     * @param  array<string,mixed>  $so  ['source'=>'issuance','issuance_id'=>int] | ['source'=>'upload','number','date','file','filename']
     *
     * @throws ValidationException
     */
    public function file(User $filer, User $delegator, User $delegate, ?string $startsOn, ?string $endsOn, ?string $reason, bool $pauseDelegator, array $so): DelegationRequest
    {
        $this->validateFiling($filer, $delegator, $delegate, $startsOn, $endsOn);

        return DB::transaction(function () use ($filer, $delegator, $delegate, $startsOn, $endsOn, $reason, $pauseDelegator, $so) {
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
}
