<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Builds / refreshes a period's lines. Rule-based cells (origin auto|feed|ledger) are
 * recomputed; manual and override cells are never touched (an override only has its
 * auto_value refreshed so "restore" always returns the current rule value).
 */
class PayrollComputeService
{
    private const AUTO_CODES = ['BASIC', 'PERA', 'TARDINESS_LAWOP', 'GSIS_RLIP', 'PHIC', 'PAGIBIG_EE'];

    public function __construct(
        private PayrollRosterService $roster,
        private SalaryBasisService $salary,
        private PayrollFeedService $feed,
        private PayrollFlagService $flags,
        private PayrollLoanService $loans,
    ) {
    }

    /** @var array<int,array<int,float>> loan schedule for the month being computed: [userId][componentId] => amount */
    private array $loanMap = [];

    /** @return array{created: int, updated: int, removed: int, diffs: array<int,array{user_id:int,name:string,code:string,from:?float,to:float}>} */
    public function compute(PayrollPeriod $period, ?int $by = null): array
    {
        $period->refresh();                           // another request may have changed excluded_user_ids / status
        if (! $period->isEditable()) {
            throw new LogicException(in_array($period->status, ['in_certification', 'approved', 'paid'], true)
                ? 'This payroll is in certification — reopen it to recompute.'
                : 'This payroll period is closed and cannot be recomputed.');
        }

        return DB::transaction(function () use ($period, $by) {
            $components = PayrollComponent::active()->get()->keyBy('code');
            $excluded   = collect($period->excluded_user_ids ?? []);
            $roster     = $this->roster->forMonth($period->year, $period->month)->reject(fn ($r) => $excluded->contains($r['user']->id))->values();
            $existing   = $period->lines()->with(['amounts', 'user'])->get()->keyBy('user_id');
            $on         = Carbon::create($period->year, $period->month, 1)->endOfMonth();
            $this->loanMap = $this->loans->scheduledMap($on, $roster->pluck('user.id')->merge($existing->keys())->unique()->values()->all());
            $out        = ['created' => 0, 'updated' => 0, 'removed' => 0, 'diffs' => []];
            $serial     = 0;

            foreach ($roster as $row) {
                $line  = $existing->get($row['user']->id);
                $isNew = $line === null;
                $this->applyRow($period, $row, $line, $components, $on, ++$serial, $by, $out);
                $isNew ? $out['created']++ : $out['updated']++;
            }

            foreach ($existing as $userId => $line) {
                if ($line->is_manual_add && ! $excluded->contains($userId) && ! $roster->contains(fn ($r) => $r['user']->id === $userId)) {
                    $this->applyRow($period, $this->manualRow($period, $line->user), $line, $components, $on, (int) $line->serial, $by, $out);
                    $out['updated']++;
                }
            }

            $onRoster = $roster->pluck('user.id');
            foreach ($existing as $userId => $line) {
                if ($onRoster->contains($userId) || $line->is_manual_add || $excluded->contains($userId)) {
                    continue;
                }
                $handEdited = $line->amounts->contains(fn ($a) => $a->origin === 'override' || ($a->origin === 'manual' && (float) $a->amount !== 0.0));
                if ($handEdited) {
                    $line->update(['flags_json' => [['code' => 'not_on_roster', 'severity' => 'warn', 'message' => 'No longer on the roster but carries hand entries.']]]);
                    $serial++;
                    $line->update(['serial' => $serial]);
                } else {
                    $line->delete();
                    $out['removed']++;
                }
            }

            $this->renumber($period);
            $this->flags->applyToPeriod($period);

            $period->update(['status' => 'computed', 'computed_at' => now(), 'totals_json' => $this->totals($period)]);

            return $out;
        });
    }

