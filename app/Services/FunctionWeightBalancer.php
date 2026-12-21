<?php

namespace App\Services;

use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use Illuminate\Support\Collection;

/**
 * Keeps each employee's Core pool and Support pool at a total of 100%.
 *
 * Fill order, per pool:
 *   1. `locked` rows keep the weight somebody typed in.
 *   2. What is left (100 - locked) is shared by every other row:
 *        - `by_units` rows (Core rows synced from faculty loading) in proportion to their load units,
 *        - `auto` rows equally. When by_units rows exist in the same pool an auto row counts as an average one.
 *   3. Rounding: 2 decimals, the leftover cents go on the last row so the pool is exactly 100.00.
 *
 * Only the current term's rows and evergreen (no term) rows are in the pool, the same set the sync maintains.
 */
class FunctionWeightBalancer
{
    /** Rebalance both pools of one employee and persist. */
    public static function rebalance(int $userId): void
    {
        foreach ([EmployeeFunction::TYPE_CORE, EmployeeFunction::TYPE_SUPPORT] as $type) {
            $rows = static::poolRows($userId, $type);
            foreach (static::compute($rows) as $id => $weight) {
                $row = $rows->firstWhere('id', $id);
                if ($row && (float) $row->weight_percent !== (float) $weight) {
                    EmployeeFunction::withoutEvents(fn () => EmployeeFunction::where('id', $id)->update(['weight_percent' => $weight]));
                }
            }
        }
    }

    /** The rows that make up one employee's pool of the given type. */
    public static function poolRows(int $userId, string $type): Collection
    {
        $termId = AcademicTerm::where('is_current', true)->value('id');

        return EmployeeFunction::where('user_id', $userId)
            ->where('function_type', $type)
            ->when($termId, fn ($q) => $q->where(fn ($w) => $w->whereNull('academic_term_id')->orWhere('academic_term_id', $termId)))
            ->orderBy('id')
            ->get();
    }

    /**
     * Pure calculation. Returns [function id => weight]; locked rows are echoed back unchanged.
     *
     * @param Collection<int, EmployeeFunction> $rows
     * @return array<int, float>
     */
    public static function compute(Collection $rows): array
    {
        $result = [];
        $locked = $rows->filter(fn ($r) => $r->weight_mode === 'locked' && $r->weight_percent !== null);
        foreach ($locked as $r) {
            $result[$r->id] = round((float) $r->weight_percent, 2);
        }

        $others = $rows->reject(fn ($r) => isset($result[$r->id]))->values();
        if ($others->isEmpty()) {
            return $result;
        }

        $remainingCents = (int) max(0, round((100 - array_sum($result)) * 100));

        $unitRaw = $others->filter(fn ($r) => $r->weight_mode === 'by_units' && (float) $r->weight_percent > 0)
            ->mapWithKeys(fn ($r) => [$r->id => (float) $r->weight_percent]);
        $avg = $unitRaw->isNotEmpty() ? $unitRaw->avg() : 1.0;

        $shares = $others->mapWithKeys(fn ($r) => [$r->id => $unitRaw->get($r->id, $avg)]);
        $totalShare = (float) $shares->sum();

        $cents = [];
        $assigned = 0;
        foreach ($others as $r) {
            $cents[$r->id] = (int) round($remainingCents * $shares[$r->id] / $totalShare);
            $assigned += $cents[$r->id];
        }
        // Put the rounding difference on the last row so the pool lands exactly on its target.
        $lastId = $others->last()->id;
        $cents[$lastId] = max(0, $cents[$lastId] + ($remainingCents - $assigned));

        foreach ($cents as $id => $c) {
            $result[$id] = round($c / 100, 2);
        }

        return $result;
    }

    /** Sum of locked weights in a set of rows (what a manual weight must fit under 100 with). */
    public static function lockedTotal(Collection $rows): float
    {
        return (float) $rows->filter(fn ($r) => $r->weight_mode === 'locked' && $r->weight_percent !== null)->sum('weight_percent');
    }

    /**
     * What a pool would look like with one function added (id -1, automatic weight) or removed.
     *
     * @return array{rows: array<int, array{id:int,label:string,before:?float,after:?float,is_target:bool}>, total: float}
     */
    public static function preview(int $userId, string $type, ?int $removeId, ?string $newLabel): array
    {
        $rows = static::poolRows($userId, $type);
        $before = $rows->mapWithKeys(fn ($r) => [$r->id => $r->weight_percent === null ? null : (float) $r->weight_percent]);

        $remaining = $rows->reject(fn ($r) => $r->id === $removeId)->values();
        if ($newLabel !== null) {
            $new = new EmployeeFunction(['function_type' => $type, 'label' => $newLabel, 'weight_mode' => 'auto', 'weight_percent' => null]);
            $new->id = -1;
            $remaining->push($new);
        }

        $after = static::compute($remaining);
        $out = $remaining->map(fn ($r) => [
            'id' => $r->id,
            'label' => $r->label,
            'before' => $before[$r->id] ?? null,
            'after' => $after[$r->id] ?? null,
            'is_target' => $r->id === -1,
        ])->all();

        if ($removeId !== null && ($gone = $rows->firstWhere('id', $removeId))) {
            array_unshift($out, ['id' => $gone->id, 'label' => $gone->label, 'before' => $before[$gone->id] ?? null, 'after' => null, 'is_target' => true]);
        }

        return ['rows' => $out, 'total' => round((float) array_sum($after), 2)];
    }
}
