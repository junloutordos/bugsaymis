<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\StanineLookup;
use App\Models\SCM\ScmSubjectGroupItem;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\ClassRecord\GradeComputationService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use App\Services\PersonNameFormatter;

class ScmGradeSource
{
    public function __construct(private GradeComputationService $grader)
    {
    }

    /**
     * Class records are found by the STUDENTS' membership, not only by the packet's section: electives and the
     * science core are pooled under other sections (~30% of Grade 11–12 grade rows). Where several records fit one
     * column for the same student, the shared record (PEHM has co-teachers) wins over legacy component records.
     *
     * @param  iterable<ScmSubjectGroupItem>  $items
     * @param  list<int>|null  $studentIds  roster ids; when null only the section's own class records are read
     * @return array<int, array<string, array{grade:?float, subject:string, compliance:bool, class_record_id:int}>>
     *         students.id => item label => entry. A label is absent when the student has no matching class record row.
     */
    public function forSection(int $sectionId, int $schoolYearId, int $quarter, iterable $items, ?array $studentIds = null): array
    {
        $items = collect($items);
        $records = ClassRecord::with(['gradingOption.categories', 'schoolYear', 'teacher'])->withCount('coTeachers')
            ->where('school_year_id', $schoolYearId)->whereNull('archived_at')
            ->where(function ($q) use ($sectionId, $studentIds) {
                $q->where('section_id', $sectionId);
                if ($studentIds) {
                    $q->orWhereIn('id', function ($sub) use ($studentIds) {
                        $sub->select('qq.class_record_id')->from('class_record_students as crs')
                            ->join('class_record_quarters as qq', 'qq.id', '=', 'crs.class_record_quarter_id')
                            ->whereIn('crs.student_id', $studentIds);
                    });
                }
            })
            ->orderByDesc('co_teachers_count')->orderBy('id')->get();

        $matched = [];
        foreach ($records as $record) {
            $this->records[$record->id] = $record;
            $item = $this->matchItem($items, $record->subject_id, (string) $record->subject_name);
            if ($item && $record->gradingOption) {
                $matched[] = [$record, $item];
            }
        }
        $this->preloadQuarters(array_map(fn ($m) => $m[0]->id, $matched), $quarter);

        $out = [];
        foreach ($matched as [$record, $item]) {
            $compliance = $record->gradingOption->grading_mode === 'compliance';
            foreach ($this->running($record, $quarter) as $studentId => $byQuarter) {
                // First matching record wins when several fit a multi-pattern slot (documented limitation).
                $out[$studentId][$item->label] ??= [
                    'grade' => $compliance ? null : ($byQuarter[$quarter] ?? null),
                    'subject' => (string) $record->subject_name,
                    'compliance' => $compliance,
                    'class_record_id' => $record->id,
                ];
            }
        }

        return $out;
    }

    /**
     * Who teaches each sheet column, from the class records the grades were read from (co-teachers included). A column
     * whose record has no teacher yields an entry with a null user, so it shows up as "no teacher assigned".
     *
     * @param  array<int, array<string, array{class_record_id:int}>>  $gradeMap  forSection() output
     * @return list<array{user_id:?int,subjects:list<string>}>
     */
    public function teachersFor(array $gradeMap, iterable $items): array
    {
        $labelsByRecord = [];
        foreach ($gradeMap as $byLabel) {
            foreach ($byLabel as $label => $entry) {
                $labelsByRecord[$entry['class_record_id']][$label] = true;
            }
        }
        $order = collect($items)->pluck('label')->values()->flip();
        $records = ClassRecord::with('coTeachers')->whereIn('id', array_keys($labelsByRecord))->get();

        $byUser = [];
        foreach ($records as $record) {
            $labels = array_keys($labelsByRecord[$record->id]);
            $teachers = $record->allTeacherIds() ?: [null];
            foreach ($teachers as $uid) {
                foreach ($labels as $label) {
                    $byUser[$uid ?? 0][$label] = true;
                }
            }
        }

        $out = [];
        foreach ($byUser as $uid => $labels) {
            $labels = array_keys($labels);
            usort($labels, fn ($a, $b) => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));
            $out[] = ['user_id' => $uid === 0 ? null : (int) $uid, 'subjects' => $labels];
        }
        // Unassigned columns last, so the people who can sign come first.
        usort($out, fn ($a, $b) => [$a['user_id'] === null, $a['subjects'][0] ?? ''] <=> [$b['user_id'] === null, $b['subjects'][0] ?? '']);

