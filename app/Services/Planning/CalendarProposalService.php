<?php

namespace App\Services\Planning;

use App\Events\Planning\CalendarUpdated;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarActivityLog;
use App\Models\Planning\CalendarDateChangeRequest;
use App\Models\Planning\CalendarProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The proposal engine behind flowchart steps 1–7: validates a proponent's activity against the
 * programmed calendar, covers extra budget with cancellations, finds and negotiates date
 * conflicts, then applies (and if needed reverts) the result when the Document Tracking
 * document is logged.
 */
class CalendarProposalService
{
    public const MSG_INSUFFICIENT = 'Cancelled Activities/Competitions is not sufficient to replace proposed Activities/Competitions.';
    public const MSG_WAITING = 'Waiting confirmation from proponent of changed dates.';

    public const MAX_CHAIN_DEPTH = 5;
    public const RESPONSE_WORKING_DAYS = 3;

    /** An untouched proposal stops holding other entries after this many days. */
    public const STALE_AFTER_DAYS = 14;

    /** Open proposals one person may keep at a time (stops a person parking reservations on the whole calendar). */
    public const MAX_OPEN_PER_USER = 5;

    /** Entries another proposal may cancel to fund itself. */
    private const CANCELLABLE = ['programmed', 'rescheduled'];

    private const OPEN_PROPOSAL = ['draft', 'awaiting_confirmation', 'settled'];

    public function __construct(private CalendarService $calendar, private CalendarNotifier $notifier) {}

    // ── Steps 1–2: select + validate ────────────────────────────────────────────

    /** @param array{activity_id?:?int,title:string,budget?:float|int|string,kind?:string} $data */
    public function start(User $user, array $data): CalendarProposal
    {
        $open = CalendarProposal::where('proponent_id', $user->id)->whereIn('status', self::OPEN_PROPOSAL)
            ->where('updated_at', '>=', now()->subDays(self::STALE_AFTER_DAYS))->count();
        if ($open >= self::MAX_OPEN_PER_USER) {
            $this->fail('proposal', 'You already have '.self::MAX_OPEN_PER_USER.' unfinished proposals. Finish or discard one first.');
        }

        $activity = ! empty($data['activity_id']) ? CalendarActivity::active()->find($data['activity_id']) : null;
        if ($activity && ! in_array($activity->status, self::CANCELLABLE, true)) {
            $this->fail('activity', 'That entry already has a proposal pending approval, or is no longer open for a new one.');
        }

        return CalendarProposal::create([
            'proponent_id'         => $user->id,
            'calendar_activity_id' => $activity?->id,
            'kind'                 => $data['kind'] ?? $activity?->kind ?? 'activity',
            'title'                => trim($data['title']),
            'proposed_budget'      => $data['budget'] ?? 0,
            'status'               => 'draft',
        ]);
    }

    /** @return array{needs_cancellation:bool,programmed_budget:float,need:float} */
    public function requirements(CalendarProposal $p): array
    {
        $programmed = $this->programmed($p);
        $programmedBudget = $programmed ? (float) $programmed->budget : 0.0;
        $need = round((float) $p->proposed_budget - $programmedBudget, 2);

        // A date-only change frees no budget, so it never needs a cancellation.
        return [
            'needs_cancellation' => ! $programmed || $need > 0,
            'programmed_budget'  => $programmedBudget,
            'need'               => $need,
        ];
    }

    // ── Step 3: cancellations ───────────────────────────────────────────────────

    /**
     * Replaces the proposal's cancellation set and reports whether it covers the budget.
     *
     * @param  list<int>  $activityIds
     * @return array{ok:bool,need:float,covered:float,shortfall:float,message:?string}
     */
    public function setCancellations(CalendarProposal $p, array $activityIds): array
    {
        $this->assertOpen($p);
        $ids = array_values(array_unique(array_map('intval', $activityIds)));
        $programmedId = $this->programmed($p)?->id;

        $activities = CalendarActivity::whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $id) {
            $a = $activities[$id] ?? null;
            if (! $a || ! in_array($a->status, self::CANCELLABLE, true) || $id === $programmedId) {
                $this->fail('cancelled_ids', 'One of the selected activities cannot be cancelled.');
            }
        }

