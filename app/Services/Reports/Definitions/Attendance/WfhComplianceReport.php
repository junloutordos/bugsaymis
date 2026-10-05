<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class WfhComplianceReport extends DtrReport
{
    public function key(): string { return 'attendance-wfh-compliance'; }
    public function title(): string { return 'WFH & Online-Punch Compliance'; }
    public function description(): string { return 'WFH logs (complete vs missing time-out) and verified online-punch days per employee.'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'wfh_logs', 'label' => 'WFH logs', 'format' => 'int'],
            ['key' => 'wfh_complete', 'label' => 'Complete', 'format' => 'int'],
            ['key' => 'wfh_incomplete', 'label' => 'Missing time-out', 'format' => 'int'],
            ['key' => 'online_punch_days', 'label' => 'Online-punch days', 'format' => 'int'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $ids = ReportScope::employeeIds($viewer, $filters['division_id']);
        $range = [$filters['date_from'], $filters['date_to']];

        $wfh = WFHAttendance::query()
            ->whereIn('user_id', $ids)->whereBetween('date', $range)
            ->selectRaw('user_id, COUNT(*) AS logs, SUM(time_in IS NOT NULL AND time_out IS NOT NULL) AS complete')
            ->groupBy('user_id')->get()->keyBy('user_id');

        $punch = OnlineTimePunch::query()
            ->whereIn('user_id', $ids)->whereBetween('work_date', $range)
            ->where('match_status', 'verified')
            ->selectRaw('user_id, COUNT(DISTINCT work_date) AS days')
            ->groupBy('user_id')->get()->keyBy('user_id');

        $userIds = $wfh->keys()->merge($punch->keys())->unique()->values();
        $people = $this->people($userIds);

        return $userIds->map(function ($id) use ($wfh, $punch, $people) {
            $logs = (int) ($wfh[$id]->logs ?? 0);
            $complete = (int) ($wfh[$id]->complete ?? 0);

            return [
                'name'              => $people[$id]->name,
                'division'          => $this->divisionLabel($people[$id]),
                'wfh_logs'          => $logs,
                'wfh_complete'      => $complete,
                'wfh_incomplete'    => $logs - $complete,
                'online_punch_days' => (int) ($punch[$id]->days ?? 0),
            ];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'WFH logs', 'value' => $rows->sum('wfh_logs'), 'format' => 'int'],
            ['label' => 'Missing time-out', 'value' => $rows->sum('wfh_incomplete'), 'format' => 'int'],
        ];
    }
}
