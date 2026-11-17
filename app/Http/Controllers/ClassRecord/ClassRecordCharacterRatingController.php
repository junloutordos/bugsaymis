<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Services\AuditLogger;
use App\Services\ClassRecord\CharacterRatingPdfService;
use App\Services\ClassRecord\CharacterRatingService;
use App\Services\ClassRecord\CharacterSheetSigningService;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\SCM\Documents\BehaviorDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\Rule;

/**
 * CIM 4.6 Character Rating entered by subject teachers inside the class record (SWR-2026-0006).
 * Only a teacher ON the record can write; admins, monitors and the section's homeroom coordinator
 * see the completion board but never another teacher's individual ratings.
 */
class ClassRecordCharacterRatingController extends Controller
{
    public function __construct(
        private readonly CharacterRatingService $ratings,
        private readonly ClassRecordMonitorScopeService $monitorScope,
        private readonly AdvisoryScheduleScopeService $advisoryScope,
        private readonly CharacterSheetSigningService $signing,
        private readonly CharacterRatingPdfService $pdf,
    ) {}

    // GET /class-records/{cr}/quarters/{q}/character-rating
    public function index(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canView($request, $classRecord), 403);
        $quarter = $this->quarter($classRecord, $q);
        $raterId = $this->raterId($request, $classRecord);
        $isRater = $raterId !== null;
        $students = $this->ratings->students($quarter);
        $submission = $isRater ? $this->ratings->submission($quarter, $raterId) : null;

