<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Carbon\Carbon;

/** The signed-in person's own payslip history: period, gross, deductions and net. Never anyone else's. */
class GetMyPayslipsTool implements DynaTool
{
    use BuildsCards;
    use Concerns\ResolvesEmployee;

    public function name(): string { return 'get_my_payslips'; }

    public function description(): string
    {
        return "Lists the user's OWN payslips, newest first, with the period, gross earnings, total deductions and net pay. "
             . 'Use it for "what was my net pay last month". Pass year to narrow it. It shows the signed-in person; only the Administrator '
             . 'and OCD may pass employee to see someone else\'s payslips. The full breakdown and PDF are on the My Payslips page.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'year' => ['type' => 'integer', 'description' => 'For example 2026.'],
            'employee' => ['type' => 'string', 'description' => 'Administrator and OCD only: another employee\'s name or employee number.'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        [$subject, $stop] = $this->subject($user, $input);
        if ($stop) {
            return $stop;
        }

        $query = PayrollItem::where('matched_user_id', $subject->id)
            ->when(! empty($input['year']), fn ($q) => $q->where('year', (int) $input['year']));

        $total = (clone $query)->count();
        if ($total === 0) {
            return ['total' => 0, 'note' => ($subject->id === $user->id ? 'You have' : $subject->name.' has').' no payslips on record'.(! empty($input['year']) ? ' for '.(int) $input['year'] : '').'.'];
        }

        $rows = (clone $query)->orderByDesc('year')->orderByDesc('month')->limit(24)->get()->map(fn (PayrollItem $p) => [
            'period' => Carbon::create($p->year, $p->month, 1)->format('F Y'),
            'gross' => (float) $p->gross_earnings,
            'deductions' => (float) $p->total_deductions,
            'net' => (float) $p->net_pay,
        ])->all();

        return [
            'total' => $total,
            'showing' => count($rows),
            'url' => route('payroll.my-payslips.index'),
            'ui' => [$this->tableCard($subject->id === $user->id ? 'My payslips' : $subject->name.' payslips', [
                ['key' => 'period', 'label' => 'Period'],
                ['key' => 'gross', 'label' => 'Gross', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'deductions', 'label' => 'Deductions', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'net', 'label' => 'Net pay', 'format' => 'currency', 'align' => 'right'],
            ], $rows, null, 'Newest first. Open My Payslips for the full breakdown and PDF.', 'my-payslips')],
        ];
    }
}