        return $out;
    }

    /**
     * Previous-quarter running grade and the current quarter's category breakdown, for the Low Grade Report and the
     * Academic Performance Form. `tentative` is the cumulative average before the final grade is truncated or
     * transmuted; `final` is the running grade the packet prints.
     *
     * `unit_head` is the subject teacher's Academic Unit Head from Faculty Loading → Academic Units (the resolver IPCR and
     * Leave use); `teacher_is_unit_head` is true when that teacher heads a unit, so the form needs another signer.
     *
     * @return array{previous:?float, tentative:?float, final:?float, teacher:?string, unit_head:?string, teacher_is_unit_head:bool, breakdown:list<array{label:string,score:string,weighted:float}>}
     */
    public function lowGradeDetails(int $classRecordId, int $studentId, int $quarter): array
    {
        $record = $this->record($classRecordId);
        $running = $this->running($record, $quarter)[$studentId] ?? [];
        $previous = $quarter > 1 ? ($running[$quarter - 1] ?? null) : null;

        $breakdown = [];
        $qModel = $this->quarterModel($record, $quarter);
        $row = $qModel?->students->firstWhere('student_id', $studentId);
        $option = $qModel ? $this->quarterOption($record, $qModel) : null;
        if ($qModel && $row && $option) {
            $scores = $row->scores->mapWithKeys(fn ($s) => [$s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null]);
            foreach ($option->leafCategories() as $category) {
                $assessments = $qModel->assessments->where('grading_category_id', $category->id)->where('is_graded', true);
                if ($assessments->isEmpty()) {
                    continue;
                }
                $total = (float) $assessments->sum(fn ($a) => (float) ($scores[$a->id] ?? 0));
                $max = (float) $assessments->sum(fn ($a) => (float) $a->max_score);
                $weight = (float) $category->weight;
                $breakdown[] = [
                    'label' => sprintf('%s (%s%%)', $category->name, $this->num($weight * 100)),
                    'score' => $this->num($total).'/'.$this->num($max),
                    'weighted' => $max > 0 ? round($total / $max * $weight, 4) : 0.0,
                ];
            }
        }

        $unit = $this->unitHeadOf($record->teacher);

        return [
            'previous' => $previous,
            'tentative' => $qModel ? $this->tentativeGrade($record, $qModel, $row, $running, $quarter) : null,
            'final' => $running[$quarter] ?? null,
            'teacher' => $record->teacher ? app(PersonNameFormatter::class)->formal($record->teacher) : null,
            'teachers' => $this->teachersOf($record),
            'unit_head' => $unit['name'],
            'teacher_is_unit_head' => $unit['is_head'],
            'breakdown' => $breakdown,
        ];
    }

    /**
     * Everyone who teaches the record (co-teachers included) as id + formal name: the same people the Summary of Grading
     * Sheet asks to sign, so a signature given there prints on the Report on Low Grade.
     *
     * @return list<array{id:int,name:string}>
     */
    public function teachersOf(ClassRecord $record): array
    {
        $ids = $record->allTeacherIds();
        $users = User::whereIn('id', $ids)->get()->keyBy('id');
        $names = app(PersonNameFormatter::class);

        return array_values(array_map(fn ($id) => ['id' => (int) $id, 'name' => $users->get($id) ? $names->formal($users->get($id)) : ''], array_filter($ids, fn ($id) => $users->has($id))));
    }

    /** @var array<int, array{name:?string, is_head:bool}> */
    private array $unitHeads = [];

    /** @return array{name:?string, is_head:bool} */
    private function unitHeadOf(?User $teacher): array
    {
        if (! $teacher) {
            return ['name' => null, 'is_head' => false];
        }

        return $this->unitHeads[$teacher->id] ??= $this->resolveUnitHead($teacher);
    }

    /** @return array{name:?string, is_head:bool} */
    private function resolveUnitHead(User $teacher): array
    {
        $head = app(IPCRWorkflowService::class)->academicUnitHeadFor($teacher);
        $syId = SchoolYear::where('is_current', true)->value('id');
        $heads = ($head && (int) $head->id === (int) $teacher->id)
            || ($syId && AcademicUnit::active()->where('school_year_id', $syId)->where('head_user_id', $teacher->id)->exists());

        return ['name' => $head ? app(PersonNameFormatter::class)->formal($head) : null, 'is_head' => (bool) $heads];
    }

    /** This quarter's grade blended with the previous one, before the truncation/transmutation that makes it final. */
    private function tentativeGrade(ClassRecord $record, ClassRecordQuarter $quarter, $studentRow, array $running, int $q): ?float
    {
        if (! $studentRow || ! $studentRow->is_active) {
            return null;
        }
        $ge = $this->quarterGE($record, $quarter, $studentRow, $this->stanine());
        if ($ge === null) {
            return null;
        }
        $prev = $q > 1 ? ($running[$q - 1] ?? null) : null;

        if ($record->gradingScheme() === GradeComputationService::SCHEME_V2) {
            return $q === 1 ? $ge : $this->grader->computeCumulativeGrade($ge, $prev, $q)['average'];
        }

        return ($q === 1 || $prev === null) ? $ge : ($ge * 2 / 3) + ($prev / 3);
    }

    /** @return array<int, array<int, ?float>> students.id => quarter => running grade, as the packet computes it */
    public function runningGrades(ClassRecord $record, int $upTo): array
    {
        return $this->running($record, $upTo);
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** A slot built from the Subjects module claims its class records by subject id; name patterns are the fallback. */
    private function matchItem($items, ?int $subjectId, string $subjectName): ?ScmSubjectGroupItem
    {
        if ($subjectId !== null) {
            $byId = $items->first(fn (ScmSubjectGroupItem $item) => in_array($subjectId, array_map('intval', $item->subject_ids ?? []), true));
            if ($byId) {
                return $byId;
            }
        }

        $haystack = mb_strtolower($subjectName);

        return $items->first(function (ScmSubjectGroupItem $item) use ($haystack) {
            foreach ($item->patternList() as $pattern) {
                if ($pattern !== '' && str_contains($haystack, mb_strtolower($pattern))) {
                    return true;
                }
            }

            return false;
        });
    }

    // One collector run asks about many students of the same class record: load each record, quarter and the
    // stanine table once per instance instead of once per student.
    private ?array $stanine = null;

    /** @var array<int, ClassRecord> */
    private array $records = [];

    private array $running = [];

    private array $quarterModels = [];

    private function stanine(): array
    {
        return $this->stanine ??= StanineLookup::orderByDesc('percentage')->get()->toArray();
    }

    private function record(int $id): ClassRecord
    {
        return $this->records[$id] ??= ClassRecord::with(['gradingOption.categories', 'schoolYear', 'teacher'])->findOrFail($id);
    }

    private function running(ClassRecord $record, int $upTo): array
    {
        return $this->running["{$record->id}:{$upTo}"] ??= $this->runningByQuarter($record, $upTo);
    }

    /**
     * Load quarters 1..$upTo of every given record in one query (with their assessments and student scores) and
     * seed the per-quarter cache, so the running-grade loop never goes back to the database once per record.
     *
     * @param  list<int>  $recordIds
     */
    private function preloadQuarters(array $recordIds, int $upTo): void
    {
        if ($recordIds === []) {
            return;
        }

        $found = ClassRecordQuarter::whereIn('class_record_id', $recordIds)->where('quarter', '<=', $upTo)
            ->with(['assessments', 'students.scores'])->orderBy('id')->get();

        foreach ($recordIds as $id) {
            for ($q = 1; $q <= $upTo; $q++) {
                $this->quarterModels["{$id}:{$q}"] = $found->first(fn ($m) => (int) $m->class_record_id === (int) $id && (int) $m->quarter === $q);
            }
        }
    }

    private function quarterModel(ClassRecord $record, int $quarter): ?ClassRecordQuarter
    {
        $key = "{$record->id}:{$quarter}";
        if (! array_key_exists($key, $this->quarterModels)) {
            $this->quarterModels[$key] = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
                ->with(['assessments', 'students.scores'])->first();
        }

        return $this->quarterModels[$key];
    }

    /** @return array<int, array<int, ?float>> students.id => quarter => running grade (null = no scores entered) */
    private function runningByQuarter(ClassRecord $record, int $upTo): array
    {
        $result = [];
        for ($q = 1; $q <= $upTo; $q++) {
            $quarter = $this->quarterModel($record, $q);
            if (! $quarter) {
                continue;
            }
            foreach ($quarter->students as $row) {
                if (! $row->is_active) {
                    continue;
                }
                $ge = $this->quarterGE($record, $quarter, $row, $this->stanine());
                $prev = $result[$row->student_id][$q - 1] ?? null;
                $result[$row->student_id][$q] = match (true) {
                    $ge === null => null,
                    $record->gradingScheme() === GradeComputationService::SCHEME_V2
                        => $this->grader->computeCumulativeGrade($ge, $prev, $q)['finalGrade'],   // CIM 4.6 Rev 2 cumulative + transmuted
                    $q === 1 || $prev === null => $this->grader->truncateGrade($ge),
                    default => $this->grader->truncateGrade(($ge * 2 / 3) + ($prev / 3)),   // same STA-9 truncation as the class record
                };
            }
        }

        return $result;
    }

    private array $options = [];

    private function quarterOption(ClassRecord $record, ClassRecordQuarter $quarter): ?GradingOption
    {
        $id = $quarter->grading_option_id ?? $record->grading_option_id;
        if (! $id) {
            return null;
        }

        // forSection() already loaded the record's own option with its categories; only a quarter override needs a fetch.
        if ($record->relationLoaded('gradingOption') && $record->gradingOption?->id === (int) $id) {
            return $record->gradingOption;
        }

        return $this->options[$id] ??= GradingOption::with('categories')->find($id);
    }

    private function quarterGE(ClassRecord $record, ClassRecordQuarter $quarter, $studentRow, array $stanine): ?float
    {
        if ($studentRow->scores->whereNotNull('score')->isEmpty()) {
            return null;                                                  // nothing entered: INC, never a failing 5.0
        }

        // Same inputs as the class record page: this quarter's own grading option (it can override the record's
        // default), its leaf categories, and graded assessments only.
        $option = $this->quarterOption($record, $quarter);
        if (! $option) {
            return null;
        }
        $categories = $option->leafCategories()->map(fn ($cat) => [
            'id' => $cat->id, 'code' => $cat->code, 'weight' => (float) $cat->weight,
            'assessments' => $quarter->assessments->where('grading_category_id', $cat->id)->where('is_graded', true)
                ->sortBy(fn ($a) => $a->chronologicalSortKey())
                ->map(fn ($a) => ['id' => $a->id, 'maxScore' => (float) $a->max_score])->values()->toArray(),
        ])->toArray();

        $result = $this->grader->computeFullClassRecord([
            'quarter' => 1,                                               // standalone quarter: rolling is applied by the caller
            'gradingOption' => ['categories' => $categories],
            'students' => [[
                'id' => $studentRow->id,
                'scores' => $studentRow->scores->mapWithKeys(fn ($s) => [
                    $s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null,
                ])->toArray(),
            ]],
            'stanineLookup' => $stanine,
            'gradingScheme' => $record->gradingScheme(),
            'previousQuarterGrades' => [],
        ]);

        $ge = $result['students'][0]['gradeEquivalent'] ?? null;   // raw GE; STA-9 truncation is applied to the running grade in running()

        return $ge === null ? null : (float) $ge;
    }
}
