<?php

namespace App\Services\SCM;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentAnnualGrade;
use App\Models\Registrar\StudentEnrollment;
use App\Models\SCM\ScmPacket;
use Illuminate\Support\Collection;

/**
 * What a student (or their parent) may see: grades from SCM packets that are locked AND released,
 * read from the frozen snapshot so the numbers are exactly what the committee approved.
 * Years that never had SCM packets (before the module) fall back to Registrar-locked annual grades.
 */
class ScmReleasedGradesService
{
    /** SCM grading V2: Q4 carries the school-year grade, so it is the final grade. */
    private const V2_FIRST_SCHOOL_YEAR = 2026;

    /** The JSON the AtlasGo student and parent endpoints return (field names kept from the pre-release API). */
    public function payload(int $studentId, ?int $schoolYearId, ?object $student): array
    {
        $result = $this->forStudent($studentId, $schoolYearId);

        return [
            'student' => $student ? ['id' => $student->id, 'name' => trim("{$student->lastname}, {$student->firstname}")] : null,
            'school_year' => $result['school_year'],
            'school_year_id' => $result['school_year_id'],
            'school_years' => $this->schoolYearsFor($studentId),
            'released_quarters' => $result['released_quarters'],
            'quarter_gwa' => (object) $result['quarter_gwa'],
            'grades' => $result['grades'],
        ];
    }

    /** @return list<array{id:int,name:string,is_current:bool}> school years the student was enrolled in, newest first */
    public function schoolYearsFor(int $studentId): array
    {
        $ids = StudentEnrollment::where('student_id', $studentId)->pluck('school_year_id')->unique();

        return SchoolYear::whereIn('id', $ids)->orderByDesc('start_date')->get(['id', 'name', 'is_current'])
            ->map(fn ($sy) => ['id' => $sy->id, 'name' => $sy->name, 'is_current' => (bool) $sy->is_current])->all();
    }

    /**
     * @return array{school_year:?string,school_year_id:?int,source:string,released_quarters:list<int>,quarter_gwa:array<int,?float>,grades:list<array>}
     */
    public function forStudent(int $studentId, ?int $schoolYearId = null): array
    {
        $schoolYear = $schoolYearId
            ? SchoolYear::find($schoolYearId)
            : SchoolYear::where('is_current', true)->first();

        $empty = [
            'school_year' => $schoolYear?->name, 'school_year_id' => $schoolYear?->id, 'source' => 'none',
            'released_quarters' => [], 'quarter_gwa' => [], 'grades' => [],
        ];
        if (! $schoolYear) {
            return $empty;
        }

        $sectionIds = StudentEnrollment::where('student_id', $studentId)->where('school_year_id', $schoolYear->id)
            ->pluck('section_id')->filter()->unique()->values();

        $packets = ScmPacket::where('school_year_id', $schoolYear->id)->whereIn('section_id', $sectionIds)->get();

        if ($packets->isEmpty()) {
            return $this->registrarFallback($studentId, $schoolYear, $empty);
        }

        $released = $packets->filter(fn (ScmPacket $p) => $p->status === 'locked' && $p->isReleased() && is_array($p->snapshot))
            ->sortBy('quarter');

        $byLabel = [];
        $order = [];
        $gwa = [];
        $quarters = [];

        foreach ($released as $packet) {
            $row = $this->studentRow($packet->snapshot, $studentId);
            if ($row === null) {
                continue;       // the student is not on this packet's roster (e.g. transferred sections)
            }
            $q = (int) $packet->quarter;
            $quarters[$q] = true;
            $gwa[$q] = $row['gwa'];
            foreach ($row['cells'] as $label => $cell) {
                if (! in_array($label, $order, true)) {
                    $order[] = $label;
                }
                $byLabel[$label][$q] = $cell;
            }
        }

        $v2 = (int) substr((string) $schoolYear->name, 0, 4) >= self::V2_FIRST_SCHOOL_YEAR;
        $grades = [];
        foreach ($order as $label) {
            $cells = $byLabel[$label];
            $compliance = (bool) collect($cells)->contains(fn ($c) => $c['compliance']);
            $q = fn (int $n) => $cells[$n]['grade'] ?? null;
            $final = ($v2 && isset($cells[4]) && ! $compliance) ? $q(4) : null;

            $grades[] = [
                'subject_name' => $label,
                'q1' => $q(1), 'q2' => $q(2), 'q3' => $q(3), 'q4' => $q(4),
                'final' => $final,
                'remarks' => $final === null ? null : ($final <= 3.0 ? 'Passed' : 'Failed'),
                'adjectival' => $final === null ? '' : (new StudentAnnualGrade(['final_ge' => $final]))->adjectivalLabel(),
                'is_passed' => $final !== null && $final <= 3.0,
                'compliance' => $compliance,
            ];
        }

        return [
            'school_year' => $schoolYear->name, 'school_year_id' => $schoolYear->id, 'source' => 'scm',
            'released_quarters' => array_keys($quarters), 'quarter_gwa' => $gwa, 'grades' => $grades,
        ];
    }

