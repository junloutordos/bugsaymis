<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\User;
use App\Services\DigitalSignatureService;

/**
 * Teacher → Academic Unit Head → Assistant CID Chief for Academic Affairs (ACIDAA) →
 * CID Chief sign-off for a class record. Status values stay draft/submitted/checked; the AUH
 * stage lives in auh_checked_at/auh_checked_by_id and the ACIDAA stage in
 * acidaa_checked_at/acidaa_checked_by_id. The ACIDAA stage is skipped when the ACIDAA already
 * acts as the AUH, when nobody holds the designation, or when they teach the record. Every stage verifies the signer's PIN
 * (when they have one) BEFORE any state change, then signs the record's
 * score hash. A signing failure (e.g. dev has a KMS ARN but no AWS
 * credentials) is logged and never blocks the workflow — the stage prints
 * as unsigned, same as ITJobRequestController::trySign().
 */
class ClassRecordSignoffService
{
    public const STAGE_TEACHER = 'teacher_submission';
    public const STAGE_AUH = 'auh_check';
    public const STAGE_ACIDAA = 'acidaa_check';
    public const STAGE_CID = 'cid_chief_check';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
    ) {}

    /** draft | awaiting_auh | awaiting_acidaa | awaiting_cid | checked | archived */
    public function stage(ClassRecord $record): string
    {
        return match (true) {
            $record->status === 'submitted' && $record->auh_checked_at !== null
                && $record->acidaa_checked_at === null && $this->needsAcidaaStage($record) => 'awaiting_acidaa',
            $record->status === 'submitted' && $record->auh_checked_at !== null => 'awaiting_cid',
            $record->status === 'submitted' => 'awaiting_auh',
            default => (string) $record->status,
        };
    }

    /**
     * Heads of the units that cover a teacher on this record, excluding the record's own
     * teachers (a teacher never checks their own work).
     *
     * @return array<int>
     */
    private function unitHeadIds(ClassRecord $record): array
    {
        $teacherIds = $record->allTeacherIds();
        $officeIds = User::whereIn('id', $teacherIds)->whereNotNull('office_id')->pluck('office_id');

        return Office::whereIn('id', $officeIds)
            ->whereNotNull('unit_head')
            ->pluck('unit_head')
            ->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => in_array($id, $teacherIds, true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * True when the record's own teacher is a unit head and no other head covers it: the
     * "Checked by" would repeat the teacher's name, so the Assistant CID Chief for Academic
     * Affairs checks it instead.
     */
    public function auhIsAcidaa(ClassRecord $record): bool
    {
        return $this->unitHeadIds($record) === []
            && Office::whereIn('unit_head', $record->allTeacherIds())->exists();
    }

    /** Current-school-year holder of the ACIDAA designation, unless they are a teacher on the record. */
    public function acidaaFor(ClassRecord $record): ?User
    {
        $schoolYearId = $record->school_year_id ?? SchoolYear::where('is_current', true)->value('id');
        $user = $this->acidaaForSchoolYear($schoolYearId);

        if (! $user || in_array((int) $user->id, $record->allTeacherIds(), true)) {
            return null;
        }

        return $user;
    }

    /** Holder of the ACIDAA designation for a school year (current one when null). */
    public function acidaaForSchoolYear(?int $schoolYearId): ?User
    {
        $schoolYearId ??= SchoolYear::where('is_current', true)->value('id');
        if (! $schoolYearId) {
            return null;
        }

        $designationIds = Designation::whereIn('code', ['ACIDAA', 'SUP-ACIDAA'])
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        $userId = LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('school_year_id', $schoolYearId)
            ->latest('id')
            ->value('user_id');

        return $userId ? User::find($userId) : null;
    }

    /**
     * Holder of the CID Chief designation (Faculty Loading → Supervisory) for a school year
     * (current one when null). Unlike acidaaFor() there is no teacher exclusion: the chief
     * signs the last stage regardless.
     */
    public function cidChiefForSchoolYear(?int $schoolYearId): ?User
    {
        $schoolYearId ??= SchoolYear::where('is_current', true)->value('id');
        if (! $schoolYearId) {
            return null;
        }

        $designationIds = Designation::where('code', 'CID-Chief')->pluck('id');

        $userId = LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('school_year_id', $schoolYearId)
            ->whereHas('faculty', fn ($q) => $q->where('status', '<>', 'inactive'))
            ->latest('id')
            ->value('user_id');

        return $userId ? User::find($userId) : null;
    }

    public function cidChiefFor(ClassRecord $record): ?User
    {
        return $this->cidChiefForSchoolYear($record->school_year_id);
    }

    /**
     * Who does the "Checked by" (AUH) stage for this record: the head of the teacher's unit, or
     * the ACIDAA when the teacher is the unit head. Null when nobody can (only an admin then).
     */
    public function auhApprover(ClassRecord $record): ?User
    {
        if ($this->auhIsAcidaa($record)) {
            return $this->acidaaFor($record);
        }

        $headIds = $this->unitHeadIds($record);
        $primaryOfficeId = $record->teacher_id ? User::whereKey($record->teacher_id)->value('office_id') : null;
        $primaryHead = $primaryOfficeId ? (int) Office::whereKey($primaryOfficeId)->value('unit_head') : 0;
        $headId = in_array($primaryHead, $headIds, true) ? $primaryHead : ($headIds[0] ?? null);

        return $headId ? User::find($headId) : null;
    }

    /** Position title printed for the AUH stage. */
    public function auhPosition(ClassRecord $record): string
    {
        return $this->auhIsAcidaa($record) ? 'Assistant CID Chief for Academic Affairs' : 'Academic Unit Head';
    }

    /**
     * Whether the ACIDAA stage is part of this record's chain. Once the record is checked it
     * only counts if the ACIDAA actually signed (records checked before the stage existed, or
     * by an admin, keep their three signatories).
     */
    public function needsAcidaaStage(ClassRecord $record): bool
    {
        if ($record->acidaa_checked_at !== null) {
            return true;
        }
        if ($record->status === 'checked' || $this->auhIsAcidaa($record)) {
            return false;
        }

        $acidaa = $this->acidaaFor($record);

        return $acidaa !== null && (int) $record->auh_checked_by_id !== (int) $acidaa->id;
    }

    /**
     * Read-only access for the ACIDAA: on a record they approve in place of the AUH, and on
     * every record that has reached (or passed) their own stage.
     */
    public function isAcidaaApprover(ClassRecord $record, User $user): bool
    {
        if ($this->acidaaFor($record)?->id !== $user->id) {
            return false;
        }

        return $this->auhIsAcidaa($record)
            || ($record->auh_checked_at !== null && in_array($record->status, ['submitted', 'checked'], true));
    }

    public function canAcidaaCheck(ClassRecord $record, User $user): bool
    {
        return $record->status === 'submitted'
            && $record->auh_checked_at !== null
            && $record->acidaa_checked_at === null
            && $this->needsAcidaaStage($record)
            && $this->acidaaFor($record)?->id === $user->id;
    }

    /**
     * Only the head of a unit that covers a teacher on this record, or — when that head is the
     * teacher — the ACIDAA. Deliberately NOT ClassRecordMonitorScopeService::canView(): that is
     * campus-wide for admins and CID Chiefs, which would let any of them who happens to head
     * some office do the AUH check on every record.
     */
    public function canAuhCheck(ClassRecord $record, User $user): bool
    {
        if ($record->status !== 'submitted' || $record->auh_checked_at !== null) {
            return false;
        }

        if (in_array((int) $user->id, $record->allTeacherIds(), true)) {
            return false;
        }

        return in_array((int) $user->id, $this->unitHeadIds($record), true)
            || $this->isAcidaaApprover($record, $user);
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
            && ($record->acidaa_checked_at !== null || ! $this->needsAcidaaStage($record))
            && (int) $record->auh_checked_by_id !== (int) $user->id          // never both "Checked by" signatures
            && (int) $record->acidaa_checked_by_id !== (int) $user->id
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

    public function acidaaCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $this->transition($record, ['status' => 'submitted', 'acidaa_checked_at' => null], ['acidaa_checked_at' => now(), 'acidaa_checked_by_id' => $user->id]);
        $this->sign($record, $user, self::STAGE_ACIDAA);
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
