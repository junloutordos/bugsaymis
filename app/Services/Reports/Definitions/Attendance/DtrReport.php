<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\HR\DtrRecord;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

abstract class DtrReport extends ReportDefinition
{
    public function category(): string
    {
        return ReportCategory::ATTENDANCE;
    }

    /** DTR rows inside the filter's date range for employees the viewer may see. */
    protected function dtr(array $filters, User $viewer): Builder
    {
        return DtrRecord::query()
            ->whereBetween('dtr_records.work_date', [$filters['date_from'], $filters['date_to']])
            ->whereIn('dtr_records.user_id', ReportScope::employeeIds($viewer, $filters['division_id']));
    }

    /** @param Collection<int,int|string> $userIds  @return Collection<int,User> keyed by id */
    protected function people(Collection $userIds): Collection
    {
        return User::query()->whereIn('id', $userIds)->with('division:id,division_name,acronym')->get()->keyBy('id');
    }

    protected function divisionLabel(?User $user): string
    {
        return $user?->division?->acronym ?: ($user?->division?->division_name ?? 'Unassigned');
    }
}
