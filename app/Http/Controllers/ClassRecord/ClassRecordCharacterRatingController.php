<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Services\ClassRecord\CharacterRatingService;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\SCM\Documents\BehaviorDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
    ) {}

    // GET /class-records/{cr}/quarters/{q}/character-rating
    public function index(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canView($request, $classRecord), 403);
        $quarter = $this->quarter($classRecord, $q);
        $isRater = $this->isRater($request, $classRecord);
        $students = $this->ratings->students($quarter);
        $submission = $isRater ? $this->ratings->submission($quarter, (int) $user->id) : null;

        return response()->json([
            'traits' => BehaviorDocuments::TRAITS,
            'students' => $students->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->full_name, 'sex' => $s->sex,
            ])->values(),
            'mine' => $isRater ? (object) $this->ratings->mine($quarter, (int) $user->id) : (object) [],
            'is_rater' => $isRater,
            'status' => $submission?->status ?? ($isRater ? 'draft' : null),
            'completed_at' => $submission?->completed_at?->toIso8601String(),
            'locked' => (bool) $quarter->is_locked || ! $classRecord->isCurrentSchoolYear(),
            'board' => $this->ratings->board($classRecord, $quarter),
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

        $row = $this->ratings->save($quarter, (int) $request->user()->id, (int) $data['class_record_student_id'], $data['ratings']);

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

        $n = $this->ratings->fill($quarter, (int) $request->user()->id, $data['rating'], $request->boolean('only_blank', true), $data['student_ids'] ?? null);

        return response()->json(['ok' => true, 'count' => $n, 'mine' => (object) $this->ratings->mine($quarter, (int) $request->user()->id), ...$this->progress($classRecord, $quarter, $request)]);
    }

    // POST …/character-rating/complete
    public function complete(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $quarter = $this->writableQuarter($request, $classRecord, $q);
        $sub = $this->ratings->complete($quarter, (int) $request->user()->id);

        return response()->json(['ok' => true, 'status' => $sub->status, ...$this->progress($classRecord, $quarter, $request)]);
    }

    // POST …/character-rating/reopen
    public function reopen(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $quarter = $this->writableQuarter($request, $classRecord, $q);
        $this->ratings->reopen($quarter, (int) $request->user()->id);

        return response()->json(['ok' => true, 'status' => 'draft', ...$this->progress($classRecord, $quarter, $request)]);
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
        abort_unless($this->isRater($request, $record), 403, 'Only a teacher on this class record can enter character ratings.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        abort_if($record->isArchived(), 403, 'This class record is archived.');

        return $this->quarter($record, $q);
    }

    private function isRater(Request $request, ClassRecord $record): bool
    {
        return in_array((int) $request->user()->id, $record->allTeacherIds(), true);
    }

    private function canView(Request $request, ClassRecord $record): bool
    {
        $user = $request->user();

        return $record->canView($user)
            || $this->monitorScope->canView($user, $record)
            || $this->advisoryScope->coordinatesSection($user, $record->school_year_id, $record->section_id);
    }
}
