<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\User;
use App\Services\DigitalSignatureService;

/**
 * Teacher → Academic Unit Head → CID Chief sign-off for a class record.
 * Status values stay draft/submitted/checked; the AUH stage lives in
 * auh_checked_at/auh_checked_by_id. Every stage verifies the signer's PIN
 * (when they have one) BEFORE any state change, then signs the record's
 * score hash. A signing failure (e.g. dev has a KMS ARN but no AWS
 * credentials) is logged and never blocks the workflow — the stage prints
 * as unsigned, same as ITJobRequestController::trySign().
 */
class ClassRecordSignoffService
{
    public const STAGE_TEACHER = 'teacher_submission';
    public const STAGE_AUH = 'auh_check';
    public const STAGE_CID = 'cid_chief_check';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordMonitorScopeService $monitorScope,
    ) {}

    /** draft | awaiting_auh | awaiting_cid | checked | archived */
    public function stage(ClassRecord $record): string
    {
        return match (true) {
            $record->status === 'submitted' && $record->auh_checked_at !== null => 'awaiting_cid',
            $record->status === 'submitted' => 'awaiting_auh',
            default => (string) $record->status,
        };
    }

    public function canAuhCheck(ClassRecord $record, User $user): bool
    {
        return $record->status === 'submitted'
            && $record->auh_checked_at === null
            && ! in_array((int) $user->id, $record->allTeacherIds(), true)
            && $this->monitorScope->isUnitHead($user)
            && $this->monitorScope->canView($user, $record);
    }

    public function canFinalCheck(ClassRecord $record, User $user): bool
    {
        if ($record->status !== 'submitted') {
            return false;
        }
        if ($user->hasPermission('class-records.admin')) {
            return true;
        }

        return $user->hasRole('CID Chief')
            && $record->auh_checked_at !== null
            && ! in_array((int) $user->id, $record->allTeacherIds(), true);
    }

    public function submit(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $record->update(['status' => 'submitted', 'submitted_at' => now()]);
        $this->sign($record, $user, self::STAGE_TEACHER);
    }

    public function auhCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $record->update(['auh_checked_at' => now(), 'auh_checked_by_id' => $user->id]);
        $this->sign($record, $user, self::STAGE_AUH);
    }

    public function finalCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $record->update(['status' => 'checked', 'checked_at' => now(), 'checked_by_id' => $user->id]);

        $actingAsAdmin = $user->hasPermission('class-records.admin') && ! $user->hasRole('CID Chief');
        $this->sign($record, $user, self::STAGE_CID, $actingAsAdmin ? ['acting_as' => 'admin'] : []);
    }

    /** sha256 input: record id + per quarter every assessment's max score and every active student's scores. */
    public function contentHash(ClassRecord $record): string
    {
        $quarters = ClassRecordQuarter::where('class_record_id', $record->id)
            ->orderBy('quarter')
            ->with(['assessments', 'students.scores'])
            ->get()
            ->map(fn (ClassRecordQuarter $q) => [
                'quarter' => $q->quarter,
                'assessments' => $q->assessments->sortBy('id')->map(fn ($a) => [$a->id, (float) $a->max_score])->values()->all(),
                'scores' => $q->students->sortBy('id')->map(fn ($s) => [
                    $s->id,
                    $s->scores->sortBy('class_record_assessment_id')
                        ->map(fn ($sc) => [$sc->class_record_assessment_id, $sc->score === null ? null : (float) $sc->score])
                        ->values()->all(),
                ])->values()->all(),
            ])->all();

        return json_encode(['record' => $record->id, 'quarters' => $quarters]);
    }

    private function sign(ClassRecord $record, User $user, string $stage, array $extra = []): void
    {
        try {
            $this->signatures->sign(
                signer: $user,
                signableType: ClassRecord::class,
                signableId: $record->id,
                documentTitle: "Class Record — {$record->subject_name} — {$record->year_level_section}",
                contentToHash: $this->contentHash($record),
                metadata: array_merge(['stage' => $stage], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('Class record sign failed', [
                'class_record_id' => $record->id, 'stage' => $stage, 'error' => $e->getMessage(),
            ]);
        }
    }
}
