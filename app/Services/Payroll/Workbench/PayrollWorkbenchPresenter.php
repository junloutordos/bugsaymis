<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use Illuminate\Support\Collection;

/** Shapes workbench models into the plain arrays the Vue pages consume. */
class PayrollWorkbenchPresenter
{
    public function period(PayrollPeriod $p): array
    {
        return [
            'id' => $p->id, 'year' => $p->year, 'month' => $p->month, 'payroll_no' => $p->payroll_no,
            'fund_cluster' => $p->fund_cluster, 'ors_burs_no' => $p->ors_burs_no, 'jev_no' => $p->jev_no,
            'status' => $p->status, 'source' => $p->source, 'ors_date' => $p->ors_date?->toDateString(), 'jev_date' => $p->jev_date?->toDateString(), 'attendance_year' => $p->attendance_year, 'attendance_month' => $p->attendance_month,
            'computed_at' => $p->computed_at?->toIso8601String(), 'totals' => $p->totals_json,
        ];
    }

    /** @param Collection<int,PayrollComponent> $componentsById */
    public function line(PayrollPeriodLine $l, Collection $componentsById): array
    {
        $l->loadMissing('amounts');
        $amounts = [];
        foreach ($l->amounts as $a) {
            $code = $componentsById[$a->component_id]->code ?? null;
            if ($code) {
                $amounts[$code] = [
                    'id' => $a->id, 'amount' => (float) $a->amount, 'origin' => $a->origin,
                    'auto_value' => $a->auto_value === null ? null : (float) $a->auto_value, 'note' => $a->note,
                ];
            }
        }

        return [
            'id' => $l->id, 'user_id' => $l->user_id, 'serial' => $l->serial, 'section' => $l->section,
            'name' => $l->name, 'position' => $l->position,
            'basic' => (float) $l->basic, 'pera' => (float) $l->pera, 'gross' => (float) $l->gross,
            'total_deductions' => (float) $l->total_deductions, 'net' => (float) $l->net,
            'first_half' => (float) $l->first_half, 'second_half' => (float) $l->second_half,
            'days_employed' => $l->days_employed, 'days_in_month' => $l->days_in_month, 'days_override' => $l->days_override,
            'salary_source' => $l->salary_source, 'salary_ref' => $l->salary_ref, 'is_manual_add' => (bool) $l->is_manual_add,
            'flags' => $l->flags_json ?? [], 'amounts' => $amounts,
        ];
    }

    /** @return array<int,array{id:int,code:string,label:string,kind:string,group:string,calc:string}> */
    public function components(Collection $components): array
    {
        return $components->map(fn ($c) => [
            'id' => $c->id, 'code' => $c->code, 'label' => $c->label, 'kind' => $c->kind, 'group' => $c->group, 'calc' => $c->calc,
        ])->values()->all();
    }
}
