<?php

namespace App\Services;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionSyncDismissal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one place a function is added to or removed from an employee. The Employee Functions page and an approved
 * function request both go through here, so what a "remove" or "add" means cannot drift between them.
 */
class EmployeeFunctionMutator
{
    /**
     * @param  array{function_type:string,label:string,output_outcome:?string,weight_percent:mixed,weight_mode:string}  $attrs
     * @param  array<int,int>  $planIds
     */
    public function create(User $employee, int $actorId, array $attrs, array $planIds): EmployeeFunction
    {
        return DB::transaction(function () use ($employee, $actorId, $attrs, $planIds) {
            $function = EmployeeFunction::create([
                'user_id' => $employee->id,
                'function_type' => $attrs['function_type'],
                'source_type' => $planIds ? EmployeeFunction::SOURCE_WDP : EmployeeFunction::SOURCE_MANUAL,
                'label' => $attrs['label'],
                'output_outcome' => $attrs['output_outcome'] ?? null,
                'weight_percent' => $attrs['weight_percent'],
                'weight_mode' => $attrs['weight_mode'],
                'created_by' => $actorId,
            ]);
            $function->workDistributionPlans()->sync($planIds);
            FunctionWeightBalancer::rebalance($employee->id);

            return $function;
        });
    }

    public function delete(EmployeeFunction $function): void
    {
        // A synced row (Faculty Loading / committee) must not come back on the next re-sync, and neither must a
        // row applied from the Functions catalogue: remember the dismissal BEFORE deleting.
        if ($function->source_type === EmployeeFunction::SOURCE_LOAD_ASSIGNMENT && $function->sync_source_key) {
            EmployeeFunctionSyncDismissal::firstOrCreate([
                'user_id' => $function->user_id,
                'sync_source_key' => $function->sync_source_key,
            ]);
        }

        if ($function->catalog_id) {
            EmployeeFunctionSyncDismissal::firstOrCreate([
                'user_id' => $function->user_id,
                'sync_source_key' => FunctionCatalogService::dismissalKey($function->catalog_id),
            ]);
        }

        // Pruning any orphaned IPCR V2 item is handled centrally by EmployeeFunction's own `deleted` event.
        $function->delete();
    }
}