    /** Recompute one employee's rule-based cells (used after a day-count change or a manual add). */
    public function refreshLine(PayrollPeriod $period, PayrollPeriodLine $line, ?int $by = null): PayrollPeriodLine
    {
        $components = PayrollComponent::active()->get()->keyBy('code');
        $on  = Carbon::create($period->year, $period->month, 1)->endOfMonth();
        $row = $this->roster->forMonth($period->year, $period->month)->firstWhere(fn ($r) => $r['user']->id === $line->user_id)
            ?? $this->manualRow($period, $line->user);
        $out = ['created' => 0, 'updated' => 0, 'removed' => 0, 'diffs' => []];
        $this->loanMap = $this->loans->scheduledMap($on, [$line->user_id]);

        return $this->applyRow($period, $row, $line, $components, $on, (int) $line->serial, $by, $out);
    }

    /** Roster-shaped row for an employee added by hand (full month unless the row overrides days). */
    public function manualRow(PayrollPeriod $period, \App\Models\User $user): array
    {
        $from = Carbon::create($period->year, $period->month, 1)->startOfDay();
        $to   = $from->copy()->endOfMonth()->startOfDay();
        $dim  = PayrollRules::workingDays($from, $to);

        return [
            'user' => $user, 'section' => $user->emp_category === 'Plantilla Teaching' ? 'FACULTY' : 'STAFF',
            'days_employed' => $dim, 'days_in_month' => $dim, 'start' => $from, 'end' => $to,
        ];
    }

    private function applyRow(PayrollPeriod $period, array $row, ?PayrollPeriodLine $line, Collection $components, Carbon $on, int $serial, ?int $by, array &$out): PayrollPeriodLine
    {
        $u    = $row['user'];
        $line = $line ?? new PayrollPeriodLine(['period_id' => $period->id, 'user_id' => $u->id]);
        $line->loadMissing('amounts');

        $found = $this->salary->resolve($u, $on);
        $rate  = $found['amount'] ?? 0.0;
        $days  = (int) ($line->days_override ?? $row['days_employed']);
        $dim   = $row['days_in_month'];
        $feed  = $this->feed->forUser($u, $period->year, $period->month, $found ? $rate : null);

        $line->flags_json = array_values(array_filter((array) $line->flags_json, fn ($f) => ($f['code'] ?? null) !== 'not_on_roster'));
        $line->fill([
            'serial' => $serial, 'section' => $row['section'], 'name' => $u->name, 'position' => $u->position,
            'days_employed' => $days, 'days_in_month' => $dim,
            'salary_source' => $found['source'] ?? null, 'salary_ref' => $found['ref'] ?? null,
        ]);
        $line->save();

        $basic = $rate > 0 ? PayrollRules::prorate($rate, $days, $dim) : 0.0;
        $pera  = $rate > 0 ? max(0.0, PayrollRules::prorate((float) config('payroll.pera'), $days, $dim) - PayrollRules::peraCut($feed['lwop_days'])) : 0.0;

        $auto = [
            'BASIC'           => [$basic, 'auto'],
            'PERA'            => [$pera, 'auto'],
            'TARDINESS_LAWOP' => [round($feed['tardiness_amount'] + $feed['leave_lwop_amount'], 2), 'feed'],
            'GSIS_RLIP'       => [$basic > 0 ? PayrollRules::gsisRlip($basic) : 0.0, 'auto'],
            'PHIC'            => [$basic > 0 ? PayrollRules::phicEmployee($basic) : 0.0, 'auto'],
            'PAGIBIG_EE'      => [$basic > 0 ? (float) config('payroll.pagibig_ee') : 0.0, 'auto'],
        ];

        $amounts = $line->amounts->keyBy('component_id');
        foreach ($components as $code => $c) {
            $cur = $amounts->get($c->id);
            if ($c->calc === 'loan') {
                $value = (float) ($this->loanMap[$u->id][$c->id] ?? 0);
                if (! $cur) {
                    $line->amounts()->create(['component_id' => $c->id, 'amount' => $value, 'origin' => 'ledger', 'updated_by' => $by]);
                } elseif (! in_array($cur->origin, ['manual', 'override'], true) && (round((float) $cur->amount, 2) !== round($value, 2) || $cur->origin !== 'ledger')) {
                    $out['diffs'][] = ['user_id' => $u->id, 'name' => $u->name, 'code' => $code, 'from' => (float) $cur->amount, 'to' => $value];
                    $cur->update(['amount' => $value, 'origin' => 'ledger', 'updated_by' => $by]);
                }
                continue;
            }
            if (! isset($auto[$code])) {
                if (! $cur) {
                    $line->amounts()->create(['component_id' => $c->id, 'amount' => 0, 'origin' => 'manual', 'updated_by' => $by]);
                }
                continue;
            }
            [$value, $origin] = $auto[$code];

            if (! $cur) {
                $line->amounts()->create(['component_id' => $c->id, 'amount' => $value, 'origin' => $origin, 'updated_by' => $by]);
            } elseif (in_array($cur->origin, ['manual', 'override'], true)) {
                if ($cur->origin === 'override') {
                    $cur->update(['auto_value' => $value]);
                }
            } elseif (round((float) $cur->amount, 2) !== round($value, 2) || $cur->origin !== $origin) {
                $out['diffs'][] = ['user_id' => $u->id, 'name' => $u->name, 'code' => $code, 'from' => (float) $cur->amount, 'to' => $value];
                $cur->update(['amount' => $value, 'origin' => $origin, 'updated_by' => $by]);
            }
        }

        return $this->recomputeTotals($line->fresh('amounts'));
    }

