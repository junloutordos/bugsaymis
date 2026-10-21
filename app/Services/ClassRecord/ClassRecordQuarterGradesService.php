<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\StanineLookup;

/**
 * Per-student grades for one class-record quarter, as served by the quarter `grades` endpoint and
 * the CSV export. Callers authorize; this only computes.
 */
class ClassRecordQuarterGradesService
{
    public function __construct(private readonly GradeComputationService $grader) {}

    /**
     * @return array{students: array<int,array<string,mixed>>, gradingMode?: string, gradingScheme?: string}
     */
    public function compute(ClassRecord $classRecord, int $q, ?array $previousByMaster = null): array
    {
        $quarter = ClassRecordQuarter::where('class_record_id', $classRecord->id)
            ->where('quarter', $q)
            ->with(['assessments.gradingCategory', 'students.scores'])
            ->first();

        if (! $quarter) {
            return ['students' => []];
        }

        // Resolve the grading option in force for THIS quarter (per-quarter
        // override, else the record default), then compute over its leaves.
        $optionId = ($quarter->grading_option_id ?? $classRecord->grading_option_id);
        $gradingOption = GradingOption::with('categories')->find($optionId);
        $leaves = $gradingOption ? $gradingOption->leafCategories() : collect();

        // Build categories structure for computation service (leaves only)
        $categories = $leaves->map(function ($cat) use ($quarter) {
            $assessments = $quarter->assessments
                ->where('grading_category_id', $cat->id)
                ->where('is_graded', true)
                ->sortBy(fn ($assessment) => $assessment->chronologicalSortKey())
                ->map(fn ($a) => ['id' => $a->id, 'maxScore' => (float) $a->max_score])
                ->values()
                ->toArray();

            return [
                'id' => $cat->id,
                'code' => $cat->code,
                'weight' => (float) $cat->weight,
                'assessments' => $assessments,
            ];
        })->toArray();

        // Build student scores (sparse map)
        $students = $quarter->students->map(function ($student) {
            $scores = $student->scores->mapWithKeys(fn ($s) => [
                $s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null,
            ])->toArray();

            return ['id' => $student->id, 'scores' => $scores];
        })->toArray();

        $studentMap = $quarter->students->keyBy('id');

        // Compliance-mode subjects (e.g. Values Education) have no numeric
        // GE/adjectival or running-grade carry-forward at all — each quarter
        // stands alone as a completion percentage + a pass/fail remark using
        // the option's own configurable threshold/rule/labels.
        if ($gradingOption?->isComplianceMode()) {
            $result = $this->grader->computeFullComplianceClassRecord([
                'gradingOption' => ['categories' => $categories],
                'students' => $students,
                'passThreshold' => $gradingOption->compliance_pass_threshold ?? 0.75,
                'passLabel' => $gradingOption->compliance_pass_label ?? 'Completed',
                'failLabel' => $gradingOption->compliance_fail_label ?? 'Not Completed',
            ]);

            $result['students'] = array_map(fn ($s) => $this->withStudentIdentity($s, $studentMap), $result['students']);

            return array_merge($result, ['gradingMode' => 'compliance']);
        }

        // Load previous quarter running grades (Q2-Q4)
        $previousGrades = [];
        if ($q > 1) {
            $prevQuarter = ClassRecordQuarter::where('class_record_id', $classRecord->id)
                ->where('quarter', $q - 1)
                ->with('students')
                ->first();

            if ($prevQuarter) {
                // We don't store computed grades — re-compute previous quarter to get running grade,
                // unless the caller already holds it ($previousByMaster, as in computeAll()).
                $previousByMasterStudent = $previousByMaster ?? $this->previousRunningGrades($classRecord, $q - 1);
                $previousGrades = $quarter->students
                    ->filter(fn ($student) => $student->student_id !== null)
                    ->mapWithKeys(fn ($student) => [
                        $student->id => $previousByMasterStudent[$student->student_id] ?? null,
                    ])
                    ->filter(fn ($grade) => $grade !== null)
                    ->all();
            }
        }

        // Load stanine lookup
        $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();

        $result = $this->grader->computeFullClassRecord([
            'quarter' => $q,
            'gradingOption' => ['categories' => $categories],
            'students' => $students,
            'stanineLookup' => $stanine,
            'gradingScheme' => $classRecord->gradingScheme(),
            'previousQuarterGrades' => $previousGrades,
        ]);

        // Attach student names to results
        $result['students'] = array_map(fn ($s) => $this->withStudentIdentity($s, $studentMap), $result['students']);

        return array_merge($result, ['gradingMode' => 'numeric']);
    }

    /**
     * Grades for all four quarters, each computed once and chained forward.
     *
     * @return array<int, array> [quarter => compute() result]
     */
    public function computeAll(ClassRecord $classRecord): array
    {
        $results = [];
        $previous = null;

        for ($q = 1; $q <= 4; $q++) {
            $results[$q] = $this->compute($classRecord, $q, $previous);

            $previous = [];
            foreach ($results[$q]['students'] ?? [] as $s) {
                if (! empty($s['masterStudentId'])) {
                    $previous[$s['masterStudentId']] = $s['runningGrade'] ?? null;
                }
            }
        }

        return $results;
    }

    /**
     * Recursively get the running grades from a previous quarter.
     * Returns [ students.id => runningGrade (float) ].
     */
    private function previousRunningGrades(ClassRecord $classRecord, int $q): array
    {
        // This is intentionally recursive for Q3/Q4 but depth is always ≤ 3
        $data = $this->compute($classRecord, $q);

        $result = [];
        foreach ($data['students'] ?? [] as $s) {
            if (! empty($s['masterStudentId'])) {
                $result[$s['masterStudentId']] = $s['runningGrade'] ?? null;
            }
        }

        return $result;
    }

    private function withStudentIdentity(array $row, $studentMap): array
    {
        $model = $studentMap->get($row['studentId']);

        return array_merge($row, [
            'familyName' => $model?->family_name,
            'givenName' => $model?->given_name,
            'middleInitial' => $model?->middle_initial,
            'sex' => $model?->sex,
            'sequenceNumber' => $model?->sequence_number,
            'masterStudentId' => $model?->student_id,
        ]);
    }
}
