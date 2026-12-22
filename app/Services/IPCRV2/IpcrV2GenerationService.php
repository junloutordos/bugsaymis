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

        if ($blocker = $this->generationBlocker($user, $coreFunctions, $supportFunctions)) {
            throw ValidationException::withMessages($blocker);
        }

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

    /** What "Generate Targets" would find for this period, so the page can say so before the click. */
    public function readiness(User $user, IPCRRatingPeriod $period): array
    {
        $core = $this->functionsForPeriod($user->id, $period)->core()->get();
        $support = $this->functionsForPeriod($user->id, $period)->support()->get();
        $blocker = $this->generationBlocker($user, $core, $support);

        return [
            'core' => $core->count(),
            'support' => $support->count(),
            'blocker' => match (array_key_first($blocker ?? [])) {
                'campus_director' => $blocker['campus_director'],
                'employee_function' => 'No functions are set up for you for this period yet. Ask HR or your supervisor to add them.',
                'weight_percent' => 'Your core function weights add up to ' . (float) $core->sum('weight_percent') . '%, not 100%. Ask HR or your supervisor to fix them.',
                default => null,
            },
        ];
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
        if ($addedPlanItems) {
            $record->unsetRelation('coreItems')->unsetRelation('supportItems');
            $record->load(['coreItems', 'supportItems']);
        }

        // Support weights only exist on records that already carry them (generated after Support weights shipped).
        // An older record keeps its plain Support average for good, so no number that was already rated moves.
        $supportWeighted = $record->supportItems->every(fn ($i) => $i->weight_percent !== null);

        // Functions added or removed mid-period — including after the targets are approved — are counted: the live
        // weights (already re-shared by FunctionWeightBalancer) are pushed onto the existing items so each pool totals
        // 100 again. Before approval the weights also follow every plain edit.
        $structural = $pruned > 0 || $addedPlanItems > 0 || $newCoreFunctions->isNotEmpty() || $newSupportFunctions->isNotEmpty();
        $editable = in_array($record->status, self::TARGET_EDITABLE_STATUSES, true);
        if (($record->isMutable() && ($structural || $editable)) || $newCoreFunctions->isNotEmpty()) {
            $this->refreshCoreWeights($record);
            if ($supportWeighted) {
                $this->refreshSupportWeights($record);
            }
            $record->unsetRelation('coreItems')->unsetRelation('supportItems');
            $record->load(['coreItems', 'supportItems']);
        }

        if ($newCoreFunctions->isEmpty() && $newSupportFunctions->isEmpty()) {
            return $pruned + $addedPlanItems;
        }

        if ($newCoreFunctions->isNotEmpty()) {
            $totalWeight = (float) $record->coreItems->sum('weight_percent') + (float) $newCoreFunctions->sum('weight_percent');
            if (abs($totalWeight - 100) > 0.5) {
                throw ValidationException::withMessages([
                    'weight_percent' => "Adding these Core Function(s) would make the weights sum to {$totalWeight}%, not 100%. Fix the weights on the Employee Functions tab before syncing.",
                ]);
            }
        }

        return DB::transaction(function () use ($record, $newCoreFunctions, $newSupportFunctions, $pruned, $supportWeighted) {
            foreach ($newCoreFunctions as $function) {
                $this->createCoreItemsForFunction($record, $function);
            }

            foreach ($newSupportFunctions as $function) {
                $this->createSupportItemsForFunction($record, $function, $supportWeighted);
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

    /** Re-applies live weights to a record's existing items (used when a function is removed outside a sync). */
    public function refreshWeights(IpcrV2Record $record): void
    {
        if (! $record->isMutable()) {
            return;
        }
        $record->load(['coreItems', 'supportItems']);
        $supportWeighted = $record->supportItems->every(fn ($i) => $i->weight_percent !== null);
        $this->refreshCoreWeights($record);
        if ($supportWeighted) {
            $this->refreshSupportWeights($record);
        }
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
                // A plan SWAPPED for another (same count, different plan) leaves the item on the old text. While the
                // targets are still editable, untouched items take the plans that have no item yet, one to one.
                if ($function) {
                    $added += $this->repointStaleIndicators($record, $existing, $function);
                }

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
                    $attrs = ['employee_function_id' => $function->id, 'label' => $function->label, 'output_outcome' => $function->output_outcome, 'success_indicator' => $plan->success_indicator, 'work_distribution_plan_id' => $plan->id];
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
     * Gives untouched items whose indicator matches none of the function's current plans the text of a plan that
     * has no item yet (one to one). Editable records only, and never an item carrying a target, accomplishment,
     * MOV or any rating. Returns how many items were repointed.
     */
    private function repointStaleIndicators(IpcrV2Record $record, $items, EmployeeFunction $function): int
    {
        if (! in_array($record->status, self::TARGET_EDITABLE_STATUSES, true)) {
            return 0;
        }

        $planTexts = $function->workDistributionPlans->pluck('success_indicator')->filter()->values();
        $itemTexts = $items->pluck('success_indicator')->all();
        $missing = $planTexts->reject(fn ($t) => in_array($t, $itemTexts, true))->values();
        if ($missing->isEmpty()) {
            return 0;
        }

        $touchedFields = ['target', 'actual_accomplishment', 'mov_link', 'quality_rating', 'efficiency_rating', 'timeliness_rating',
            'self_quality_rating', 'self_efficiency_rating', 'self_timeliness_rating'];
        $stale = $items->filter(fn ($i) => ! in_array($i->success_indicator, $planTexts->all(), true)
            && collect($touchedFields)->every(fn ($f) => $i->{$f} === null || $i->{$f} === ''));

        $n = 0;
        foreach ($stale as $item) {
            if ($missing->isEmpty()) {
                break;
            }
            $text = $missing->shift();
            $item->update([
                'success_indicator' => $text,
                'work_distribution_plan_id' => $function->workDistributionPlans->firstWhere('success_indicator', $text)?->id,
            ]);
            $n++;
        }

        return $n;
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
                'work_distribution_plan_id' => $plan->id,
            ]);
        }
    }

    /**
     * Same one-item-per-tagged-plan materialization as core items, minus
     * weight (Support Functions carry none).
     */
    private function createSupportItemsForFunction(IpcrV2Record $record, EmployeeFunction $function, bool $weighted = true): void
    {
        $plans = $function->workDistributionPlans;
        $weight = $weighted ? $function->weight_percent : null;

        if ($plans->isEmpty()) {
            $record->supportItems()->create([
                'employee_function_id' => $function->id,
                'label' => $function->label,
                'output_outcome' => $function->output_outcome,
                'weight_percent' => $weight,
            ]);

            return;
        }

        $splitWeight = $weight !== null
            ? round((float) $weight / $plans->count(), 2)
            : null;

        foreach ($plans as $plan) {
            $record->supportItems()->create([
                'employee_function_id' => $function->id,
                'label' => $function->label,
                'output_outcome' => $function->output_outcome,
                'weight_percent' => $splitWeight,
                'success_indicator' => $plan->success_indicator,
                'work_distribution_plan_id' => $plan->id,
            ]);
        }
    }

    /** Why targets cannot be generated, as [field => message], or null when they can. */
    private function generationBlocker(User $user, $coreFunctions, $supportFunctions): ?array
    {
        if ($user->hasRole('OCD')) {
            return ['campus_director' => 'The Campus Director has no IPCR; the OPCR covers the Director.'];
        }

        if ($coreFunctions->isEmpty() && $supportFunctions->isEmpty()) {
            return ['employee_function' => 'No functions are synced for this employee yet — sync Employee Functions first.'];
        }

        $sum = (float) $coreFunctions->sum('weight_percent');
        if ($coreFunctions->isNotEmpty() && abs($sum - 100) > 0.5) {
            return ['weight_percent' => "This employee's Core Function weights sum to {$sum}%, not 100%. Fix the weights on the Employee Functions tab before generating targets."];
        }

        return null;
    }
}
