<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\Office;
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

    /**
     * Only the head of a unit that covers a teacher on this record. Deliberately NOT
     * ClassRecordMonitorScopeService::canView(): that is campus-wide for admins and
     * CID Chiefs, which would let any of them who happens to head some office do the
     * AUH check on every record.
     */
    public function canAuhCheck(ClassRecord $record, User $user): bool
    {
        if ($record->status !== 'submitted' || $record->auh_checked_at !== null) {
            return false;
        }

        $teacherIds = $record->allTeacherIds();
        if (in_array((int) $user->id, $teacherIds, true)) {
            return false;
        }

        $officeIds = Office::where('unit_head', $user->id)->pluck('id');

        return $officeIds->isNotEmpty()
            && User::whereIn('id', $teacherIds)->whereIn('office_id', $officeIds)->exists();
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
            && (int) $record->auh_checked_by_id !== (int) $user->id          // never both "Checked by" signatures
            && ! in_array((int) $user->id, $record->allTeacherIds(), true);
    }

    public function submit(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $this->transition($record, ['status' => 'draft'], ['status' => 'submitted', 'submitted_at' => now()]);
        $this->sign($record, $user, self::STAGE_TEACHER);
    }

    public function auhCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $this->transition($record, ['status' => 'submitted', 'auh_checked_at' => null], ['auh_checked_at' => now(), 'auh_checked_by_id' => $user->id]);
        $this->sign($record, $user, self::STAGE_AUH);
    }

    public function finalCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $this->transition($record, ['status' => 'submitted'], ['status' => 'checked', 'checked_at' => now(), 'checked_by_id' => $user->id]);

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

    /**
     * Atomic stage change: the update only lands if the record is still in the state the
     * caller authorized against. A double-click, retry or racing request that loaded the
     * record earlier gets a 409 instead of signing and notifying a second time.
     */
    private function transition(ClassRecord $record, array $expect, array $set): void
    {
        $query = ClassRecord::whereKey($record->id);
        foreach ($expect as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        if ($query->update($set) !== 1) {
            abort(409, 'This class record was just updated by someone else. Refresh the page.');
        }

        $record->forceFill($set)->syncOriginal();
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
