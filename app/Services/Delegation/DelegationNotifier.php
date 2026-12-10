<?php

namespace App\Services\Delegation;

use App\Mail\ApprovalDecisionMail;
use App\Models\DelegationRequest;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * In-app notice + (mostly) an Atlas email for each step of a delegation request. Administrators get the
 * in-app notice only for "needs review": the Approvals Inbox email already reaches them. Never throws.
 */
class DelegationNotifier
{
    public function filed(DelegationRequest $r): void
    {
        $this->tell($r->delegate, $r, 'filed — please accept or decline', "{$this->name($r->delegator)} asks you to act for them {$this->window($r)} under Special Order {$r->so_number}. Open the request to accept or decline.");
        if ($r->filed_by !== $r->delegator_id) {
            $this->tell($r->delegator, $r, 'filed on your behalf', "A delegation to {$this->name($r->delegate)} was filed for you {$this->window($r)}.", false);
        }
    }

    public function accepted(DelegationRequest $r): void
    {
        foreach ($this->administrators() as $admin) {
            $this->tell($admin, $r, 'needs your review', "{$this->name($r->delegate)} accepted a delegation from {$this->name($r->delegator)} {$this->window($r)} (SO {$r->so_number}).", false);
        }
        $this->tell($r->delegator, $r, 'accepted by the delegate', "{$this->name($r->delegate)} accepted. It now waits for Administrator approval.", false);
    }

    public function declined(DelegationRequest $r): void
    {
        $this->tellMany([$r->delegator, $r->filer], $r, 'declined by the delegate', $r->delegate_response_note);
    }

    public function returned(DelegationRequest $r): void
    {
        $this->tellMany([$r->filer, $r->delegator], $r, 'returned for revision', $r->decision_note);
    }

    public function rejected(DelegationRequest $r): void
    {
        $this->tellMany([$r->filer, $r->delegator, $r->delegate], $r, 'rejected', $r->decision_note ?: $r->delegate_response_note);
    }

    public function cancelled(DelegationRequest $r): void
    {
        $this->tell($r->delegate, $r, 'cancelled', 'The request was withdrawn. You do not need to do anything.', false);
    }

    public function approved(DelegationRequest $r): void
    {
        $line = "In force {$this->window($r)} under Special Order {$r->so_number}. {$this->name($r->delegate)} acts as themselves, for {$this->name($r->delegator)}.";
        $this->tellMany([$r->delegator, $r->delegate, $r->filer], $r, 'approved', $line);
    }

    public function revoked(DelegationRequest $r): void
    {
        $this->tellMany([$r->delegator, $r->delegate], $r, 'revoked', $r->decision_note);
    }

    public function expired(DelegationRequest $r): void
    {
        $this->tellMany([$r->delegator, $r->delegate], $r, 'ended — the period is over', 'The Special Order period has ended; the delegation stopped automatically.');
    }

    public function expiringSoon(DelegationRequest $r): void
    {
        $this->tellMany([$r->delegator, $r->delegate], $r, 'ends in 3 days', "The delegation ends on {$r->ends_on->format('M j, Y')}. File a new request if it must continue.");
    }

    // ─── internals ──────────────────────────────────────────────────────────

    /** @param  array<int,?User>  $people */
    private function tellMany(array $people, DelegationRequest $r, string $outcome, ?string $remarks): void
    {
        foreach (collect($people)->filter()->unique('id') as $person) {
            $this->tell($person, $r, $outcome, $remarks);
        }
    }

    private function tell(?User $to, DelegationRequest $r, string $outcome, ?string $remarks, bool $email = true): void
    {
        if (! $to) {
            return;
        }
        try {
            $url = route('delegation.requests.show', $r);
            NotificationService::notifyUser($to, 'Delegation', $r->request_no, ucfirst($outcome), $url, $remarks);

            if ($email) {
                Mail::to($to)->queue(new ApprovalDecisionMail($to, 'Delegation of authority', $r->request_no, $outcome, [
                    'Approver'      => $this->name($r->delegator),
                    'Acting as'     => $this->name($r->delegate),
                    'Period'        => $this->period($r),
                    'Special Order' => (string) $r->so_number,
                ], $remarks, $url));
            }
        } catch (\Throwable $e) {
            Log::warning('Delegation notice failed: '.$e->getMessage(), ['request' => $r->request_no, 'to' => $to->id]);
        }
    }

    private function administrators()
    {
        return User::employees()->where('status', '<>', 'inactive')->whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))->get();
    }

    private function name(?User $u): string
    {
        return $u?->name ?? 'someone';
    }

    private function period(DelegationRequest $r): string
    {
        return $r->starts_on->format('M j, Y').' – '.$r->ends_on->format('M j, Y');
    }

    private function window(DelegationRequest $r): string
    {
        return 'from '.$r->starts_on->format('M j').' to '.$r->ends_on->format('M j, Y');
    }
}
