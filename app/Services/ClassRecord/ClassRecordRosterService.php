<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ClassRecordRosterService
{
    /** Grades an elective's roster may span when the teacher enables cross-grade. */
    public const CROSS_GRADE_LEVELS = [10, 11, 12];

    public function isCrossSection(ClassRecord $classRecord): bool
    {
        $classRecord->loadMissing(['subject', 'section']);

        return in_array($classRecord->subject?->subject_type, ['elective', 'science_core'], true)
            || str_starts_with((string) ($classRecord->section?->sectionname ?? ''), 'ELEC-')
            || str_starts_with((string) ($classRecord->section?->sectionname ?? ''), 'SCI-');
    }

    /**
     * The synthetic "ELEC-<code>" section an elective's class record and
     * load assignment belong to. Without it the WAT can't pool the record.
     */
    public function electiveSectionId(Subject $subject, int $schoolYearId): ?int
    {
        if ($subject->subject_type !== 'elective' || ! $subject->code) {
            return null;
        }

        $id = Section::where('sectionname', 'ELEC-'.$subject->code)
            ->where(fn ($q) => $q->where('school_year_id', $schoolYearId)->orWhere('syid', $schoolYearId))
            ->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * @return int[]
     */
    public function gradeLevels(ClassRecord $classRecord): array
    {
        $classRecord->loadMissing(['subject', 'section']);

        $subjectType = $classRecord->subject?->subject_type;
        $subjectGrade = (int) ($classRecord->subject?->grade_level ?? 0);
        $sectionGrade = (int) ($classRecord->section?->levelid ?? 0);

        if ($subjectType === 'science_core') {
            $grade = in_array($subjectGrade, [11, 12], true) ? $subjectGrade : $sectionGrade;

            return in_array($grade, [11, 12], true) ? [$grade] : [];
        }

        if ($subjectType === 'elective') {
            if ($classRecord->allow_cross_grade) {
                return self::CROSS_GRADE_LEVELS;
            }

            return $subjectGrade === 0 ? [11, 12] : [$subjectGrade];
        }

        if ($this->isCrossSection($classRecord)) {
            return $sectionGrade > 0 ? [$sectionGrade] : [];
        }

        return [];
    }

    /**
     * Deactivates every currently-active class_record_students row for a
     * student across all their class records in the given school year —
     * used when a student withdraws mid-year. Past scores/attendance stay
     * intact (no delete, ever); a teacher's gradebook just stops showing
     * them as an active roster member going forward.
     */
    public function deactivateForStudent(int $studentId, int $schoolYearId): int
    {
        return DB::table('class_record_students as crs')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('crs.student_id', $studentId)
            ->where('crs.is_active', true)
            ->where('cr.school_year_id', $schoolYearId)
            ->update(['crs.is_active' => false]);
    }

    public function candidatesQuery(ClassRecord $classRecord): Builder
    {
        $query = DB::table('student_enrollments as se')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->leftJoin('sections as hs', 'hs.id', '=', 'se.section_id')
            ->where('se.school_year_id', $classRecord->school_year_id)
            ->where('se.status', 'enrolled');

        if ($this->isCrossSection($classRecord)) {
            $grades = $this->gradeLevels($classRecord);
            abort_if(empty($grades), 422, 'The cross-section subject does not have a valid grade-level scope.');
            $query->whereIn('se.grade_level', $grades);
        } else {
            abort_unless($classRecord->section_id, 422, 'This regular class record is not linked to a section.');
            $query->where('se.section_id', $classRecord->section_id);
        }

        return $query;
    }

    public function candidates(ClassRecord $classRecord, ?string $search = null, int $limit = 30): Collection
    {
        return $this->candidatesQuery($classRecord)
            ->when(trim((string) $search) !== '', function (Builder $query) use ($search) {
                $term = '%'.trim((string) $search).'%';
                $query->where(function (Builder $studentQuery) use ($term) {
                    $studentQuery
                        ->where('s.lastname', 'like', $term)
                        ->orWhere('s.firstname', 'like', $term)
                        ->orWhere('s.lrn', 'like', $term)
                        ->orWhere('s.pisaysystemID', 'like', $term)
                        ->orWhereRaw("CONCAT_WS(' ', s.firstname, s.middlename, s.lastname) LIKE ?", [$term])
                        ->orWhereRaw("CONCAT_WS(', ', s.lastname, s.firstname) LIKE ?", [$term]);
                });
            })
            ->orderBy('s.lastname')
            ->orderBy('s.firstname')
            ->limit($limit)
            ->get([
                's.id as student_id',
                's.lastname',
                's.firstname',
                's.middlename',
                's.sex',
                's.lrn',
                's.pisaysystemID as pisay_system_id',
                'se.grade_level',
                'se.section_id as homeroom_section_id',
                'hs.sectionname as homeroom_section',
            ]);
    }

    /**
     * @param  int[]  $studentIds
     * @return int[]
     */
    public function eligibleStudentIds(ClassRecord $classRecord, array $studentIds): array
    {
        if (empty($studentIds)) {
            return [];
        }

        return $this->candidatesQuery($classRecord)
            ->whereIn('s.id', $studentIds)
            ->pluck('s.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
