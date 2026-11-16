<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Carbon\Carbon;

/** Online (face-matched) time punches for a month, within the asker's scope. Never shows photos, IP address or location. */
class GetOnlinePunchMonitoringTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;

    public function name(): string { return 'get_online_punch_monitoring'; }

    public function description(): string
    {
        return 'Online time punches (face-matched) for a month: who punched in or out, when, and whether it was verified, rejected or needs manual review, like the online '
             . 'punch monitoring page. Filter by match status or one employee. The whole campus for the Administrator and OCD, a division '
             . 'for a Division Chief. Requires online punch monitoring access.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'month' => ['type' => 'string', 'description' => 'YYYY-MM.'],
            'status' => ['type' => 'string', 'description' => 'The match status, verified, rejected or manual_review.'],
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
        $people = $scope->applyToUsers(User::employees()->where('status', '<>', 'inactive'), $user, 'hr.online-punch.monitor');
        $query = OnlineTimePunch::query()->whereYear('work_date', $month->year)->whereMonth('work_date', $month->month)->whereIn('user_id', $people->select('id'));

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], 'hr.online-punch.monitor');
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $query->where('user_id', $found['user']->id);
        }

        $byStatus = (clone $query)->selectRaw('match_status, count(*) c')->groupBy('match_status')->pluck('c', 'match_status')->map(fn ($c) => (int) $c)->all();
        if (! empty($input['status'])) {
            $query->where('match_status', (string) $input['status']);
        }

        $total = (clone $query)->count();
        $rows = (clone $query)->with('user:id,name')->orderByDesc('punched_at')->limit(self::LIMIT)->get()->map(fn ($r) => [
            'date' => $r->work_date?->format('Y-m-d'), 'name' => $r->user?->name ?? '—', 'type' => str_replace('_', ' ', (string) $r->punch_type),
            'time' => $r->punched_at?->format('H:i') ?? '—', 'status' => str_replace('_', ' ', (string) $r->match_status), 'attempt' => (int) $r->attempt_number,
        ])->all();
        $showingFor = $scope->label($user, 'hr.online-punch.monitor');

        return [
            'month' => $month->format('Y-m'), 'showing_for' => $showingFor, 'punches' => $total, 'by_status' => $byStatus, 'showing' => count($rows),
            'ui' => [$this->tableCard('Online time punches, '.$month->format('F Y').' ('.$showingFor.')', [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'], ['key' => 'name', 'label' => 'Employee'], ['key' => 'type', 'label' => 'Punch'],
                ['key' => 'time', 'label' => 'Time'], ['key' => 'status', 'label' => 'Result'], ['key' => 'attempt', 'label' => 'Try', 'align' => 'right'],
            ], $rows, null, $total > self::LIMIT ? 'Newest '.self::LIMIT.' of '.$total.'.' : 'Newest first', 'online-punches-'.$month->format('Y-m'))],
        ];
    }
}