    /** @return ?array{cells:array<string,array{grade:?float,compliance:bool}>,gwa:?float} */
    private function studentRow(array $snapshot, int $studentId): ?array
    {
        $sheet = $snapshot['documents']['grading_sheet'] ?? null;
        if (! $sheet) {
            return null;
        }

        $rows = collect(array_merge($sheet['males'] ?? [], $sheet['females'] ?? []));
        $match = $rows->first(fn ($r) => isset($r['id']) && (int) $r['id'] === $studentId);

        if ($match === null) {
            // Snapshots frozen before grading-sheet rows carried ids: match through the roster by (unique) name.
            $names = collect($snapshot['roster'] ?? [])->where('id', $studentId)->pluck('name');
            $name = $names->first();
            $sameName = collect($snapshot['roster'] ?? [])->where('name', $name)->count();
            $match = ($name !== null && $sameName === 1) ? $rows->first(fn ($r) => ($r['name'] ?? null) === $name) : null;
        }
        if ($match === null) {
            return null;
        }

        $cells = [];
        foreach ($match['cells'] ?? [] as $label => $cell) {
            $cells[$label] = [
                'grade' => isset($cell['grade']) ? $this->trunc((float) $cell['grade']) : null,
                'compliance' => (bool) ($cell['compliance'] ?? false),
            ];
        }

        return ['cells' => $cells, 'gwa' => isset($match['trunc']) ? (float) $match['trunc'] : null];
    }

    private function trunc(float $v): float
    {
        return floor(round($v * 100, 6)) / 100;
    }

    /** Years before SCM: only grades the Registrar has computed AND locked. */
    private function registrarFallback(int $studentId, SchoolYear $schoolYear, array $empty): array
    {
        if ($schoolYear->is_current) {
            return $empty;
        }

        $rows = StudentAnnualGrade::where('student_id', $studentId)->where('school_year_id', $schoolYear->id)
            ->where('is_locked', true)->orderBy('subject_name')->get();
        if ($rows->isEmpty()) {
            return $empty;
        }

        $f = fn ($v) => $v !== null ? (float) $v : null;

        return [
            'school_year' => $schoolYear->name, 'school_year_id' => $schoolYear->id, 'source' => 'registrar',
            'released_quarters' => [1, 2, 3, 4], 'quarter_gwa' => [],
            'grades' => $rows->map(fn ($g) => [
                'subject_name' => $g->subject_name,
                'q1' => $f($g->q1_ge), 'q2' => $f($g->q2_ge), 'q3' => $f($g->q3_ge), 'q4' => $f($g->q4_ge),
                'final' => $f($g->final_ge), 'remarks' => $g->remarks,
                'adjectival' => $g->final_ge !== null ? $g->adjectivalLabel() : '',
                'is_passed' => $g->isPassed(), 'compliance' => false,
            ])->all(),
        ];
    }
}
