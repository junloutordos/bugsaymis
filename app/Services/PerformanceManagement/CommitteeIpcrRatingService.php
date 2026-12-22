<?php

namespace App\Services\PerformanceManagement;

use App\Models\Accomplishment;
use App\Models\CommitteeTaskUpdate;
use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Bridges a term-scoped FacultyCommitteeAssignment to the IPCR V2 Support
 * Item(s) it materialized into — the same `committee_assignment:{id}`
 * sync_source_key EmployeeFunctionSyncService already writes is the only
 * linkage; no new column needed.
 */
class CommitteeIpcrRatingService
{
    public function resolveSupportItems(FacultyCommitteeAssignment $assignment): Collection
    {
        $period = IPCRRatingPeriod::forTerm($assignment->academicTerm);
        if (! $period) {
            return collect();
        }

        $record = IpcrV2Record::where('user_id', $assignment->user_id)
            ->where('rating_period_id', $period->id)
            ->first();
        if (! $record) {
            return collect();
        }

        $function = EmployeeFunction::where('sync_source_key', 'committee_assignment:' . $assignment->id)
            ->where('user_id', $assignment->user_id)
            ->first();
        if (! $function) {
            return collect();
        }

        return IpcrV2SupportItem::where('ipcr_v2_id', $record->id)
            ->where('employee_function_id', $function->id)
            ->get();
    }

    /**
     * Set-based version of resolveSupportItems() for list pages (My Committees, Show): 4 queries total instead of
     * 4 per assignment. Returns a map of assignment id => Collection of IpcrV2SupportItem (with ipcr eager loaded).
     *
     * @param  \Illuminate\Support\Collection<int, FacultyCommitteeAssignment>  $assignments
     * @return \Illuminate\Support\Collection<int, Collection>
     */
    public function resolveSupportItemsBatch(Collection $assignments): Collection
    {
        $empty = $assignments->mapWithKeys(fn ($a) => [$a->id => collect()]);
        if ($assignments->isEmpty()) {
            return $empty;
        }

        // Each seat is rated in the period its academic term belongs to (not blindly the current one).
        $assignments->loadMissing('academicTerm');
        $periodByTerm = $assignments->pluck('academicTerm')->filter()->unique('id')
            ->mapWithKeys(fn ($t) => [$t->id => IPCRRatingPeriod::forTerm($t)?->id]);
        $periodIds = $periodByTerm->filter()->unique()->values();
        if ($periodIds->isEmpty()) {
            return $empty;
        }

        $records = IpcrV2Record::whereIn('user_id', $assignments->pluck('user_id')->unique())
            ->whereIn('rating_period_id', $periodIds)->get();
        $recordFor = fn ($a) => $records->first(fn ($r) => $r->user_id === $a->user_id && $r->rating_period_id === $periodByTerm->get($a->academic_term_id));
        $recordByUser = $records->keyBy('user_id');
        $functionByKey = EmployeeFunction::whereIn('sync_source_key', $assignments->map(fn ($a) => 'committee_assignment:' . $a->id))
            ->whereIn('user_id', $assignments->pluck('user_id')->unique())
            ->get()->keyBy('sync_source_key');
        if ($records->isEmpty() || $functionByKey->isEmpty()) {
            return $empty;
        }

        $items = IpcrV2SupportItem::with('ipcr')
            ->whereIn('ipcr_v2_id', $records->pluck('id'))
            ->whereIn('employee_function_id', $functionByKey->pluck('id'))
            ->get();

        return $assignments->mapWithKeys(function ($a) use ($recordFor, $functionByKey, $items) {
            $record   = $recordFor($a);
            $function = $functionByKey->get('committee_assignment:' . $a->id);

            return [$a->id => ($record && $function)
                ? $items->where('ipcr_v2_id', $record->id)->where('employee_function_id', $function->id)->values()
                : collect()];
        });
    }

    public function isCommitteeSourced(IpcrV2SupportItem $item): bool
    {
        $sourceKey = $item->employeeFunction?->sync_source_key;

        return $sourceKey !== null && str_starts_with($sourceKey, 'committee_assignment:');
    }

