<?php

namespace App\Services\DocumentTracking;

use App\Mail\DocumentDecisionMail;
use App\Mail\DocumentRoutedMail;
use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\Planning\CalendarProposal;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Planning\CalendarNotifier;
use App\Services\Planning\CalendarProposalService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Approve / Reject on the approval steps of a routed document.
 *
 * Approve: closes the step, closes the role's other copies of it, starts the next live step — or, on the
 * last step, completes the document and finalizes its Calendar of Activities entry.
 * Reject (final): cancels everything still open, reverts the calendar entry (handing it to the Planning
 * Office if the calendar changed meanwhile, so the rejection itself never fails), and tells the filer.
 */
class ApprovalFlowService
{
    public function __construct(private CalendarProposalService $calendar, private CalendarNotifier $planning) {}

    /**
     * True while any approval step has not been decided. A step counts as decided only when it carries a
     * decision (approved / rejected / skipped / closed by a sibling) — a step that was merely Returned is
     * still open, so a Return can never be used to get a document past its approvers.
     */
    public function hasOpenApproval(Document $doc): bool
    {
        return $doc->routings()->where('step_kind', 'approval')->whereNull('decision')->exists();
    }

    public function decide(DocumentRouting $routing, User $actor, string $decision, ?string $remarks, bool $confirmed): Document
    {
        if ($routing->step_kind !== 'approval') {
            $this->fail('routing', 'This step is not an approval step.');
        }
        if (! in_array($decision, ['approve', 'reject'], true)) {
            $this->fail('decision', 'Choose Approve or Reject.');
        }
        $remarks = trim((string) $remarks) ?: null;
        if ($decision === 'reject') {
            if (! $confirmed) {
                $this->fail('confirm', 'Confirm the rejection. A rejection is final; use Return if the filer should revise instead.');
            }
            if (mb_strlen((string) $remarks) < 5) {
                $this->fail('remarks', 'Give the reason for rejecting (at least 5 characters). The filer will see it.');
            }
        }

        $after = [];
        $doc = DB::transaction(function () use ($routing, $actor, $decision, $remarks, &$after) {
            $siblings = DocumentRouting::where('document_id', $routing->document_id)->where('sequence', $routing->sequence)->lockForUpdate()->get();
            $mine = $siblings->firstWhere('id', $routing->id);
            $doc = Document::lockForUpdate()->findOrFail($routing->document_id);

            if (in_array($doc->overall_status, ['Completed', 'Rejected', 'Cancelled'], true)) {
                $this->fail('routing', 'This document is already '.strtolower($doc->overall_status).'.');
            }
            if ($doc->overall_status === 'Returned') {
                $this->fail('routing', 'This document was returned to the filer for revision. It can be decided again once the filer resubmits it.');
            }
            if (! in_array($mine->status, ['Pending', 'Received'], true)) {
                $this->fail('routing', $mine->status === 'Closed' ? 'Another holder already decided this step.' : 'This step is not waiting for your decision.');
            }

            $approve = $decision === 'approve';
            $mine->update([
                'status'          => $approve ? 'Action Taken' : 'Rejected',
                'decision'        => $approve ? 'approved' : 'rejected',
                'action_taken'    => $remarks ?? ($mine->step_label ?: 'Approved'),
                'remarks'         => $remarks ?? $mine->remarks,
                'action_taken_at' => now(),
                'reviewed_at'     => now(),
                'received_at'     => $mine->received_at ?? now(),
            ]);
            foreach ($siblings->where('id', '<>', $mine->id)->whereIn('status', ['Pending', 'Received']) as $other) {
                $other->update(['status' => 'Closed', 'decision' => 'closed', 'action_taken' => "Decided by {$actor->name}", 'action_taken_at' => now()]);
            }

            return $approve ? $this->advance($doc, $mine, $actor, $after) : $this->reject($doc, $mine, $actor, $remarks, $after);
        });

        foreach ($after as $notify) {
            $notify();
        }

        return $doc;
    }

    /**
     * The filer (or a co-proponent / document admin) sends a returned proposal back to the approver who returned it.
     * That step becomes Pending again, so the chain carries on from exactly where it stopped — nothing already
     * approved is asked twice.
     */
    public function resubmit(Document $doc, User $actor): Document
    {
        $after = [];
        $doc = DB::transaction(function () use ($doc, $actor, &$after) {
            $doc = Document::lockForUpdate()->findOrFail($doc->id);
            if ($doc->overall_status !== 'Returned') {
                $this->fail('routing', 'Only a document that was returned for revision can be resubmitted.');
            }

            $returned = $doc->routings()->where('step_kind', 'approval')->where('status', 'Returned')->lockForUpdate()->get();
            if ($returned->isEmpty()) {
                $this->fail('routing', 'There is no returned approval step to send this document back to.');
            }
            $rows = $returned->where('sequence', $returned->max('sequence'))->values();
            $lead = $doc->documentType?->routingSteps->firstWhere('step_order', $rows->first()->sequence)?->lead_time_hours ?? 24;

            foreach ($rows as $row) {
                $row->update([
                    'status'        => 'Pending',
                    'returned_at'   => null,
                    'return_reason' => null,
                    'reviewed_at'   => null,
                    'remarks'       => trim('Returned earlier: '.($row->return_reason ?: 'for revision').($row->remarks ? ' — '.$row->remarks : '')),
                    'due_at'        => now()->addHours($lead),
                ]);
            }
            $doc->update(['overall_status' => 'In-Transit', 'current_holder_id' => $rows->first()->receiver_id]);

            foreach ($rows as $row) {
                $after[] = fn () => $this->tell($row->receiver, $doc, "Revised and resubmitted by {$actor->name}: ".($row->step_label ?: 'review the document'), mail: fn ($u) => new DocumentRoutedMail($row->fresh(), 'new'));
            }

            return $doc;
        });

        foreach ($after as $notify) {
            $notify();
        }

        return $doc;
    }

