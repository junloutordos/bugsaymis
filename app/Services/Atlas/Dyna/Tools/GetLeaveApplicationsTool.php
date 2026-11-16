<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\EmployeeFinder;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;

/** Leave applications within the asker's scope: everyone's for HR, Administrator and OCD, a division's for a chief, otherwise the asker's own. */
class GetLeaveApplicationsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 40;
    private const MANAGE = ['hr.leave.approve', 'hr.employee.manage'];

    public function name(): string { return 'get_leave_applications'; }

    public function description(): string
    {
        return 'Lists leave applications (control number, employee, leave type, dates, days, status pending/forwarded/approved/rejected), newest '
             . 'first, with counts by status. The whole campus for the Administrator, OCD and HR; a Division Chief or CID Chief sees their division; '
             . 'everyone else sees their own. Narrow by status, one employee (name in any order), leave type, or a date range (applications that '
             . 'overlap it). Use who-is-on-leave for "who is absent today".';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'status' => ['type' => 'string'], 'employee' => ['type' => 'string'], 'leave_type' => ['type' => 'string', 'description' => 'A leave type code or name, for example VL or Vacation.'],
            'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'], 'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $scope = app(DynaScope::class);
        $people = $scope->applyToUsers(User::query(), $user, self::MANAGE);
        $showingFor = $scope->label($user, self::MANAGE);
        $query = LeaveApplication::query()->whereIn('user_id', $people->select('id'));

        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], self::MANAGE);
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $query->where('user_id', $found['user']->id);
        }
        if (! empty($input['leave_type'])) {
            $like = '%'.addcslashes(trim((string) $input['leave_type']), '%_\\').'%';
            $query->whereHas('leaveType', fn ($t) => $t->where('code', 'like', $like)->orWhere('name', 'like', $like));
        }
        foreach (['from', 'to'] as $k) {
            if (! empty($input[$k]) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $input[$k])) {
                return ['error' => 'I could not read that date. Use YYYY-MM-DD.'];
            }
        }
        if (! empty($input['from'])) {
            $query->where('date_to', '>=', $input['from']);
        }
        if (! empty($input['to'])) {
            $query->where('date_from', '<=', $input['to']);
        }

        $counts = (clone $query)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();
        if (! empty($input['status'])) {
            $query->where('status', (string) $input['status']);
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            return ['total' => 0, 'showing_for' => $showingFor, 'note' => "No leave applications match for {$showingFor}."];
        }

        $rows = (clone $query)->with(['user:id,name', 'leaveType:id,code,name'])->orderByDesc('filed_at')->limit(self::LIMIT)->get()->map(fn (LeaveApplication $a) => [
            'control_no' => $a->control_no, 'employee' => $a->user?->name ?? '—', 'type' => $a->leaveType?->name ?? '—',
            'from' => $a->date_from?->format('Y-m-d'), 'to' => $a->date_to?->format('Y-m-d'), 'days' => (float) $a->days_applied, 'status' => $a->status,
        ])->all();

        return [
            'showing_for' => $showingFor, 'total' => $total, 'count_by_status' => $counts, 'showing' => count($rows),
            'ui' => [$this->tableCard('Leave applications ('.$showingFor.')', [
                ['key' => 'control_no', 'label' => 'Control no.'], ['key' => 'employee', 'label' => 'Employee'], ['key' => 'type', 'label' => 'Leave type'],
                ['key' => 'from', 'label' => 'From', 'format' => 'date'], ['key' => 'to', 'label' => 'To', 'format' => 'date'], ['key' => 'days', 'label' => 'Days', 'align' => 'right'], ['key' => 'status', 'label' => 'Status'],
            ], $rows, null, $total > self::LIMIT ? 'Newest '.self::LIMIT.' of '.$total.'. Narrow it by status, person or dates.' : 'Newest first', 'leave-applications')],
        ];
    }
}