    /** One contiguous 1..n numbering: STAFF then FACULTY, each by name (roster, manual adds and kept stale lines alike). */
    private function renumber(PayrollPeriod $period): void
    {
        $order = fn ($l) => [$l->section === 'STAFF' ? 0 : 1, mb_strtolower($l->name)];
        $n = 0;
        foreach ($period->lines()->get()->sortBy($order, SORT_REGULAR)->values() as $line) {
            $n++;
            if ((int) $line->serial !== $n) {
                $line->update(['serial' => $n]);
            }
        }
    }

    /** What a refresh would change, without writing anything. */
    public function previewDiff(PayrollPeriod $period): array
    {
        return $this->previewResult($period)['diffs'];
    }

    /** Full result (created / updated / removed / diffs) of a refresh that is rolled back. */
    public function previewResult(PayrollPeriod $period): array
    {
        DB::beginTransaction();
        try {
            return $this->compute($period);
        } finally {
            DB::rollBack();
            $period->refresh();                       // compute() mutated this instance; the DB did not keep it
        }
    }

    /** Recalculate gross / deductions / net / halves of one line from its current amounts. */
    public function recomputeTotals(PayrollPeriodLine $line): PayrollPeriodLine
    {
        $line->loadMissing('amounts');
        $kinds = PayrollComponent::where('is_active', true)->pluck('kind', 'id');
        $codes = PayrollComponent::where('is_active', true)->pluck('code', 'id');

        $gross = 0.0;
        $ded   = 0.0;
        $basic = 0.0;
        $pera  = 0.0;
        foreach ($line->amounts as $a) {
            if (! isset($kinds[$a->component_id])) {
                continue;                              // inactive component: never part of the totals
            }
            $v = (float) $a->amount;
            if ($kinds[$a->component_id] === 'earning') {
                $gross += $v;
            } else {
                $ded += $v;
            }
            $code = $codes[$a->component_id] ?? null;
            $code === 'BASIC' && $basic = $v;
            $code === 'PERA' && $pera = $v;
        }

        $net   = round($gross - $ded, 2);
        $halves = PayrollRules::halves($net);
        $line->update([
            'basic' => $basic, 'pera' => $pera, 'gross' => round($gross, 2), 'total_deductions' => round($ded, 2),
            'net' => $net, 'first_half' => $halves['first'], 'second_half' => $halves['second'],
        ]);

        return $line;
    }

    /** @return array{headcount:int,gross:float,deductions:float,net:float,sections:array} */
    public function totals(PayrollPeriod $period): array
    {
        $lines = $period->lines()->get();
        $by = fn (Collection $c) => [
            'headcount' => $c->count(), 'gross' => round($c->sum('gross'), 2),
            'deductions' => round($c->sum('total_deductions'), 2), 'net' => round($c->sum('net'), 2),
        ];

        return $by($lines) + ['sections' => [
            'STAFF'   => $by($lines->where('section', 'STAFF')),
            'FACULTY' => $by($lines->where('section', 'FACULTY')),
        ]];
    }
}