    private function advance(Document $doc, DocumentRouting $mine, User $actor, array &$after): Document
    {
        $nextSeq = DocumentRouting::where('document_id', $doc->id)->where('sequence', '>', $mine->sequence)->where('status', 'Queued')->min('sequence');

        if ($nextSeq !== null) {
            $lead = $doc->documentType?->routingSteps->firstWhere('step_order', $nextSeq)?->lead_time_hours ?? 24;
            $next = DocumentRouting::with('receiver')->where('document_id', $doc->id)->where('sequence', $nextSeq)->where('status', 'Queued')->get();
            DocumentRouting::whereIn('id', $next->pluck('id'))->update(['status' => 'Pending', 'due_at' => now()->addHours($lead)]);
            $doc->update(['current_holder_id' => $next->first()->receiver_id]);
            foreach ($next as $row) {
                $after[] = fn () => $this->tell($row->receiver, $doc, 'Approval needed: '.($row->step_label ?: 'review the document'), mail: fn ($u) => new DocumentRoutedMail($row->fresh(), 'new'));
            }

            return $doc;
        }

        $doc->update(['overall_status' => 'Completed', 'completed_at' => now(), 'current_holder_id' => null]);
        if ($doc->calendar_proposal_id && ($p = CalendarProposal::find($doc->calendar_proposal_id))) {
            $this->calendar->finalize($p);
        }
        $after[] = function () use ($doc, $actor) {
            foreach ($this->stakeholders($doc, includePlanning: (bool) $doc->calendar_proposal_id) as $u) {
                $this->tell($u, $doc, 'Proposal approved', mail: fn ($x) => new DocumentDecisionMail($doc, $x->name, 'Approved', "{$doc->tracking_no} passed every approval step.", ['Final approval by' => $actor->name], '#059669'));
            }
        };

        return $doc;
    }

    private function reject(Document $doc, DocumentRouting $mine, User $actor, string $remarks, array &$after): Document
    {
        $approvers = $doc->routings()->where('decision', 'approved')->pluck('receiver_id')->unique();

        DocumentRouting::where('document_id', $doc->id)->whereIn('status', ['Pending', 'Received', 'Queued'])
            ->update(['status' => 'Cancelled', 'decision' => 'closed', 'action_taken' => 'Closed: the proposal was rejected.', 'action_taken_at' => now()]);
        $doc->update(['overall_status' => 'Rejected', 'current_holder_id' => null]);

        $needsReview = false;
        if ($doc->calendar_proposal_id && ($p = CalendarProposal::find($doc->calendar_proposal_id))) {
            try {
                $this->calendar->revert($p, false);
            } catch (ValidationException) {
                $needsReview = true; // the calendar changed since filing: Planning restores it, the rejection stands
            }
        }

        $after[] = function () use ($doc, $actor, $remarks, $approvers, $needsReview) {
            $people = $this->stakeholders($doc, includePlanning: false)->merge(User::whereIn('id', $approvers)->get())->unique('id');
            foreach ($people as $u) {
                $this->tell($u, $doc, 'Proposal rejected', remarks: $remarks, mail: fn ($x) => new DocumentDecisionMail(
                    $doc, $x->name, 'Rejected', "{$doc->tracking_no} was rejected and will not continue.", ['Rejected by' => $actor->name, 'Reason' => $remarks], '#dc2626',
                ));
            }
            if ($needsReview) {
                foreach ($this->planning->planningOfficers() as $u) {
                    $this->tell($u, $doc, 'Calendar entry needs review', remarks: 'The proposal was rejected but its calendar entry changed since filing. Please restore it.');
                }
            }
        };

        return $doc;
    }

    /** The filer and co-proponents (plus the Planning Office when asked). */
    private function stakeholders(Document $doc, bool $includePlanning): Collection
    {
        $people = collect([$doc->creator])->merge($doc->coProponents)->filter();
        if ($includePlanning) {
            $people = $people->merge($this->planning->planningOfficers());
        }

        return $people->unique('id')->values();
    }

    private function tell(?User $user, Document $doc, string $status, ?string $remarks = null, ?callable $mail = null): void
    {
        if (! $user) {
            return;
        }
        try {
            NotificationService::notifyUser($user, 'Document Tracking', $doc->tracking_no, $status, route('document-tracking.show', $doc->id), $remarks);
        } catch (\Throwable) {
        }
        try {
            if ($mail && $user->email) {
                Mail::to($user->email)->queue($mail($user));
            }
        } catch (\Throwable $e) {
            logger()->warning('Approval mail failed: '.$e->getMessage());
        }
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
