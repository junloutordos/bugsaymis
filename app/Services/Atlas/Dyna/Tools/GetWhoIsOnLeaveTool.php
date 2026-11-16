<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Carbon\Carbon;

/** Who is on approved leave on a day, within the asker's scope. */
class GetWhoIsOnLeaveTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 60;
    private const MANAGE = ['hr.leave.approve', 'hr.employee.manage'];

    public function name(): string { return 'get_who_is_on_leave'; }

    public function description(): string
    {
        return 'Who is on APPROVED leave on a given day (default today): employee, division, leave type and dates. The whole campus for the '
             . 'Administrator, OCD and HR; a Division Chief or CID Chief sees their division; everyone else only themselves.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['date' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Default today.']]];
    }

    public function execute(User $user, array $input): array
    {
        try {
            $date = ! empty($input['date']) ? Carbon::createFromFormat('Y-m-d', (string) $input['date'])->toDateString() : now()->toDateString();
        } catch (\Throwable) {
            return ['error' => 'I could not read that date. Use YYYY-MM-DD.'];
        }

        $scope = app(DynaScope::class);
        $people = $scope->applyToUsers(User::query(), $user, self::MANAGE);
        $showingFor = $scope->label($user, self::MANAGE);

        $apps = LeaveApplication::query()->whereIn('user_id', $people->select('id'))->where('status', 'approved')
            ->whereDate('date_from', '<=', $date)->whereDate('date_to', '>=', $date)
            ->with(['user:id,name,division_id', 'user.division:id,division_name', 'leaveType:id,name'])->get();

        $rows = $apps->sortBy(fn ($a) => $a->user?->name)->take(self::LIMIT)->map(fn (LeaveApplication $a) => [
            'employee' => $a->user?->name ?? '—', 'division' => $a->user?->division?->division_name ?? '—', 'type' => $a->leaveType?->name ?? '—',
            'from' => $a->date_from?->format('Y-m-d'), 'to' => $a->date_to?->format('Y-m-d'),
        ])->values()->all();

        return [
            'date' => $date, 'showing_for' => $showingFor, 'on_leave' => $apps->count(),
            'by_division' => $apps->groupBy(fn ($a) => $a->user?->division?->division_name ?? 'No division')->map->count()->all(),
            'ui' => [$this->tableCard('On leave on '.Carbon::parse($date)->format('F j, Y').' ('.$showingFor.')', [
                ['key' => 'employee', 'label' => 'Employee'], ['key' => 'division', 'label' => 'Division'], ['key' => 'type', 'label' => 'Leave type'],
                ['key' => 'from', 'label' => 'From', 'format' => 'date'], ['key' => 'to', 'label' => 'To', 'format' => 'date'],
            ], $rows, null, $apps->count() > self::LIMIT ? 'First '.self::LIMIT.' of '.$apps->count().'.' : 'Approved leave only', 'on-leave-'.$date)],
        ];
    }
}
