<?php

namespace App\Services\TeacherEvaluation;

use App\Jobs\SendTeacherEvaluationRelease;
use App\Jobs\SendUnitHeadEvaluationRelease;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

class ReleaseService
{
    public function __construct(private ModerationService $moderation, private FollowUpService $followUp, private UnitResolver $units, private DeliveryLog $deliveries, private ReleaseSigningService $signing) {}

    /** @return array{released:int, blocked:array<int,string>} */
    public function release(Period $period, array $resultIds, User $by, ?string $pin = null): array
    {
        if ($period->status !== 'finalized') {
            throw new \DomainException('Finalize the results before releasing them.');
        }

        // Role, PIN and signature image are checked BEFORE anything changes: a wrong PIN releases nothing.
        $this->signing->assertCanSign($by, $pin);

        $released = [];
        $blocked = [];
        $signature = null;
        DB::transaction(function () use ($period, $resultIds, $by, &$released, &$blocked, &$signature) {
            foreach (Result::where('period_id', $period->id)->whereIn('id', $resultIds)->get() as $result) {
                if ($this->needsRemarks($result)) {
                    $blocked[$result->id] = 'Approve the consolidated remarks before releasing this result.';
                    continue;
                }
                $result->update([
                    'released_at' => now(), 'released_by' => $by->id, 'release_version' => (int) $result->release_version + 1,
                    'released_snapshot' => $this->snapshot($result),
                ]);
                $released[] = $result;
            }
            if ($released) {
                $signature = $this->signing->sign($period, $released, $by);
                foreach ($released as $result) {
                    $result->update(['release_signature_id' => $signature->id]);
                }
            }
        });

        $teacherIds = collect($released)->pluck('teacher_id')->unique()->map(fn ($id) => (int) $id);
        foreach ($teacherIds as $teacherId) {
            $this->followUp->ensureRows($period, $teacherId);
            $row = $this->deliveries->queue($period->id, $teacherId, 'teacher');
            dispatch(new SendTeacherEvaluationRelease($period->id, $teacherId, $row->version));
        }

        // One unit summary per head; the job re-resolves the head's full released scope, so a partial re-release
        // still gives the head a complete, current summary.
        foreach (array_keys($this->units->headsFor($teacherIds->all())) as $headId) {
            $row = $this->deliveries->queue($period->id, (int) $headId, 'unit_head');
            dispatch(new SendUnitHeadEvaluationRelease($period->id, (int) $headId, $row->version));
        }

        if ($released) {
            AuditLogger::log([
                'action' => 'teacher_eval.release', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
                'new_values' => ['result_ids' => collect($released)->pluck('id')->all()],
            ]);
            AuditLogger::log([
                'action' => 'teacher_eval.release.signed', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
                'new_values' => ['signature_id' => $signature->id],
            ]);
        }

        return ['released' => count($released), 'blocked' => $blocked];
    }

    /** Small classes never get remarks (a paraphrase of 1-4 comments identifies the author), so they never need them. */
    public function needsRemarks(Result $result): bool
    {
        if ($result->remarks_status === 'approved' || ! $result->comments_visible_to_teacher) {
            return false;
        }
        $comments = $this->moderation->visibleComments($result);

        return (bool) ($comments['strengths'] || $comments['suggestions']);
    }

    /** Exactly what teachers/AUHs may read, frozen at release so later CID edits only go live on a re-release. */
    private function snapshot(Result $result): array
    {
        return [
            'comments' => $this->moderation->teacherComments($result),
            'remarks' => $result->remarks_status === 'approved' && $result->comments_visible_to_teacher
                ? ['positive' => $result->remarks_positive, 'suggestions' => $result->remarks_suggestions]
                : null,
        ];
    }
}
