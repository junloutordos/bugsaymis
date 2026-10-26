<?php

namespace App\Services\Library;

use App\Services\StudentSectionResolver;
use App\Support\NameCase;
use Illuminate\Support\Facades\DB;

/**
 * Turns a scanned ID into a snapshot of who walked in: student or employee
 * (faculty/staff), with sex, grade, section and residency at scan time.
 */
class LibraryVisitorResolver
{
    /** Regional = dormer ("Intern"), City = non-dormer ("Extern"). */
    public static function residency(?string $dormer): ?string
    {
        $v = strtolower(trim((string) $dormer));
        if ($v === '') {
            return null;
        }
        if (str_contains($v, 'regional') || str_contains($v, 'intern')) {
            return 'Regional Scholar';
        }
        if (str_contains($v, 'city') || str_contains($v, 'extern')) {
            return 'City Scholar';
        }

        return null;
    }

    public static function normalizeSex(?string $sex): ?string
    {
        $v = strtolower(trim((string) $sex));
        if (in_array($v, ['m', 'male'], true)) {
            return 'Male';
        }
        if (in_array($v, ['f', 'female'], true)) {
            return 'Female';
        }

        return null;
    }

    /** Teaching (not "Non Teaching") = Faculty, everything else = Staff. */
    public static function employeeGroup(?string $empCategory): string
    {
        $v = strtolower((string) $empCategory);

        return (str_contains($v, 'teaching') && ! str_contains($v, 'non')) ? 'faculty' : 'staff';
    }

    /**
     * @return array<string, mixed> columns for library_attendances (no timestamps)
     */
    public function resolve(string $scanned): array
    {
        $scanned = trim($scanned);

        $student = DB::table('students')
            ->where(function ($q) use ($scanned) {
                $q->where('pisaysystemID', $scanned)->orWhere('pisaysystemID2', $scanned);
            })
            ->first();

        if ($student) {
            return $this->studentSnapshot($student, $scanned);
        }

        $employee = DB::table('users')
            ->where(function ($q) use ($scanned) {
                $q->where('employee_idno_new', $scanned)->orWhere('badge_id', $scanned);
            })
            ->where('status', '<>', 'inactive')
            ->first();

        if ($employee) {
            return [
                'pisay_systemid' => $scanned,
                'student_id'     => null,
                'student_name'   => NameCase::upper($employee->name ?? null),
                'borrower_type'  => 'employee',
                'user_id'        => $employee->id,
                'employee_group' => self::employeeGroup($employee->emp_category ?? null),
                'sex'            => self::normalizeSex($employee->sex ?? null),
                'grade_level'    => null,
                'section'        => null,
                'residency'      => null,
            ];
        }

        return [
            'pisay_systemid' => $scanned,
            'student_id'     => null,
            'student_name'   => null,
            'borrower_type'  => 'unknown',
            'user_id'        => null,
            'employee_group' => null,
            'sex'            => null,
            'grade_level'    => null,
            'section'        => null,
            'residency'      => null,
        ];
    }

    public function studentSnapshot(object $student, string $scanned): array
    {
        $resolved = app(StudentSectionResolver::class)->latestForStudent((int) $student->id);
        $section = null;
        if ($resolved && ! empty($resolved->sectionid)) {
            $section = DB::table('sections')->where('id', $resolved->sectionid)->value('sectionname');
        }
        $name = trim(implode(' ', array_filter([$student->lastname ?? null, $student->firstname ?? null])));

        return [
            'pisay_systemid' => $scanned,
            'student_id'     => $student->id,
            'student_name'   => NameCase::upper($name ?: null),
            'borrower_type'  => 'student',
            'user_id'        => null,
            'employee_group' => null,
            'sex'            => self::normalizeSex($student->sex ?? null),
            'grade_level'    => $resolved->levelid ?? null,
            'section'        => $section,
            'residency'      => self::residency($student->dormer ?? null),
        ];
    }
}
