<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Carbon\Carbon;

/** Work-from-home attendance of employees for a month, within the asker's scope. Times only: never photos, IP address or location. */
class GetWfhMonitoringTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_wfh_monitoring'; }

    public function description(): string
    {
        return 'WFH attendance of employees for a month (time in, break, time out), like the WFH monitoring page. Defaults to the current '
             . 'month. Narrow to one employee by name. The whole campus for the Administrator and OCD, a division for a Division Chief. '
             . 'Requires WFH monitoring access.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'month' => ['type' => 'string', 'description' => 'YYYY-MM.'],
            'employee' => ['type' => 'string'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        try {
            $month = Carbon::createFromFormat('Y-m', (string) ($input['month'] ?? now()->format('Y-m')))->startOfMonth();
        } catch (\Throwable) {
            return ['error' => 'I could not read that month. Use the form YYYY-MM.'];
        }

        $scope = app(DynaScope::class);
        $people = $scope->applyToUsers(User::employees()->where('status', '<>', 'inactive'), $user, 'wfh.monitor');
        $query = WFHAttendance::query()->whereYear('date', $month->year)->whereMonth('date', $month->month)->whereIn('user_id', $people->select('id'));

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], 'wfh.monitor');
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $query->where('user_id', $found['user']->id);
        }

        $total = (clone $query)->count();
        $page = (clone $query)->with('user:id,name')->orderByDesc('date')->limit(self::LIMIT)->get();
        $rows = $page->map(fn ($r) => [
            'date' => $r->date?->format('Y-m-d'), 'name' => $r->user?->name ?? '—',
            'in' => $r->time_in?->format('H:i') ?? '—', 'break' => $r->break_out ? $r->break_out->format('H:i').'-'.($r->break_in?->format('H:i') ?? '…') : '—',
            'out' => $r->time_out?->format('H:i') ?? '—',
        ])->all();
        $showingFor = $scope->label($user, 'wfh.monitor');

        return [
            'month' => $month->format('Y-m'), 'showing_for' => $showingFor, 'records' => $total,
            'employees' => (clone $query)->distinct()->count('user_id'), 'showing' => count($rows),
            'ui' => [$this->tableCard('WFH attendance, '.$month->format('F Y').' ('.$showingFor.')', [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'], ['key' => 'name', 'label' => 'Employee'], ['key' => 'in', 'label' => 'In'],
                ['key' => 'break', 'label' => 'Break'], ['key' => 'out', 'label' => 'Out'],
            ], $rows, null, $total > self::LIMIT ? 'Newest '.self::LIMIT.' of '.$total.'. Name a person to narrow it.' : 'Newest first', 'wfh-'.$month->format('Y-m'))],
        ];
    }
}
