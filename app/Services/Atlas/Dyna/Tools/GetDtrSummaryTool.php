<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\DtrRecord;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Carbon\Carbon;

/** Daily Time Records of other employees, like the DTR page: a monthly summary per employee, or one person's days. */
class GetDtrSummaryTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_dtr_summary'; }

    public function description(): string
    {
        return 'Daily Time Records of employees for a month, like the DTR page. Without employee: one row per employee with days present, '
             . 'absent, half day, on leave, WFH, late days, minutes late, undertime, overtime and hours, ordered by minutes late. With '
             . 'employee (name in any order, nickname, email or number): that person\'s day-by-day records. Defaults to the current month. '
             . 'The whole campus for the Administrator and OCD; a Division Chief or CID Chief sees their division. Requires DTR view access.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'month' => ['type' => 'string', 'description' => 'YYYY-MM. Default the current month.'],
                'employee' => ['type' => 'string'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        try {
            $month = Carbon::createFromFormat('Y-m', (string) ($input['month'] ?? now()->format('Y-m')))->startOfMonth();
        } catch (\Throwable) {
            return ['error' => 'I could not read that month. Use the form YYYY-MM.'];
        }

        $scope = app(DynaScope::class);
        $people = $scope->applyToUsers(User::employees()->where('status', '<>', 'inactive'), $user, 'hr.dtr.view');
        $showingFor = $scope->label($user, 'hr.dtr.view');

        $base = DtrRecord::query()->whereYear('work_date', $month->year)->whereMonth('work_date', $month->month);

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], 'hr.dtr.view');
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }

            $days = (clone $base)->where('user_id', $found['user']->id)->orderBy('work_date')->get();

            return [
                'month' => $month->format('Y-m'),
                'employee' => $found['user']->name,
                'showing_for' => $showingFor,
                'summary' => [
                    'present' => $days->where('attendance_status', 'present')->count(),
                    'absent' => $days->where('attendance_status', 'absent')->count(),
                    'late_days' => $days->where('late_minutes', '>', 0)->count(),
                    'late_minutes' => (int) $days->sum('late_minutes'),
                    'hours' => round((float) $days->sum('hours_worked'), 2),
                ],
                'ui' => [$this->tableCard($found['user']->name.' DTR, '.$month->format('F Y'), [
                    ['key' => 'date', 'label' => 'Date', 'format' => 'date'], ['key' => 'status', 'label' => 'Status'], ['key' => 'in', 'label' => 'In'],
                    ['key' => 'out', 'label' => 'Out'], ['key' => 'hours', 'label' => 'Hours', 'align' => 'right'], ['key' => 'late_min', 'label' => 'Late (min)', 'align' => 'right'],
                ], $days->map(fn ($d) => [
                    'date' => $d->work_date?->format('Y-m-d'), 'status' => ucfirst(str_replace('_', ' ', (string) $d->attendance_status)),
                    'in' => $d->time_in_am ?: '—', 'out' => $d->time_out_pm ?: ($d->time_out_am ?: '—'),
                    'hours' => $d->hours_worked !== null ? (float) $d->hours_worked : null, 'late_min' => (int) ($d->late_minutes ?? 0),
                ])->all(), null, null, 'dtr-'.$found['user']->id.'-'.$month->format('Y-m'))],
            ];
        }

        $ids = (clone $people)->pluck('id');
        $sums = (clone $base)->whereIn('user_id', $ids)->selectRaw('user_id,
            SUM(attendance_status = "present") present_days, SUM(attendance_status = "absent") absent_days, SUM(attendance_status = "half_day") half_days,
            SUM(attendance_status = "on_leave") leave_days, SUM(attendance_status = "wfh") wfh_days, SUM(late_minutes > 0) late_days,
            ROUND(SUM(late_minutes)) late_min, ROUND(SUM(undertime_minutes)) ut_min, ROUND(SUM(overtime_minutes)) ot_min, ROUND(SUM(hours_worked), 2) hours')
            ->groupBy('user_id')->orderByDesc('late_min')->get();

        $names = User::whereIn('id', $sums->pluck('user_id'))->pluck('name', 'id');
        $rows = $sums->take(self::LIMIT)->map(fn ($r) => [
            'name' => $names[$r->user_id] ?? '—', 'present' => (int) $r->present_days, 'absent' => (int) $r->absent_days, 'half_day' => (int) $r->half_days,
            'leave' => (int) $r->leave_days, 'wfh' => (int) $r->wfh_days, 'late_days' => (int) $r->late_days, 'late_min' => (int) $r->late_min,
            'undertime_min' => (int) $r->ut_min, 'overtime_min' => (int) $r->ot_min, 'hours' => (float) $r->hours,
        ])->all();

        return [
            'month' => $month->format('Y-m'),
            'showing_for' => $showingFor,
            'employees_with_records' => $sums->count(),
            'showing' => count($rows),
            'ui' => [$this->tableCard('DTR summary, '.$month->format('F Y').' ('.$showingFor.')', [
                ['key' => 'name', 'label' => 'Employee'], ['key' => 'present', 'label' => 'Present', 'align' => 'right'], ['key' => 'absent', 'label' => 'Absent', 'align' => 'right'],
                ['key' => 'half_day', 'label' => 'Half day', 'align' => 'right'], ['key' => 'leave', 'label' => 'Leave', 'align' => 'right'], ['key' => 'wfh', 'label' => 'WFH', 'align' => 'right'],
                ['key' => 'late_days', 'label' => 'Late days', 'align' => 'right'], ['key' => 'late_min', 'label' => 'Late (min)', 'align' => 'right'],
                ['key' => 'undertime_min', 'label' => 'Undertime', 'align' => 'right'], ['key' => 'overtime_min', 'label' => 'Overtime', 'align' => 'right'], ['key' => 'hours', 'label' => 'Hours', 'align' => 'right'],
            ], $rows, null, $sums->count() > self::LIMIT ? 'First '.self::LIMIT.' of '.$sums->count().' by minutes late. Name a person for their days.' : 'Ordered by minutes late', 'dtr-summary-'.$month->format('Y-m'))],
        ];
    }
}
