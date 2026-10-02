<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\StanineLookup;
use App\Models\SCM\ScmSubjectGroupItem;
use App\Services\ClassRecord\GradeComputationService;

class ScmGradeSource
{
    public function __construct(private GradeComputationService $grader)
    {
    }

    /**
     * @param  iterable<ScmSubjectGroupItem>  $items
     * @return array<int, array<string, array{grade:?float, subject:string, compliance:bool, class_record_id:int}>>
     *         students.id => item label => entry. A label is absent when the student has no matching class record row.
     */
    public function forSection(int $sectionId, int $schoolYearId, int $quarter, iterable $items): array
    {
        $items = collect($items);
        $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();
        $records = ClassRecord::with('gradingOption.categories')
            ->where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
            ->whereNull('archived_at')->orderBy('id')->get();

        $out = [];
        foreach ($records as $record) {
            $item = $this->matchItem($items, (string) $record->subject_name);
            if (! $item || ! $record->gradingOption) {
                continue;
            }
            $compliance = $record->gradingOption->grading_mode === 'compliance';
            foreach ($this->runningByQuarter($record, $quarter, $stanine) as $studentId => $byQuarter) {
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
     * Previous-quarter running grade and the current quarter's category breakdown, for the Low Grade Report.
     *
     * @return array{previous:?float, breakdown:list<array{label:string,score:string,weighted:float}>}
     */
    public function lowGradeDetails(int $classRecordId, int $studentId, int $quarter): array
    {
        $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();
        $record = ClassRecord::with('gradingOption.categories')->findOrFail($classRecordId);
        $running = $this->runningByQuarter($record, $quarter, $stanine, $studentId)[$studentId] ?? [];
        $previous = $quarter > 1 ? ($running[$quarter - 1] ?? null) : null;

        $breakdown = [];
        $qModel = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->with(['assessments', 'students.scores'])->first();
        $row = $qModel?->students->firstWhere('student_id', $studentId);
        if ($qModel && $row && $record->gradingOption) {
            $scores = $row->scores->mapWithKeys(fn ($s) => [$s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null]);
            foreach ($record->gradingOption->categories as $category) {
                $assessments = $qModel->assessments->where('grading_category_id', $category->id);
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

        return ['previous' => $previous, 'breakdown' => $breakdown];
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private function matchItem($items, string $subjectName): ?ScmSubjectGroupItem
    {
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

    /** @return array<int, array<int, ?float>> students.id => quarter => running grade (null = no scores entered) */
    private function runningByQuarter(ClassRecord $record, int $upTo, array $stanine, ?int $onlyStudentId = null): array
    {
        $result = [];
        for ($q = 1; $q <= $upTo; $q++) {
            $quarter = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $q)
                ->with(['assessments', 'students.scores'])->first();
            if (! $quarter) {
                continue;
            }
            foreach ($quarter->students as $row) {
                if (! $row->is_active || ($onlyStudentId !== null && (int) $row->student_id !== $onlyStudentId)) {
                    continue;
                }
                $ge = $this->quarterGE($record, $quarter, $row, $stanine);
                $prev = $result[$row->student_id][$q - 1] ?? null;
                $result[$row->student_id][$q] = match (true) {
                    $ge === null => null,
                    $q === 1 || $prev === null => $ge,
                    default => floor((($ge * 2 / 3) + ($prev / 3)) * 1000) / 1000,   // same floor3 as the report card
                };
            }
        }

        return $result;
    }

    private function quarterGE(ClassRecord $record, ClassRecordQuarter $quarter, $studentRow, array $stanine): ?float
    {
        if ($studentRow->scores->whereNotNull('score')->isEmpty()) {
            return null;                                                  // nothing entered: INC, never a failing 5.0
        }

        $categories = $record->gradingOption->categories->map(fn ($cat) => [
            'id' => $cat->id, 'code' => $cat->code, 'weight' => (float) $cat->weight,
            'assessments' => $quarter->assessments->where('grading_category_id', $cat->id)->sortBy('sort_order')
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
            'previousQuarterGrades' => [],
        ]);

        $ge = $result['students'][0]['runningGrade'] ?? null;

        return $ge === null ? null : (float) $ge;
    }
}
