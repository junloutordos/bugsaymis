<?php

namespace App\Services;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionCatalog;
use App\Models\EmployeeFunctionSyncDismissal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Applies a function catalogue entry to the employees its targeting rules match
 * (within the caller's scope). Applying copies the entry into ordinary employee_functions rows, so
 * IPCR V2 and the Faculty Loading sync need no changes. Core entries are Non-Teaching only (the
 * Designation sync owns Teaching staff's Core functions); Support entries can also target Teaching
 * staff via `applies_to`. A row the employee already has with the same type and label (for example
 * one synced from Faculty Loading) is skipped, never duplicated.
 */
class FunctionCatalogService
{
    public function __construct(private EmployeeFunctionAccess $access) {}

    public static function dismissalKey(int $catalogId): string
    {
        return 'catalog:' . $catalogId;
    }

    /** Employees the entry would reach for this caller. */
    public function targets(EmployeeFunctionCatalog $catalog, User $actor): Collection
    {
        $appliesTo = $catalog->effectiveAppliesTo();
        $allowed = EmployeeFunctionCatalog::categoriesFor($appliesTo);
        $categories = array_values(array_intersect($catalog->emp_categories ?: $allowed, $allowed));

        return $this->access->scopedQuery($actor)
            ->whereIn('emp_category', $categories)
            // A Non-Teaching entry never reaches faculty, even one tagged with a non-teaching category by mistake.
            ->when($appliesTo === EmployeeFunctionCatalog::APPLIES_NON_TEACHING, fn ($q) => $q
                ->whereNull('academic_unit_id')
                ->whereDoesntHave('roles', fn (Builder $r) => $r->where('name', 'Faculty')))
            ->when($catalog->positions, fn ($q, $v) => $q->whereIn('position', $v))
            ->when($catalog->office_ids, fn ($q, $v) => $q->whereIn('office_id', $v))
            ->when($catalog->division_ids, fn ($q, $v) => $q->whereIn('division_id', $v))
            ->orderBy('users.name')
            ->get();
    }

    /** @return array{add:int,updated:int,skipped:int,blocked:array,warnings:array} */
    public function preview(EmployeeFunctionCatalog $catalog, User $actor): array
    {
        return $this->run($catalog, $actor, false);
    }

    /** @return array{created:int,add:int,updated:int,skipped:int,blocked:array,warnings:array} */
    public function apply(EmployeeFunctionCatalog $catalog, User $actor): array
    {
        return DB::transaction(fn () => $this->run($catalog, $actor, true));
    }

    private function run(EmployeeFunctionCatalog $catalog, User $actor, bool $write): array
    {
        $targets = $this->targets($catalog, $actor);
        $result = ['created' => 0, 'add' => 0, 'updated' => 0, 'skipped' => 0, 'blocked' => [], 'warnings' => []];
        $isCore = $catalog->function_type === EmployeeFunction::TYPE_CORE;
        $planIds = $catalog->plans()->pluck('work_distribution_plans.id')->all();
        $key = self::dismissalKey($catalog->id);

        $existing = EmployeeFunction::whereIn('user_id', $targets->pluck('id'))->get()->groupBy('user_id');
        $dismissed = EmployeeFunctionSyncDismissal::where('sync_source_key', $key)->pluck('user_id')->flip();

        foreach ($targets as $user) {
            $rows = $existing->get($user->id, collect());
            $own = $rows->firstWhere('catalog_id', $catalog->id);

            if ($own) {
                if ($write) {
                    $own->update(['label' => $catalog->label, 'output_outcome' => $catalog->output_outcome]);
                    $own->workDistributionPlans()->sync($planIds);
                }
                $result['updated']++;
                continue;
            }

            $duplicate = $rows->first(fn ($r) => $r->function_type === $catalog->function_type
                && mb_strtolower($r->label) === mb_strtolower($catalog->label));
            if ($duplicate || $dismissed->has($user->id)) {
                $result['skipped']++;
                continue;
            }

            if ($isCore) {
                $total = (float) $rows->where('function_type', EmployeeFunction::TYPE_CORE)->sum('weight_percent')
                    + (float) $catalog->default_weight_percent;
                $entry = ['user_id' => $user->id, 'name' => $user->name, 'core_total' => round($total, 2)];
                if ($total > 100.0) {
                    $result['blocked'][] = $entry;
                    continue;
                }
                if (abs($total - 100.0) >= 0.005) {
                    $result['warnings'][] = $entry;
                }
            }

            $result['add']++;
            if ($write) {
                $function = EmployeeFunction::create([
                    'user_id' => $user->id,
                    'function_type' => $catalog->function_type,
                    'source_type' => $planIds ? EmployeeFunction::SOURCE_WDP : EmployeeFunction::SOURCE_MANUAL,
                    'label' => $catalog->label,
                    'output_outcome' => $catalog->output_outcome,
                    'weight_percent' => $isCore ? $catalog->default_weight_percent : null,
                    'weight_mode' => $isCore ? 'locked' : 'auto',
                    'catalog_id' => $catalog->id,
                    'created_by' => $actor->id,
                ]);
                $function->workDistributionPlans()->sync($planIds);
                \App\Services\FunctionWeightBalancer::rebalance($user->id);
                $result['created']++;
            }
        }

        return $result;
    }
}
