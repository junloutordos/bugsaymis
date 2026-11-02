<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Per-agency remittance schedules from a payroll period: who owes what to GSIS, Pag-IBIG,
 * PhilHealth, BIR, the Cooperative and Landbank. Rows with a zero total are left out.
 */
class PayrollRemittanceService
{
    public const AGENCIES = [
        'gsis'     => ['label' => 'GSIS', 'id' => ['GSIS BP No.', 'gsis_bp_no']],
        'pagibig'  => ['label' => 'Pag-IBIG', 'id' => ['Pag-IBIG MID No.', 'pagibig_mid_no']],
        'phic'     => ['label' => 'PhilHealth', 'id' => ['PhilHealth No.', 'philhealth_no']],
        'bir'      => ['label' => 'BIR Withholding Tax', 'id' => ['TIN', 'tin_no']],
        'coop'     => ['label' => 'Cooperative', 'id' => null],
        'landbank' => ['label' => 'Landbank', 'id' => null],
    ];

    /** @return array{agency:string,label:string,rows:array<int,array{name:string,ids:array<string,string>,components:array<string,float>,total:float}>,total:float} */
    public function schedule(PayrollPeriod $p, string $agency): array
    {
        if (! isset(self::AGENCIES[$agency])) {
            throw new InvalidArgumentException('Unknown agency: '.$agency.'.');
        }

        $components = $this->componentsFor($agency)->keyBy('id');
        $idCol = self::AGENCIES[$agency]['id'];
        $ids = $idCol ? DB::table('employee_profiles')->whereIn('user_id', $p->lines()->pluck('user_id'))->pluck($idCol[1], 'user_id') : collect();

        $rows = [];
        $grand = 0;
        foreach ($p->lines()->with('amounts')->orderBy('serial')->get() as $line) {
            $by = [];
            $cents = 0;
            foreach ($line->amounts as $a) {
                if ($components->has($a->component_id) && (float) $a->amount != 0.0) {
                    $by[$components[$a->component_id]->label] = (float) $a->amount;
                    $cents += (int) round((float) $a->amount * 100);
                }
            }
            if ($cents === 0) {
                continue;
            }
            $rows[] = [
                'name' => $line->name,
                'ids' => $idCol && ($ids[$line->user_id] ?? null) ? [$idCol[0] => (string) $ids[$line->user_id]] : [],
                'components' => $by, 'total' => (float) ($cents / 100),
            ];
            $grand += $cents;
        }

        return ['agency' => $agency, 'label' => self::AGENCIES[$agency]['label'], 'rows' => $rows, 'total' => (float) ($grand / 100)];
    }

    private function componentsFor(string $agency)
    {
        $all = PayrollComponent::where('is_active', true)->get();

        return match ($agency) {
            'gsis' => $all->filter(fn ($c) => $c->code === 'GSIS_RLIP' || ($c->group === 'GSIS loans' && $c->calc === 'loan')),
            'pagibig' => $all->filter(fn ($c) => $c->code === 'PAGIBIG_EE' || ($c->group === 'Pag-IBIG' && $c->calc === 'loan')),
            'phic' => $all->where('code', 'PHIC'),
            'bir' => $all->where('code', 'BIR'),
            'coop' => $all->where('code', 'COOP'),
            'landbank' => $all->where('code', 'LANDBANK'),
        };
    }
}
