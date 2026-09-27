<?php

namespace App\Services\Rewards;

use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;

class PraiseSurveyRosterService
{
    public function resolveSchoolYear(PraiseNomination $nomination): ?SchoolYear
    {
        if (! $nomination->period) {
            return null;
        }

        return SchoolYear::where('name', $nomination->period)->first();
    }

    /**
     * @return int[] distinct student IDs
     */
    public function suggestStudentRoster(User $teacher, SchoolYear $schoolYear): array
    {
        $assignments = LoadAssignment::where('user_id', $teacher->id)
            ->where('school_year_id', $schoolYear->id)
            ->where('assignment_type', 'teaching')
            ->whereNotNull('subject_id')
            ->with(['subject', 'section'])
            ->get();

        $studentIds = collect();

        foreach ($assignments as $assignment) {
            $subjectType = $assignment->subject?->subject_type;
            $sectionName = (string) ($assignment->section?->sectionname ?? '');
            $isCrossSection = in_array($subjectType, ['elective', 'science_core'], true)
                || str_starts_with($sectionName, 'ELEC-')
                || str_starts_with($sectionName, 'SCI-');

            if ($isCrossSection) {
                $subjectGrade = (int) ($assignment->subject?->grade_level ?? 0);
                $grades = $subjectType === 'elective' && $subjectGrade === 0 ? [11, 12] : [$subjectGrade];
                $grades = array_filter($grades, fn ($g) => $g > 0);

                if (empty($grades)) {
                    continue;
                }

                $ids = StudentEnrollment::active()
                    ->forSchoolYear($schoolYear->id)
                    ->whereIn('grade_level', $grades)
                    ->pluck('student_id');
            } elseif ($assignment->section_id) {
                $ids = StudentEnrollment::active()
                    ->forSchoolYear($schoolYear->id)
                    ->forSection($assignment->section_id)
                    ->pluck('student_id');
            } else {
                continue;
            }

            $studentIds = $studentIds->merge($ids);
        }

        return $studentIds->unique()->values()->all();
    }

    public function addRespondent(PraiseNomination $nomination, PraiseAwardCriterion $criterion, array $data, User $addedBy): PraiseSurveyRoster
    {
        return PraiseSurveyRoster::create([
            'nomination_id' => $nomination->id,
            'criterion_id' => $criterion->id,
            'respondent_type' => $data['respondent_type'],
            'student_id' => $data['student_id'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'rater_source' => $data['rater_source'] ?? null,
            'added_by' => $addedBy->id,
        ]);
    }

    public function removeRespondent(PraiseSurveyRoster $roster): void
    {
        $roster->delete();
    }
}