    /**
     * A committee chair rates while the member's targets are approved or the IPCR is awaiting rating. Once the
     * supervisor has rated it (or it is with HR / PMT / the Director) the chair's input is closed.
     */
    private const RATABLE_STATUSES = [
        IpcrV2WorkflowService::STATUS_TARGETS_APPROVED,
        IpcrV2WorkflowService::STATUS_FOR_RATING,
    ];

    /**
     * Records the chair's three ratings and comments. The member's own actual_accomplishment and mov_link are NEVER
     * touched here; the chair's words go in chair_remarks.
     */
    public function rate(IpcrV2SupportItem $item, array $data, ?int $raterId = null): IpcrV2SupportItem
    {
        $record = $item->ipcr()->firstOrFail();

        if ($record->usesRowRaters()) {
            // The row's own rater only; columns already marked not applicable stay that way.
            app(\App\Services\IPCRV2\Rating\RowRatingService::class)->rate(
                \App\Models\User::findOrFail($raterId),
                $item,
                $data,
                $item->na_columns ?? [],
                $data['remarks'] ?? null,
            );

            return $item->fresh();
        }

        if (! in_array($record->status, self::RATABLE_STATUSES, true)) {
            $notYet = in_array($record->status, [IpcrV2WorkflowService::STATUS_NEW_TARGET, IpcrV2WorkflowService::STATUS_FOR_REVIEW, IpcrV2WorkflowService::STATUS_RETURNED], true);
            throw ValidationException::withMessages(['status' => $notYet
                ? "This member's IPCR V2 targets are not yet approved — rating is not available until then."
                : "This member's IPCR V2 has already been rated and moved on to review, so the chair can no longer change the rating."]);
        }

        if (! $record->isMutable()) {
            throw ValidationException::withMessages([
                'status' => 'This IPCR V2 record is finalized or its rating period is closed and can no longer be rated.',
            ]);
        }

        $rowAverage = round(($data['quality_rating'] + $data['efficiency_rating'] + $data['timeliness_rating']) / 3, 2);

        $item->update([
            'quality_rating' => $data['quality_rating'],
            'efficiency_rating' => $data['efficiency_rating'],
            'timeliness_rating' => $data['timeliness_rating'],
            'row_average' => $rowAverage,
            'chair_remarks' => $data['remarks'] ?? $item->chair_remarks,
            'chair_rated_by' => $raterId,
            'chair_rated_at' => now(),
        ]);

        return $item->fresh();
    }

    /**
     * Everything the chair should look at before rating one committee seat: the member's committee board
     * accomplishment posts for the rating period and the diary entries linked to the item. Read-only.
     */
    public function evidenceFor(FacultyCommitteeAssignment $assignment, ?IpcrV2SupportItem $item = null): array
    {
        $period = IPCRRatingPeriod::current()->first();

        $updates = CommitteeTaskUpdate::query()
            ->where('user_id', $assignment->user_id)
            ->where('is_accomplishment', true)
            ->whereHas('task', fn ($q) => $q->where('committee_id', $assignment->committee_id))
            ->when($period?->start_date, fn ($q, $d) => $q->where('created_at', '>=', $d->copy()->startOfDay()))
            ->when($period?->end_date, fn ($q, $d) => $q->where('created_at', '<=', $d->copy()->endOfDay()))
            ->with('task:id,title')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn ($u) => ['id' => $u->id, 'task' => $u->task?->title, 'body' => $u->body, 'mov_link' => $u->mov_link, 'at' => $u->created_at->toIso8601String()]);

        $diary = $item
            ? Accomplishment::with('photos')->where('user_id', $assignment->user_id)->where('ipcr_v2_support_item_id', $item->id)
                ->orderByDesc('accomplishment_date')->limit(30)->get()
                ->map(fn ($a) => ['id' => $a->id, 'date' => $a->accomplishment_date->toDateString(), 'description' => $a->description,
                    'proofs' => $a->photos->map(fn ($p) => ['name' => $p->file_name, 'url' => $p->url])->values()])
            : collect();

        return ['board_updates' => $updates->values(), 'diary' => $diary->values()];
    }
}
