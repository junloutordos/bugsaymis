<?php

namespace App\Services\IPCRV2;

use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IpcrV2GenerationService
{
    public function __construct(
        private IpcrV2WorkflowService $workflow = new IpcrV2WorkflowService()
    ) {}

    public function generateTargets(User $user, IPCRRatingPeriod $period): IpcrV2Record
    {
        $this->workflow->assertPeriodAcceptsNewTargets($period);
        $this->workflow->assertNoDuplicateForPeriod($user->id, $period->id);

        $coreFunctions = $this->functionsForPeriod($user->id, $period)->core()->with('workDistributionPlans:id,success_indicator')->get();
        $supportFunctions = $this->functionsForPeriod($user->id, $period)->support()->with('workDistributionPlans:id,success_indicator')->get();

        if ($coreFunctions->isEmpty() && $supportFunctions->isEmpty()) {
            throw ValidationException::withMessages([
                'employee_function' => 'No functions are synced for this employee yet — sync Employee Functions first.',
            ]);
        }

        $this->assertCoreWeightsSumTo100($coreFunctions);

        return DB::transaction(function () use ($user, $period, $coreFunctions, $supportFunctions) {
            $record = IpcrV2Record::create([
                'user_id' => $user->id,
                'rating_period_id' => $period->id,
            ]);

            foreach ($coreFunctions as $function) {
                $this->createCoreItemsForFunction($record, $function);
            }

            foreach ($supportFunctions as $function) {
                $this->createSupportItemsForFunction($record, $function);
            }

            return $record->fresh(['coreItems', 'supportItems']);
        });
    }

    /**
     * Add any core/support EmployeeFunction rows created after the record was
     * generated (or last synced) as new items — never touches items that
     * already exist, so frozen labels and any target/actual_accomplishment
     * already filled in are left untouched.
     */
    public function syncNewFunctions(IpcrV2Record $record): int
    {
        $pruned = $this->pruneOrphanedItems($record);

        $record->loadMissing(['coreItems', 'supportItems']);

        // Unlike label (deliberately frozen — see
        // test_frozen_label_survives_a_later_employee_function_edit),
        // output_outcome has no "already reviewed this exact wording"
        // concern the same way a Function's Label does — it's a
        // supporting Output/Outcomes column, not the item's own identity
        // — so it's refreshed from the live EmployeeFunction on every
        // sync, unconditionally (not gated behind "are there new
        // functions to add," unlike the weight refresh below, since a
        // Core/Support Function edit with no new function added is
        // exactly the case a user hits when they just fill in a
        // statement after already generating targets).
        $this->refreshOutputOutcome($record->coreItems);
        $this->refreshOutputOutcome($record->supportItems);

        $existingCoreFunctionIds = $record->coreItems->pluck('employee_function_id')->all();
        $existingSupportFunctionIds = $record->supportItems->pluck('employee_function_id')->all();

        $record->loadMissing('period');
        $newCoreFunctions = $this->functionsForPeriod($record->user_id, $record->period)->core()
            ->whereNotIn('id', $existingCoreFunctionIds)->with('workDistributionPlans:id,success_indicator')->get();
        $newSupportFunctions = $this->functionsForPeriod($record->user_id, $record->period)->support()
            ->whereNotIn('id', $existingSupportFunctionIds)->with('workDistributionPlans:id,success_indicator')->get();

        // Work-distribution plans tagged AFTER an item was created get their own item (never removes or edits one).
        $addedPlanItems = $record->isMutable() ? $this->addItemsForNewlyTaggedPlans($record) : 0;

        if ($newCoreFunctions->isEmpty() && $newSupportFunctions->isEmpty()) {
            // Core weights are a snapshot. While the supervisor has not yet approved the targets the weights are still
            // being negotiated, so keep them in step with the live Employee Functions; after approval they stay frozen.
            if ($record->isMutable() && in_array($record->status, self::TARGET_EDITABLE_STATUSES, true)) {
                $this->refreshCoreWeights($record);
                $this->refreshSupportWeights($record);
            }

            return $pruned + $addedPlanItems;
        }

        // Existing core items' weight_percent is a snapshot taken at
        // generation/last-sync time — EmployeeFunctionSyncService
        // re-normalizes EVERY core EmployeeFunction's weight against the
        // user's current total unit pool whenever it runs (e.g. adding a
        // new load-bearing committee assignment shrinks teaching load's
        // share to make room), but that re-normalization never propagates
        // to already-materialized ipcr_v2_core_items rows on its own.
        // Refresh them from their live EmployeeFunction here, BEFORE
        // summing for the 100% check below — otherwise this check compares
        // stale pre-resync weights against the freshly-computed new
        // function(s) and false-positives well past 100%.
        if ($newCoreFunctions->isNotEmpty() && $record->coreItems->isNotEmpty()) {
            $liveWeightByFunctionId = EmployeeFunction::whereIn('id', $record->coreItems->pluck('employee_function_id'))
                ->pluck('weight_percent', 'id');

            // A function tagged to N plans materialized into N items with
            // the function's weight split evenly (createCoreItemsForFunction)
            // — mirror that same split here, keyed by how many of THIS
            // function's items already exist on the record, not the
            // function's raw weight_percent alone.
            foreach ($record->coreItems->groupBy('employee_function_id') as $functionId => $items) {
                $liveWeight = $liveWeightByFunctionId->get($functionId);
                if ($liveWeight === null) {
                    continue;
                }

                $splitWeight = round((float) $liveWeight / $items->count(), 2);
                foreach ($items as $item) {
                    if ((float) $splitWeight !== (float) $item->weight_percent) {
                        $item->update(['weight_percent' => $splitWeight]);
                    }
                }
            }

            $record->unsetRelation('coreItems');
            $record->load('coreItems');
        }

        if ($newCoreFunctions->isNotEmpty()) {
            $totalWeight = (float) $record->coreItems->sum('weight_percent') + (float) $newCoreFunctions->sum('weight_percent');
            if (abs($totalWeight - 100) > 0.5) {
                throw ValidationException::withMessages([
                    'weight_percent' => "Adding these Core Function(s) would make the weights sum to {$totalWeight}%, not 100%. Fix the weights on the Employee Functions tab before syncing.",
                ]);
            }
        }

        return DB::transaction(function () use ($record, $newCoreFunctions, $newSupportFunctions, $pruned) {
            foreach ($newCoreFunctions as $function) {
                $this->createCoreItemsForFunction($record, $function);
            }

            foreach ($newSupportFunctions as $function) {
                $this->createSupportItemsForFunction($record, $function);
            }

            return $pruned + $newCoreFunctions->count() + $newSupportFunctions->count();
        });
    }

    private const TARGET_EDITABLE_STATUSES = ['New Target', 'For Review', 'Returned for Revision'];

    /** The employee's functions that belong to this rating period (evergreen/manual ones + those of its academic terms). */
    private function functionsForPeriod(int $userId, ?\App\Models\IPCRRatingPeriod $period)
    {
        $query = EmployeeFunction::where('user_id', $userId);
        $termIds = $period ? $period->termIds() : [];

        // No dates / no overlapping term: keep the old behaviour rather than hide everything.
        if ($termIds) {
            $query->where(fn ($q) => $q->whereNull('academic_term_id')->orWhereIn('academic_term_id', $termIds));
        }

        return $query;
    }

    /** Re-applies each Core function's live weight (split across its plan items) to the materialized core items. */
    private function refreshCoreWeights(IpcrV2Record $record): void
    {
        if ($record->coreItems->isEmpty()) {
            return;
        }

        $live = EmployeeFunction::whereIn('id', $record->coreItems->pluck('employee_function_id')->filter())->pluck('weight_percent', 'id');
        foreach ($record->coreItems->groupBy('employee_function_id') as $functionId => $items) {
            $weight = $live->get($functionId);
            if ($weight === null) {
                continue;
            }
            $split = round((float) $weight / $items->count(), 2);
            foreach ($items as $item) {
                if ((float) $split !== (float) $item->weight_percent) {
                    $item->update(['weight_percent' => $split]);
                }
            }
        }
        $record->unsetRelation('coreItems');
    }

    /** Same snapshot refresh for Support items (a function's weight split across its plan items). */
    private function refreshSupportWeights(IpcrV2Record $record): void
    {
        if ($record->supportItems->isEmpty()) {
            return;
        }

        $live = EmployeeFunction::whereIn('id', $record->supportItems->pluck('employee_function_id')->filter())->pluck('weight_percent', 'id');
        foreach ($record->supportItems->groupBy('employee_function_id') as $functionId => $items) {
            $weight = $live->get($functionId);
            if ($weight === null) {
                continue;
            }
            $split = round((float) $weight / $items->count(), 2);
            foreach ($items as $item) {
                if ((float) $split !== (float) $item->weight_percent) {
                    $item->update(['weight_percent' => $split]);
                }
            }
        }
        $record->unsetRelation('supportItems');
    }

    /** One item per plan tagged on a function that already has items but not yet one for that plan. */
    private function addItemsForNewlyTaggedPlans(IpcrV2Record $record): int
    {
        $added = 0;
        foreach (['core' => $record->coreItems, 'support' => $record->supportItems] as $kind => $items) {
            $byFunction = $items->whereNotNull('employee_function_id')->groupBy('employee_function_id');
            if ($byFunction->isEmpty()) {
                continue;
            }
            $functions = EmployeeFunction::with('workDistributionPlans:id,success_indicator')->whereIn('id', $byFunction->keys())->get()->keyBy('id');
            foreach ($byFunction as $functionId => $existing) {
                $function = $functions->get($functionId);
                // Only when the function now has MORE plans than items — matching by indicator text alone would add
                // duplicates whenever a plan's wording was merely edited.
                if (! $function || $function->workDistributionPlans->count() <= $existing->count()) {
                    continue;
                }
                // A function with a single plan-less item keeps it (its target may already be approved); only add for plans
                // that have no item of their own.
                $have = $existing->pluck('success_indicator')->filter()->all();
                foreach ($function->workDistributionPlans as $plan) {
                    if (in_array($plan->success_indicator, $have, true)) {
                        continue;
                    }
                    if ($existing->count() === 1 && $existing->first()->success_indicator === null && $function->workDistributionPlans->count() === 1) {
                        continue;
                    }
                    $attrs = ['employee_function_id' => $function->id, 'label' => $function->label, 'output_outcome' => $function->output_outcome, 'success_indicator' => $plan->success_indicator];
                    $kind === 'core'
                        ? $record->coreItems()->create($attrs + ['weight_percent' => null])
                        : $record->supportItems()->create($attrs);
                    $added++;
                }
            }
        }
        if ($added) {
            $record->unsetRelation('coreItems');
            $record->unsetRelation('supportItems');
            $record->load(['coreItems', 'supportItems']);
        }

        return $added;
    }

    /**
     * Refreshes output_outcome on already-materialized items from their
     * live EmployeeFunction (or, for WDP-tagged rows, that function's own
     * output_outcome — the statement describes the Function/Designation
     * as a whole, not the individual plan, so every row sharing a
     * function_id gets the same refreshed value). A function whose
     * output_outcome was cleared back to null also clears it here — sync
     * always reflects the function's current state, matching the
     * weight_percent refresh's own semantics.
     *
     * @param \Illuminate\Support\Collection<int, \App\Models\IPCRV2\IpcrV2CoreItem|\App\Models\IPCRV2\IpcrV2SupportItem> $items
     */
    private function refreshOutputOutcome($items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $liveOutputOutcomeByFunctionId = EmployeeFunction::whereIn('id', $items->pluck('employee_function_id')->filter())
            ->pluck('output_outcome', 'id');

        foreach ($items as $item) {
            if ($item->employee_function_id === null) {
                continue;
            }

            $liveOutputOutcome = $liveOutputOutcomeByFunctionId->get($item->employee_function_id);
            if ($liveOutputOutcome !== $item->output_outcome) {
                $item->update(['output_outcome' => $liveOutputOutcome]);
            }
        }
    }

    /**
     * Removes core/support items whose backing EmployeeFunction was
     * deleted (employee_function_id nulled by the FK's nullOnDelete —
     * EmployeeFunctionController::destroy() and committee-cascade cleanup
     * both leave the item itself in place, on purpose, for anything
     * already rated). Only prunes when the record is still mutable AND
     * the item has no real accomplishment data logged yet — never
     * silently drops rated/logged work, matching the same rule
     * EmployeeFunctionSyncService's own cleanup already follows. Called
     * at the start of every syncNewFunctions() run so "Sync from Employee
     * Functions" both adds new functions and removes stale orphans in one
     * action, instead of only ever adding.
     */
    private function pruneOrphanedItems(IpcrV2Record $record): int
    {
        if (! $record->isMutable()) {
            return 0;
        }

        $prunedCore = $record->coreItems()
            ->whereNull('employee_function_id')
            ->where(fn ($q) => $q->whereNull('actual_accomplishment')->orWhere('actual_accomplishment', ''))
            ->delete();

        $prunedSupport = $record->supportItems()
            ->whereNull('employee_function_id')
            ->where(fn ($q) => $q->whereNull('actual_accomplishment')->orWhere('actual_accomplishment', ''))
            ->delete();

        return $prunedCore + $prunedSupport;
    }

    /**
     * A function tagged to N Work Distribution Plans materializes into N
     * independently-ratable items — one per plan, each with that plan's own
     * success_indicator and its own Target/Actual Accomplishment/ratings —
     * rather than one item with every plan's text joined together. Weight
     * is split evenly across the N items so the sum of their weights still
     * equals the function's own weight (IpcrV2RatingService's weighted
     * average is otherwise skewed — duplicating the full weight on every
     * materialized row would overweight a multi-tagged function relative
     * to others). An untagged function still gets exactly one item, which
     * IpcrV2CoreItemsTable renders with the fixed CSC teaching rubric.
     */
    private function createCoreItemsForFunction(IpcrV2Record $record, EmployeeFunction $function): void
    {
        $plans = $function->workDistributionPlans;

        if ($plans->isEmpty()) {
            $record->coreItems()->create([
                'employee_function_id' => $function->id,
                'label' => $function->label,
                'output_outcome' => $function->output_outcome,
                'weight_percent' => $function->weight_percent,
            ]);

            return;
        }

        $splitWeight = $function->weight_percent !== null
            ? round((float) $function->weight_percent / $plans->count(), 2)
            : null;

        foreach ($plans as $plan) {
            $record->coreItems()->create([
                'employee_function_id' => $function->id,
                'label' => $function->label,
                'output_outcome' => $function->output_outcome,
                'weight_percent' => $splitWeight,
                'success_indicator' => $plan->success_indicator,
            ]);
        }
    }

    /**
     * Same one-item-per-tagged-plan materialization as core items, minus
     * weight (Support Functions carry none).
     */
    private function createSupportItemsForFunction(IpcrV2Record $record, EmployeeFunction $function): void
    {
        $plans = $function->workDistributionPlans;

        if ($plans->isEmpty()) {
            $record->supportItems()->create([
                'employee_function_id' => $function->id,
                'label' => $function->label,
                'output_outcome' => $function->output_outcome,
                'weight_percent' => $function->weight_percent,
            ]);

            return;
        }

        $splitWeight = $function->weight_percent !== null
            ? round((float) $function->weight_percent / $plans->count(), 2)
            : null;

        foreach ($plans as $plan) {
            $record->supportItems()->create([
                'employee_function_id' => $function->id,
                'label' => $function->label,
                'output_outcome' => $function->output_outcome,
                'weight_percent' => $splitWeight,
                'success_indicator' => $plan->success_indicator,
            ]);
        }
    }

    private function assertCoreWeightsSumTo100($coreFunctions): void
    {
        if ($coreFunctions->isEmpty()) {
            return;
        }

        $sum = (float) $coreFunctions->sum('weight_percent');
        if (abs($sum - 100) > 0.5) {
            throw ValidationException::withMessages([
                'weight_percent' => "This employee's Core Function weights sum to {$sum}%, not 100%. Fix the weights on the Employee Functions tab before generating targets.",
            ]);
        }
    }
}
