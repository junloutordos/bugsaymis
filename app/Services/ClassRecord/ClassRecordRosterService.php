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

    /**
     * Active roster rows sitting in a regular (single-section) class record whose
     * section is no longer the student's enrolled section. Elective / science-core
     * records span sections, so they never count as stale.
     */
    public function staleRowsQuery(int $schoolYearId, ?int $studentId = null): Builder
    {
        return DB::table('class_record_students as crs')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->join('sections as sec', 'sec.id', '=', 'cr.section_id')
            ->leftJoin('subjects as sub', 'sub.id', '=', 'cr.subject_id')
            ->join('student_enrollments as se', function ($join) {
                $join->on('se.student_id', '=', 'crs.student_id')
                    ->on('se.school_year_id', '=', 'cr.school_year_id')
                    ->where('se.status', 'enrolled');
            })
            ->where('cr.school_year_id', $schoolYearId)
            ->where('crs.is_active', true)
            ->whereNotNull('se.section_id')
            ->whereColumn('se.section_id', '<>', 'cr.section_id')
            ->where('sec.sectionname', 'not like', 'ELEC-%')
            ->where('sec.sectionname', 'not like', 'SCI-%')
            ->where(fn ($q) => $q->whereNull('sub.subject_type')->orWhereNotIn('sub.subject_type', ['elective', 'science_core']))
            ->when($studentId, fn ($q) => $q->where('crs.student_id', $studentId));
    }

    /**
     * A section transfer must also move the student out of the old section's class
     * records: deactivate their rows there (scores stay) so they stop appearing on
     * the roster and in exports. Locked quarters are left alone — those are signed.
     */
    public function syncSectionChange(int $studentId, int $schoolYearId): int
    {
        $ids = $this->staleRowsQuery($schoolYearId, $studentId)
            ->where('crq.is_locked', false)
            ->pluck('crs.id');

        if ($ids->isEmpty()) {
            return 0;
        }

        $quarterIds = DB::table('class_record_students')->whereIn('id', $ids)->pluck('class_record_quarter_id')->unique();
        $count = DB::table('class_record_students')->whereIn('id', $ids)->update(['is_active' => false]);
        $quarterIds->each(fn ($quarterId) => $this->resequence((int) $quarterId));

        return $count;
    }

    /**
     * Renumber a quarter's active roster alphabetically (family name, given name,
     * middle initial). The server owns the order so every add/move path — late
     * additions, sibling transfers, score moves, seeding — ends up sorted.
     * Returns the number of rows whose sequence_number changed.
     */
    public function resequence(int $quarterId): int
    {
        $rows = DB::table('class_record_students')
            ->where('class_record_quarter_id', $quarterId)
            ->where('is_active', true)
            ->orderBy('family_name')
            ->orderBy('given_name')
            ->orderBy('middle_initial')
            ->orderBy('id')
            ->get(['id', 'sequence_number']);

        $changed = 0;
        foreach ($rows as $i => $row) {
            if ((int) $row->sequence_number !== $i + 1) {
                DB::table('class_record_students')->where('id', $row->id)->update(['sequence_number' => $i + 1]);
                $changed++;
            }
        }

        return $changed;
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