        $reserved = DB::table('calendar_proposal_cancellations as c')
            ->join('calendar_proposals as p', 'p.id', '=', 'c.proposal_id')
            ->whereIn('c.cancelled_activity_id', $ids)
            ->where('c.proposal_id', '<>', $p->id)
            ->whereIn('p.status', self::OPEN_PROPOSAL)
            ->where('p.updated_at', '>=', now()->subDays(self::STALE_AFTER_DAYS))
            ->exists();
        if ($reserved) {
            $this->fail('cancelled_ids', 'One of the selected activities is already being replaced by another proposal.');
        }

        DB::transaction(function () use ($p, $ids, $activities) {
            $p->cancellations()->delete();
            foreach ($ids as $id) {
                $p->cancellations()->create(['cancelled_activity_id' => $id, 'budget_released' => $activities[$id]->budget_remaining]);
            }
            $this->resetToDraft($p); // the freed dates change, so dates must be picked again
        });

        return $this->sufficiency($p->fresh());
    }

    /** @return array{ok:bool,need:float,covered:float,shortfall:float,message:?string} */
    public function sufficiency(CalendarProposal $p): array
    {
        $need = max(0.0, $this->requirements($p)['need']);
        $covered = (float) $p->cancellations()->sum('budget_released');
        $ok = $covered + 0.001 >= $need;

        return [
            'ok'        => $ok,
            'need'      => $need,
            'covered'   => $covered,
            'shortfall' => $ok ? 0.0 : round($need - $covered, 2),
            'message'   => $ok ? null : self::MSG_INSUFFICIENT,
        ];
    }

    // ── Steps 4–5: dates + date-holder confirmation ─────────────────────────────

    /** @return array{status:string,conflicts:\Illuminate\Support\Collection,warnings:array} */
    public function selectDates(CalendarProposal $p, array $dates): array
    {
        $this->assertOpen($p);
        $dates = $this->calendar->normalizeDates($dates);
        if (! $dates) {
            $this->fail('dates', 'Select at least one date.');
        }
        $suff = $this->sufficiency($p);
        if (! $suff['ok']) {
            $this->fail('cancellations', $suff['message']);
        }

        return DB::transaction(function () use ($p, $dates) {
            $this->expireOpenRequests($p);

            $conflicts = $this->calendar->conflicts($dates, $this->vacatedIds($p));
            $requests = $conflicts->map(fn (CalendarActivity $a) => $this->openRequest($p, $a, $a->conflict_dates, null, 1));

            $p->update([
                'proposed_dates' => $dates,
                'status'         => $requests->isEmpty() ? 'settled' : 'awaiting_confirmation',
            ]);

            return ['status' => $p->status, 'conflicts' => $requests, 'warnings' => $this->calendar->warnings($dates)];
        });
    }

    /**
     * The date holder (or a Planning Officer overriding) answers a request.
     * Reject → holder keeps the date and the proposal returns to date selection (a rejected child
     * sends its parent back to choose another date). Accept → needs new dates, re-checked; a fresh
     * conflict becomes a child request.
     */
    public function respond(CalendarDateChangeRequest $r, bool $accept, ?array $newDates = null): CalendarProposal
    {
        if (! in_array($r->status, CalendarDateChangeRequest::OPEN, true)) {
            $this->fail('request', 'This request has already been answered.');
        }
        $p = $r->proposal;

        DB::transaction(function () use ($r, $p, $accept, $newDates) {
            if (! $accept) {
                $r->update(['status' => 'rejected', 'responded_at' => now()]);
                DB::afterCommit(fn () => $this->notifier->answered($r, false));
                if ($r->parent_id) {
                    $parent = CalendarDateChangeRequest::findOrFail($r->parent_id);
                    $this->expireDescendants($parent->id);
                    $parent->update([
                        'status' => 'pending', 'new_dates' => null, 'responded_at' => null,
                        'due_at' => $this->calendar->addWorkingDays(now(), self::RESPONSE_WORKING_DAYS),
                    ]);
                    $this->refreshStatus($p);
                } else {
                    $this->resetToDraft($p);
                }

                return;
            }

            $newDates = $this->calendar->normalizeDates($newDates ?? []);
            if (! $newDates) {
                $this->fail('new_dates', 'Select the new date(s) for your activity.');
            }
            if (array_intersect($newDates, $this->claimedDates($p, $r))) {
                $this->fail('new_dates', 'Those dates are already requested by this proposal.');
            }

            $ignore = array_merge($this->vacatedIds($p), [$r->affected_activity_id]);
            $conflicts = $this->calendar->conflicts($newDates, $ignore);

            $r->update(['status' => 'accepted', 'new_dates' => $newDates, 'responded_at' => now()]);
            DB::afterCommit(fn () => $this->notifier->answered($r, true));
            $conflicts->each(fn (CalendarActivity $a) => $this->openRequest($p, $a, $a->conflict_dates, $r->id, $r->depth + 1));
            $this->refreshStatus($p);
        });

        return $p->fresh();
    }

    /** A proponent abandons an unfinished proposal. */
    public function discard(CalendarProposal $p): void
    {
        $this->assertOpen($p);
        $p->delete(); // cancellations and requests cascade
    }

    // ── Steps 6–7: apply / finalize / revert ────────────────────────────────────

    /** Writes the settled proposal onto the calendar when its Document Tracking document is logged. */
    public function apply(CalendarProposal $p, int $documentId): void
    {
        $p->refresh(); // other requests may have settled it since this instance was loaded
        if ($p->status !== 'settled') {
            $this->fail('proposal', 'Finish the calendar steps before logging the proposal.');
        }

        try {
            DB::transaction(fn () => $this->applyLocked($p, $documentId));
        } catch (ValidationException $e) {
            $this->resetToDraft($p); // something changed underneath; the proponent re-plans
            throw $e;
        }
    }

    /** The document was approved: entries stop being "pending approval". */
    public function finalize(CalendarProposal $p): void
    {
        if (! $p->document_id) {
            return;
        }
        CalendarActivity::where('document_id', $p->document_id)->where('status', 'proposed')->get()->each(function ($a) use ($p) {
            $before = $this->snapshot($a);
            $a->update(['status' => 'programmed']);
            $this->log($a, 'finalized', $before, $this->snapshot($a), $p->id);
            CalendarUpdated::announce();
        });
    }

    /**
     * The document was withdrawn: restore every entry the proposal touched. Refuses (unless $force — a
     * Planning Officer's call) when anything changed since the proposal was logged: an entry edited or
     * moved by someone else, or old dates that are now held by another activity.
     */
    public function revert(CalendarProposal $p, bool $force = false): void
    {
        $p->refresh();
        if ($p->status !== 'logged') {
            $this->fail('proposal', 'Only a logged proposal can be reverted.');
        }

        DB::transaction(function () use ($p, $force) {
            $this->lockCalendar();
            $logs = CalendarActivityLog::where('proposal_id', $p->id)->where('action', 'like', 'applied.%')->orderByDesc('id')->get();
            $ids = $logs->pluck('calendar_activity_id')->unique()->all();
            CalendarActivity::whereIn('id', $ids)->lockForUpdate()->get();

            if (! $force) {
                foreach ($logs as $log) {
                    $changedSince = CalendarActivityLog::where('calendar_activity_id', $log->calendar_activity_id)
                        ->where('id', '>', $log->id)->where('action', '<>', 'finalized')->exists();
                    if ($changedSince) {
                        $this->fail('proposal', 'The calendar entry changed after this proposal was logged. Ask the Planning Office to review it.');
                    }
                }
                foreach ($logs->filter(fn ($l) => $l->before !== null) as $log) {
                    if ($this->calendar->conflicts($log->before['dates'], $ids)->isNotEmpty()) {
                        $this->fail('proposal', 'The original dates are now taken by another activity. Ask the Planning Office to review it.');
                    }
                }
            }

            foreach ($logs as $log) {
                $activity = CalendarActivity::find($log->calendar_activity_id);
                if (! $activity) {
                    continue;
                }
                if ($log->before === null) {
                    $activity->delete(); // an entry the proposal created never really existed
                    continue;
                }
                $current = $this->snapshot($activity);
                $b = $log->before;
                $activity->update(['status' => $b['status'], 'budget' => $b['budget'], 'budget_remaining' => $b['budget_remaining']]);
                $this->replaceDates($activity, $b['dates']);
                if (array_key_exists('co', $b)) {
                    $activity->coProponents()->sync($b['co']);
                }
                $this->log($activity, 'reverted', $current, $b, $p->id);
            }

            $p->update(['status' => 'reverted']);
            CalendarUpdated::announce();
        });
    }

    // ── internals ───────────────────────────────────────────────────────────────

    private function applyLocked(CalendarProposal $p, int $documentId): void
    {
        $this->lockCalendar();
        $p->setRawAttributes(CalendarProposal::whereKey($p->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
        if ($p->status !== 'settled') {
            $this->fail('proposal', 'This proposal was already logged or changed. Please start again.');
        }
        $suff = $this->sufficiency($p);
        if (! $suff['ok']) {
            $this->fail('cancellations', $suff['message']);
        }

        $dates = $p->proposed_dates;
        $programmed = $this->programmed($p);
        $cancels = $p->cancellations()->get();
        $accepted = $p->changeRequests()->where('status', 'accepted')->orderBy('id')->get()->keyBy('affected_activity_id');

        $ids = array_filter(array_merge([$programmed?->id], $cancels->pluck('cancelled_activity_id')->all(), $accepted->keys()->all()));
        $locked = CalendarActivity::whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');

        // Re-validate against what the calendar looks like right now.
        foreach ($cancels as $c) {
            $a = $locked[$c->cancelled_activity_id] ?? null;
            if (! $a || ! in_array($a->status, self::CANCELLABLE, true) || (float) $a->budget_remaining + 0.001 < (float) $c->budget_released) {
                $this->fail('cancellations', 'A cancelled activity changed while you were planning. Please review the cancellations again.');
            }
        }
        if ($p->calendar_activity_id && ! $programmed) {
            $this->fail('proposal', 'The programmed activity is no longer on the calendar.');
        }
        $ignore = array_filter(array_merge([$programmed?->id], $cancels->pluck('cancelled_activity_id')->all(), $accepted->keys()->all()));
        if ($this->calendar->conflicts($dates, $ignore, true)->isNotEmpty()) {
            $this->fail('dates', 'One of the selected dates was taken by another activity. Please choose the dates again.');
        }
        foreach ($accepted as $req) {
            if ($this->calendar->conflicts($req->new_dates, $ignore, true)->isNotEmpty()) {
                $this->fail('dates', 'A rescheduled date was taken by another activity. Please review the date changes.');
            }
        }

        // Mutations
        if ($programmed) {
            $a = $locked[$programmed->id];
            $before = $this->snapshot($a);
            $a->update(['status' => 'proposed', 'budget' => $p->proposed_budget, 'budget_remaining' => $p->proposed_budget, 'document_id' => $documentId]);
            $this->replaceDates($a, $dates);
            $this->shareWithCoProponents($a, $documentId);
            $this->log($a, 'applied.updated', $before, $this->snapshot($a), $p->id);
        } else {
            $a = CalendarActivity::create([
                'school_year_id' => SchoolYear::where('is_current', true)->value('id'),
                'kind' => $p->kind, 'title' => $p->title, 'status' => 'proposed',
                'budget' => $p->proposed_budget, 'budget_remaining' => $p->proposed_budget,
                'proponent_id' => $p->proponent_id, 'office_id' => $p->proponent?->office_id,
                'source' => 'proposal', 'document_id' => $documentId, 'created_by' => $p->proponent_id,
            ]);
            $this->replaceDates($a, $dates);
            $this->shareWithCoProponents($a, $documentId);
            $this->log($a, 'applied.created', null, $this->snapshot($a), $p->id);
        }

        foreach ($cancels as $c) {
            $a = $locked[$c->cancelled_activity_id];
            $before = $this->snapshot($a);
            $a->update(['status' => 'cancelled', 'budget_remaining' => 0]);
            $this->log($a, 'applied.cancelled', $before, $this->snapshot($a), $p->id);
        }

        foreach ($accepted as $req) {
            $a = $locked[$req->affected_activity_id];
            $before = $this->snapshot($a);
            $a->update(['status' => 'rescheduled']);
            $this->replaceDates($a, $req->new_dates);
            $this->log($a, 'applied.rescheduled', $before, $this->snapshot($a), $p->id);
        }

        $p->update(['status' => 'logged', 'document_id' => $documentId]);
        CalendarUpdated::announce();
        DB::afterCommit(function () use ($p, $cancels, $accepted) {
            CalendarActivity::with('proponent')->whereIn('id', $cancels->pluck('cancelled_activity_id'))->get()->each(fn ($a) => $this->notifier->cancelledForProposal($a, $p));
            CalendarActivity::with('proponent')->whereIn('id', $accepted->keys())->get()->each(fn ($a) => $this->notifier->rescheduled($a, $p));
        });
    }

    /** The calendar entry this proposal follows — only when the title still matches it. */
    private function programmed(CalendarProposal $p): ?CalendarActivity
    {
        $a = $p->calendar_activity_id ? CalendarActivity::active()->find($p->calendar_activity_id) : null;
        if (! $a || mb_strtolower(trim($a->title)) !== mb_strtolower(trim($p->title))) {
            return null;
        }

        return $a;
    }

    /** Activities whose current dates are being given up by this proposal (own entry, cancelled, moved). */
    private function vacatedIds(CalendarProposal $p): array
    {
        return array_values(array_filter(array_merge(
            [$this->programmed($p)?->id],
            $p->cancellations()->pluck('cancelled_activity_id')->all(),
            $p->changeRequests()->where('status', 'accepted')->pluck('affected_activity_id')->all(),
        )));
    }

    /** Dates the proposal (or an accepted move within it) has already claimed. */
    private function claimedDates(CalendarProposal $p, CalendarDateChangeRequest $except): array
    {
        $claimed = $p->proposed_dates ?? [];
        $p->changeRequests()->where('status', 'accepted')->where('id', '<>', $except->id)->get()
            ->each(function ($r) use (&$claimed) {
                $claimed = array_merge($claimed, $r->new_dates ?? []);
            });

        return $claimed;
    }

    private function openRequest(CalendarProposal $p, CalendarActivity $a, array $dates, ?int $parentId, int $depth): CalendarDateChangeRequest
    {
        $needsPlanning = ! $a->proponent_id || $depth > self::MAX_CHAIN_DEPTH;

        $request = CalendarDateChangeRequest::create([
            'proposal_id'          => $p->id,
            'affected_activity_id' => $a->id,
            'holder_id'            => $a->proponent_id,
            'requested_dates'      => $dates,
            'status'               => $needsPlanning ? 'escalated' : 'pending',
            'parent_id'            => $parentId,
            'depth'                => $depth,
            'due_at'               => $this->calendar->addWorkingDays(now(), self::RESPONSE_WORKING_DAYS),
        ]);
        DB::afterCommit(fn () => $this->notifier->requested($request));

        return $request;
    }

    private function refreshStatus(CalendarProposal $p): void
    {
        $open = $p->changeRequests()->whereIn('status', CalendarDateChangeRequest::OPEN)->exists();
        $p->update(['status' => $open ? 'awaiting_confirmation' : 'settled']);
    }

    private function expireOpenRequests(CalendarProposal $p): void
    {
        // Accepted moves go too: they were agreed for the dates being thrown away, and must not be applied later.
        $p->changeRequests()->whereIn('status', [...CalendarDateChangeRequest::OPEN, 'accepted'])->update(['status' => 'expired']);
    }

    /** Everything that hangs below a request (its children, theirs, …) — they belong to a date choice that no longer stands. */
    private function expireDescendants(int $requestId): void
    {
        $all = [];
        $frontier = [$requestId];
        while ($frontier) {
            $kids = array_diff(CalendarDateChangeRequest::whereIn('parent_id', $frontier)->pluck('id')->all(), $all);
            $all = array_merge($all, $kids);
            $frontier = $kids;
        }
        if ($all) {
            CalendarDateChangeRequest::whereIn('id', $all)->whereIn('status', [...CalendarDateChangeRequest::OPEN, 'accepted'])->update(['status' => 'expired']);
        }
    }

    /** Public so a failed filing can send the proposal back to planning from outside the (rolled back) transaction. */
    public function returnToDraft(CalendarProposal $p): void
    {
        $this->resetToDraft($p->refresh());
    }

    /** Serialises logging/reverting: a row lock held until the surrounding transaction commits. Take it before any plain read. */
    private function lockCalendar(): void
    {
        DB::table('calendar_locks')->insertOrIgnore(['name' => 'apply', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('calendar_locks')->where('name', 'apply')->lockForUpdate()->first();
    }

    private function resetToDraft(CalendarProposal $p): void
    {
        $this->expireOpenRequests($p);
        $p->update(['status' => 'draft', 'proposed_dates' => null]);
    }

    private function assertOpen(CalendarProposal $p): void
    {
        if (! in_array($p->status, self::OPEN_PROPOSAL, true)) {
            $this->fail('proposal', 'This proposal is already logged.');
        }
    }

    private function replaceDates(CalendarActivity $a, array $dates): void
    {
        $a->dates()->delete();
        foreach ($this->calendar->normalizeDates($dates) as $d) {
            $a->dates()->create(['date' => $d]);
        }
        $a->unsetRelation('dates');
    }

    private function snapshot(CalendarActivity $a): array
    {
        return [
            'status'           => $a->status,
            'budget'           => (float) $a->budget,
            'budget_remaining' => (float) $a->budget_remaining,
            'dates'            => $a->dates()->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all(),
            'co'               => $a->coProponents()->pluck('users.id')->sort()->values()->all(),
        ];
    }

    /** The document's co-proponents become co-proponents of the calendar entry (they see its budget and answer date requests). */
    private function shareWithCoProponents(CalendarActivity $a, int $documentId): void
    {
        $ids = DB::table('document_co_proponents')->where('document_id', $documentId)->pluck('user_id')->all();
        if ($ids) {
            $a->coProponents()->syncWithoutDetaching($ids);
        }
    }

    private function log(CalendarActivity $a, string $action, ?array $before, ?array $after, ?int $proposalId, ?User $actor = null): void
    {
        CalendarActivityLog::create([
            'calendar_activity_id' => $a->id,
            'actor_id'             => $actor?->id ?? $a->proponent_id,
            'proposal_id'          => $proposalId,
            'action'               => $action,
            'before'               => $before,
            'after'                => $after,
        ]);
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
