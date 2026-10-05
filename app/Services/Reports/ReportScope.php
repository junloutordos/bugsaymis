<?php

namespace App\Services\Reports;

use App\Models\Division;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class ReportScope
{
    /** null = every division; otherwise the division ids the viewer may see. */
    public static function divisionIds(User $viewer): ?array
    {
        if ($viewer->hasPermission('reports.all-divisions')) {
            return null;
        }

        $ids = Division::where('division_chief_id', $viewer->id)->pluck('id')->all();
        if ($viewer->division_id) {
            $ids[] = $viewer->division_id;
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Division ids to apply for a request; [] means "match nothing". */
    public static function divisionFilter(User $viewer, ?int $requested): ?array
    {
        $allowed = self::divisionIds($viewer);

        if ($requested === null) {
            return $allowed;
        }

        return ($allowed === null || in_array($requested, $allowed, true)) ? [$requested] : [];
    }

    public static function employees(User $viewer, ?int $divisionId): Builder
    {
        $query = User::query()->employees();
        $ids = self::divisionFilter($viewer, $divisionId);

        return $ids === null ? $query : $query->whereIn('users.division_id', $ids);
    }

    public static function employeeIds(User $viewer, ?int $divisionId): Builder
    {
        return self::employees($viewer, $divisionId)->select('users.id');
    }
}
