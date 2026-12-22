<?php

namespace App\Services\IPCRV2;

use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ResultService;

/**
 * The Quality rating of the IPCR V2 Core row "…Teaching Performance Evaluation Tool by Students", taken from the
 * teacher's finalized CID-17 student evaluation. Live until the IPCR is rated, then frozen in student_eval_q.
 */
class IpcrV2StudentEvalService
{
    /** Statuses where targets are not yet approved: the value stays hidden. */
    private const HIDDEN_STATUSES = [
        IpcrV2WorkflowService::STATUS_NEW_TARGET,
        IpcrV2WorkflowService::STATUS_FOR_REVIEW,
        IpcrV2WorkflowService::STATUS_RETURNED,
    ];

    /** The only statuses where the value is still read live; from Rated on it is whatever was frozen (or nothing). */
    private const LIVE_STATUSES = [
        IpcrV2WorkflowService::STATUS_TARGETS_APPROVED,
        IpcrV2WorkflowService::STATUS_FOR_RATING,
    ];

    /** Per-term lookups shared while `remembering()` runs; null means always query. */
    private static ?array $memo = null;

    public function __construct(private readonly ResultService $results) {}

    /** For reading many rows at once: one query per term instead of two per row. */
    public static function remembering(callable $read): mixed
    {
        $outer = self::$memo;
        self::$memo ??= [];
        try {
            return $read();
        } finally {
            self::$memo = $outer;
        }
    }

    public function isStudentEvalRow(IpcrV2CoreItem $item): bool
    {
        return preg_match('/Tool by Students\s*$/i', (string) $item->success_indicator) === 1;
    }

    public function isVisibleStatus(string $status): bool
    {
        return ! in_array($status, self::HIDDEN_STATUSES, true);
    }

    /** The value to show for this row, or null when it is hidden or there is no finalized result yet. */
    public function resolve(IpcrV2CoreItem $item): ?float
    {
        if (! $this->isStudentEvalRow($item)) {
            return null;
        }
        $item->loadMissing('ipcr');
        if (! $item->ipcr || ! $this->isVisibleStatus((string) $item->ipcr->status)) {
            return null;
        }
        if ($item->student_eval_q !== null) {
            return (float) $item->student_eval_q;
        }

        return in_array($item->ipcr->status, self::LIVE_STATUSES, true) ? $this->liveValue($item) : null;
    }

    /** Respondent-weighted mean of the teacher's finalized results for this row's subject and term. */
    public function liveValue(IpcrV2CoreItem $item): ?float
    {
        $item->loadMissing('ipcr', 'employeeFunction.loadAssignment');
        $assignment = $item->employeeFunction?->loadAssignment;
        if (! $assignment || ! $item->ipcr) {
            return null;
        }
        $term = $assignment->academic_term_id;
        $finalized = fn () => Period::where('academic_term_id', $term)->where('status', 'finalized')->pluck('id');

        if (self::$memo === null) {
            $periodIds = $finalized();
            if ($periodIds->isEmpty()) {
                return null;
            }
            $results = Result::whereIn('period_id', $periodIds)
                ->where('teacher_id', $item->ipcr->user_id)
                ->where('subject_id', $assignment->subject_id)
                ->get();
        } else {
            $all = self::$memo[$term] ??= Result::whereIn('period_id', $finalized())->get();
            $results = $all->where('teacher_id', $item->ipcr->user_id)->where('subject_id', $assignment->subject_id);
        }
        $overall = $this->results->rollup($results)['overall'];

        return $overall === null ? null : round($overall, 2);
    }

    /** Save the live value on every "by Students" row; called when the IPCR becomes Rated. */
    public function freeze(IpcrV2Record $record): void
    {
        foreach ($record->coreItems()->get() as $item) {
            if ($this->isStudentEvalRow($item)) {
                $item->setRelation('ipcr', $record);
                $item->update(['student_eval_q' => $this->liveValue($item)]);
            }
        }
    }

    /** Forget the saved value so the row reads live again; called when the IPCR returns to Targets Approved. */
    public function clear(IpcrV2Record $record): void
    {
        $record->coreItems()->whereNotNull('student_eval_q')->update(['student_eval_q' => null]);
    }
}
