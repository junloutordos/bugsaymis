<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Employees the viewer may see, with the personal-data columns the HR reports share:
 *   dob          pds_personal_info.date_of_birth (via pds.user_id)
 *   civil_status pds_personal_info.civil_status
 *   appointed_on employee_profiles.original_appointment_date, else users.hired_year/hired_month
 *                (month defaults to January when only the year is known)
 */
final class HrPeople
{
    public const APPOINTED_SQL = "COALESCE(employee_profiles.original_appointment_date,
        STR_TO_DATE(CONCAT(users.hired_year, '-', LPAD(COALESCE(users.hired_month, 1), 2, '0'), '-01'), '%Y-%m-%d'))";

    public static function query(User $viewer, ?int $divisionId, bool $activeOnly = true): Builder
    {
        $ids = ReportScope::employeeIds($viewer, $divisionId);
        if ($activeOnly) {
            $ids->where('users.status', '<>', 'inactive');
        }

        return User::query()
            ->whereIn('users.id', $ids)
            ->leftJoin('employee_profiles', fn ($join) => $join->on('employee_profiles.user_id', '=', 'users.id')->whereNull('employee_profiles.deleted_at'))
            ->leftJoin('pds', 'pds.user_id', '=', 'users.id')
            ->leftJoin('pds_personal_info', 'pds_personal_info.pds_id', '=', 'pds.id')
            ->with('division:id,division_name,acronym')
            ->select('users.*', 'pds_personal_info.date_of_birth as dob', 'pds_personal_info.civil_status as pds_civil_status')
            ->selectRaw(self::APPOINTED_SQL.' as appointed_on');
    }

    public static function divisionLabel(User $user): string
    {
        return $user->division?->acronym ?: ($user->division?->division_name ?? 'Unassigned');
    }
}
