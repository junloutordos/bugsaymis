<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use App\Services\HR\LeaveCreditService;

/** The signed-in person's own leave credits. Reads nothing about anyone else, so it is open to every Dyna user. */
class GetMyLeaveCreditsTool implements DynaTool
{
    use BuildsCards;

    public function __construct(private readonly LeaveCreditService $credits) {}

    public function name(): string { return 'get_my_leave_credits'; }

    public function description(): string
    {
        return "Returns the user's OWN leave credits for a year: earned (including carried over), used and balance for each leave "
             . 'type, and Service Credits for teaching staff. Use it for "how many leave days do I have", "my vacation/sick leave '
             . 'balance". It only ever shows the signed-in person.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['year' => ['type' => 'integer', 'description' => 'Calendar year. Default: this year.']],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $year = (int) ($input['year'] ?? now()->year);

        if ($this->credits->isCos($user)) {
            return ['year' => $year, 'note' => 'Contract-of-service employees do not earn leave credits, so there is no balance to show. Leave is filed without pay.'];
        }

        $balances = $this->credits->getEmployeeLeaveBalance($user->id, $year);
        if (! $balances) {
            return ['year' => $year, 'note' => "No leave credits are recorded for {$year} yet."];
        }

        $names = LeaveType::whereIn('code', array_keys($balances))->pluck('name', 'code');

        $detail = [];
        $rows = [];
        $totals = ['earned' => 0.0, 'used' => 0.0, 'balance' => 0.0];
        foreach ($balances as $code => $b) {
            if (! empty($b['is_service_credit'])) {
                $detail[$code] = ['name' => 'Service Credits', 'balance' => $this->days($b['balance'])];
                $rows[] = ['type' => 'Service Credits', 'earned' => null, 'used' => null, 'balance' => $this->days($b['balance'])];

                continue;
            }
            $earned = $this->days($b['earned'] + $b['carried_over']);
            $detail[$code] = [
                'name' => $names[$code] ?? $code,
                'earned' => $this->days($b['earned']),
                'carried_over' => $this->days($b['carried_over']),
                'used' => $this->days($b['used']),
                'balance' => $this->days($b['balance']),
            ];
            $rows[] = ['type' => $names[$code] ?? $code, 'earned' => $earned, 'used' => $this->days($b['used']), 'balance' => $this->days($b['balance'])];
            $totals['earned'] += $earned;
            $totals['used'] += $b['used'];
            $totals['balance'] += $b['balance'];
        }

        $columns = [
            ['key' => 'type', 'label' => 'Leave type'],
            ['key' => 'earned', 'label' => 'Earned', 'format' => 'number'],
            ['key' => 'used', 'label' => 'Used', 'format' => 'number'],
            ['key' => 'balance', 'label' => 'Balance', 'format' => 'number'],
        ];

        return [
            'year' => $year,
            'balances' => $detail,
            'definition' => 'Earned includes days carried over. Balance = earned + carried over - used - forfeited - monetized. Figures are in working days for '.$year.'.',
            'ui' => [$this->tableCard("My leave credits, {$year}", $columns, $rows, array_map(fn ($v) => $this->days($v), $totals), 'In working days, as of '.now()->format('F j, Y'), "leave-credits-{$year}")],
        ];
    }
}