        return response()->json([
            'traits' => BehaviorDocuments::TRAITS,
            'students' => $students->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->full_name, 'sex' => $s->sex,
            ])->values(),
            'mine' => $isRater ? (object) $this->ratings->mine($quarter, $raterId) : (object) [],
            'is_rater' => $isRater,
            'status' => $submission?->status ?? ($isRater ? 'draft' : null),
            'completed_at' => $submission?->completed_at?->toIso8601String(),
            'locked' => (bool) $quarter->is_locked || ! $classRecord->isCurrentSchoolYear(),
            'board' => $this->ratings->board($classRecord, $quarter),
            'signing' => $isRater ? $this->signing->readiness($user) + ['signed_at' => $this->signing->current($submission)?->signed_at?->toIso8601String()] : null,
        ]);
    }

    // POST /class-records/{cr}/quarters/{q}/character-rating — autosave one student's row
    public function store(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $quarter = $this->writableQuarter($request, $classRecord, $q);
        $data = $request->validate([
            'class_record_student_id' => ['required', 'integer'],
            'ratings' => ['required', 'array'],
            'ratings.*' => ['nullable', Rule::in(Rating::SCALE)],
        ]);

        $row = $this->ratings->save($quarter, $this->raterId($request, $classRecord), (int) $data['class_record_student_id'], $data['ratings']);

        return response()->json(['ok' => true, 'ratings' => $row, ...$this->progress($classRecord, $quarter, $request)]);
    }

    // POST …/character-rating/fill
    public function fill(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $quarter = $this->writableQuarter($request, $classRecord, $q);
        $data = $request->validate([
            'rating' => ['required', Rule::in(Rating::SCALE)],
            'only_blank' => ['sometimes', 'boolean'],
            'student_ids' => ['sometimes', 'array'],
            'student_ids.*' => ['integer'],
        ]);

        $n = $this->ratings->fill($quarter, $this->raterId($request, $classRecord), $data['rating'], $request->boolean('only_blank', true), $data['student_ids'] ?? null);

        return response()->json(['ok' => true, 'count' => $n, 'mine' => (object) $this->ratings->mine($quarter, $this->raterId($request, $classRecord)), ...$this->progress($classRecord, $quarter, $request)]);
    }

    // POST …/character-rating/complete
    public function complete(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $quarter = $this->writableQuarter($request, $classRecord, $q);
        $request->validate(['pin' => ['nullable', 'string', 'max:12']]);
        $signer = $request->user();
        $raterId = $this->raterId($request, $classRecord);

        // PIN + signature image are checked BEFORE anything changes.
        $this->signing->assertReadyToSign($signer, $request->input('pin'));

        $sub = DB::transaction(function () use ($quarter, $raterId, $signer) {
            $sub = $this->ratings->complete($quarter, $raterId);
            if ($this->signing->current($sub) === null) {
                $sig = $this->signing->sign($quarter, $sub, $signer);
                AuditLogger::log([
                    'user_id' => $signer->id, 'action' => 'class_record.character.signed',
                    'auditable_type' => $sub::class, 'auditable_id' => $sub->id,
                    'new_values' => ['quarter' => $quarter->quarter, 'rater_id' => $raterId, 'cycle' => $sub->signature_cycle, 'token' => $sig->verification_token],
                ]);
            }

            return $sub;
        });

        return response()->json(['ok' => true, 'status' => $sub->status, ...$this->progress($classRecord, $quarter, $request)]);
    }

    // POST …/character-rating/reopen
    public function reopen(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $quarter = $this->writableQuarter($request, $classRecord, $q);
        $this->ratings->reopen($quarter, $this->raterId($request, $classRecord));

        return response()->json(['ok' => true, 'status' => 'draft', ...$this->progress($classRecord, $quarter, $request)]);
    }

    // GET …/character-rating/pdf — the signing teacher's own sheet, inline (browser print works from there)
    public function pdf(Request $request, ClassRecord $classRecord, int $q): StreamedResponse
    {
        [$quarter, $raterId] = $this->printTarget($request, $classRecord, $q);
        $bytes = $this->pdf->pdf($classRecord, $quarter, $raterId);

        return new StreamedResponse(fn () => print($bytes), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->pdf->filename($classRecord, $quarter, 'pdf').'"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    // GET …/character-rating/export — same sheet as .xlsx
    public function export(Request $request, ClassRecord $classRecord, int $q): StreamedResponse
    {
        [$quarter, $raterId] = $this->printTarget($request, $classRecord, $q);
        $bytes = $this->pdf->xlsx($classRecord, $quarter, $raterId);

        return new StreamedResponse(fn () => print($bytes), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$this->pdf->filename($classRecord, $quarter, 'xlsx').'"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    /** Only a teacher on the record (or their delegate) prints a sheet — it is their own ratings. */
    private function printTarget(Request $request, ClassRecord $record, int $q): array
    {
        $raterId = $this->raterId($request, $record);
        abort_unless($raterId !== null, 403, 'Only a teacher on this class record can print their character rating sheet.');

        return [$this->quarter($record, $q), $raterId];
    }

    private function progress(ClassRecord $record, ClassRecordQuarter $quarter, Request $request): array
    {
        return ['board' => $this->ratings->board($record, $quarter)];
    }

    private function quarter(ClassRecord $record, int $q): ClassRecordQuarter
    {
        abort_unless(in_array($q, [1, 2, 3, 4], true), 422, 'Quarter must be 1-4.');
        $quarter = $this->ratings->quarterFor($record, $q);
        abort_unless($quarter, 404, 'This quarter has not been set up yet.');

        return $quarter;
    }

    private function writableQuarter(Request $request, ClassRecord $record, int $q): ClassRecordQuarter
    {
        abort_unless($this->raterId($request, $record) !== null, 403, 'Only a teacher on this class record can enter character ratings.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        abort_if($record->isArchived(), 403, 'This class record is archived.');

        return $this->quarter($record, $q);
    }

    /**
     * The rater column this user fills in on the record: their own, or — when they only cover the
     * record's teacher (Access Control → Delegations) — that teacher's. Null = not a rater.
     */
    private function raterId(Request $request, ClassRecord $record): ?int
    {
        $user = $request->user();
        $teacherIds = $record->allTeacherIds();

        if (in_array((int) $user->id, $teacherIds, true)) {
            return (int) $user->id;
        }

        $covered = array_values(array_intersect($user->coveredUserIds('class_records'), $teacherIds));

        return $covered[0] ?? null;
    }

    private function canView(Request $request, ClassRecord $record): bool
    {
        $user = $request->user();

        return $record->canView($user)
            || $this->monitorScope->canView($user, $record)
            || $this->advisoryScope->coordinatesSection($user, $record->school_year_id, $record->section_id, 'wat', gradeWideOnly: true);
    }
}
