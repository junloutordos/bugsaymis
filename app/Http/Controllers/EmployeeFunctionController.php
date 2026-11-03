<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\EmployeeFunctionAccess;
use App\Services\EmployeeFunctionScopeResolver;
use App\Services\EmployeeFunctionSyncService;
use App\Services\FunctionWeightBalancer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EmployeeFunctionController extends Controller
{
    public function __construct(private EmployeeFunctionAccess $access) {}

    /** 403 unless the caller may manage this employee's functions (HR: anyone; heads: own scope, never self). */
    private function authorizeTarget(Request $request, User $user): void
    {
        abort_unless($this->access->canManage($request->user(), $user), 403, 'This employee is outside your scope.');
    }

    /** Route-name prefix for the page: PM routes for heads, legacy HR routes otherwise. */
    private function routePrefix(Request $request): string
    {
        return str_starts_with((string) $request->route()?->getName(), 'pm-employee-functions.')
            ? 'pm-employee-functions'
            : 'employee-functions';
    }

    /** Restrict a resolved employee collection to the caller's scope. */
    private function inScope(Request $request, $employees)
    {
        $ids = $this->access->employeeIdsFor($request->user());

        return $ids === null ? $employees : $employees->whereIn('id', $ids->all())->values();
    }

    public function index(Request $request, User $user)
    {
        $this->authorizeTarget($request, $user);

        $currentYear = IPCRRatingPeriod::current()->value('year') ?? (int) now()->format('Y');

        $prefix = $this->routePrefix($request);

        return Inertia::render('Users/EmployeeFunctions', [
            'routePrefix' => $prefix,
            'backUrl' => $prefix === 'pm-employee-functions' ? route('pm-employee-functions.index') : route('users.index'),
            'employee' => $user->only('id', 'name', 'position'),
            'functions' => $this->functionsWithPoolFlag($user),
            'pools' => $this->poolSummary($user),
            'isFaculty' => $user->hasRole('Faculty') || (bool) $user->academic_unit_id,
            'workDistributionPlans' => WorkDistributionPlan::forFiscalYear($currentYear)
                ->select('id', 'success_indicator')
                ->orderBy('success_indicator')
                ->get(),
            'scopeOptions' => [
                'roles' => Role::select('id', 'name')->orderBy('name')->get(),
                'offices' => Office::select('id', 'name')->orderBy('name')->get(),
                'divisions' => Division::select('id', 'division_name as name')->orderBy('division_name')->get(),
                'positions' => User::employees()->where('status', '<>', 'inactive')
                    ->whereNotNull('position')->where('position', '<>', '')
                    ->distinct()->orderBy('position')->pluck('position'),
                'empCategories' => ['Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching', 'COS Non Teaching'],
                'allEmployees' => $this->access->scopedQuery($request->user())
                    ->select('users.id', 'users.name', 'users.position')->orderBy('users.name')->get(),
            ],
        ]);
    }

    /** The employee's functions, each flagged with whether it counts in the current 100% pools. */
    private function functionsWithPoolFlag(User $user)
    {
        $inPool = collect([EmployeeFunction::TYPE_CORE, EmployeeFunction::TYPE_SUPPORT])
            ->flatMap(fn ($type) => FunctionWeightBalancer::poolRows($user->id, $type)->pluck('id'))
            ->flip();

        return $user->employeeFunctions()->with('workDistributionPlans:id,success_indicator')->get()
            ->each(fn ($f) => $f->setAttribute('in_pool', $inPool->has($f->id)));
    }

    /** @return array<string, array{total: float, count: int, locked: float}> */
    private function poolSummary(User $user): array
    {
        $out = [];
        foreach ([EmployeeFunction::TYPE_CORE, EmployeeFunction::TYPE_SUPPORT] as $type) {
            $rows = FunctionWeightBalancer::poolRows($user->id, $type);
            $out[$type] = [
                'total' => round((float) $rows->sum('weight_percent'), 2),
                'count' => $rows->count(),
                'locked' => round(FunctionWeightBalancer::lockedTotal($rows), 2),
            ];
        }

        return $out;
    }

    /**
     * Shared weight rules. A typed-in weight makes the row `locked`; otherwise it is `auto` (or keeps `by_units`).
     * A request that does not say which mode it wants keeps the row's current mode, so a Fixed weight is never
     * silently handed back to the automatic split by an edit. Locked weights in one pool may not add up to more than 100.
     *
     * @return array{weight_mode: string, weight_percent: ?float}
     */
    private function resolveWeight(Request $request, User $user, string $type, ?EmployeeFunction $existing): array
    {
        $request->validate([
            'weight_mode' => 'nullable|in:auto,locked,by_units',
            'weight_percent' => 'nullable|numeric|min:0.01|max:100',
        ]);

        $modeSent = $request->filled('weight_mode');
        $mode = $modeSent ? $request->input('weight_mode') : ($existing?->weight_mode ?: 'auto');
        if ($mode === 'by_units' && $existing?->weight_mode !== 'by_units') {
            $mode = 'auto';
        }

        if ($mode === 'locked') {
            $weight = $request->input('weight_percent');
            if (! $modeSent && ($weight === null || $weight === '') && $existing?->weight_percent !== null) {
                $weight = $existing->weight_percent; // mode inherited from the row, so its weight is too
            }
            if ($weight === null || $weight === '') {
                throw \Illuminate\Validation\ValidationException::withMessages(['weight_percent' => 'Enter a weight, or switch to automatic split.']);
            }
            $others = FunctionWeightBalancer::poolRows($user->id, $type)->reject(fn ($r) => $existing && $r->id === $existing->id);
            $lockedElsewhere = FunctionWeightBalancer::lockedTotal($others);
            if ($lockedElsewhere + (float) $weight > 100.005) {
                $room = max(0, round(100 - $lockedElsewhere, 2));
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'weight_percent' => "Only {$room}% is left in this " . $type . ' pool after the other fixed weights.',
                ]);
            }

            return ['weight_mode' => 'locked', 'weight_percent' => (float) $weight];
        }

        return ['weight_mode' => $mode, 'weight_percent' => $mode === 'by_units' ? $existing?->weight_percent : null];
    }

    public function store(Request $request, User $user)
    {
        $this->authorizeTarget($request, $user);

        $data = $request->validate([
            'function_type' => 'required|in:core,support',
            'work_distribution_plan_ids' => 'nullable|array',
            'work_distribution_plan_ids.*' => 'exists:work_distribution_plans,id',
            'label' => 'required|string|max:255',
            'output_outcome' => 'nullable|string|max:1000',
        ]);

        $weight = $this->resolveWeight($request, $user, $data['function_type'], null);
        $planIds = $data['work_distribution_plan_ids'] ?? [];

        $function = DB::transaction(function () use ($request, $user, $data, $weight, $planIds) {
            $function = EmployeeFunction::create([
                'user_id' => $user->id,
                'function_type' => $data['function_type'],
                'source_type' => $planIds ? EmployeeFunction::SOURCE_WDP : EmployeeFunction::SOURCE_MANUAL,
                'label' => $data['label'],
                'output_outcome' => $data['output_outcome'] ?? null,
                'weight_percent' => $weight['weight_percent'],
                'weight_mode' => $weight['weight_mode'],
                'created_by' => $request->user()->id,
            ]);
            $function->workDistributionPlans()->sync($planIds);
            FunctionWeightBalancer::rebalance($user->id);

            return $function;
        });

        return back()->with('success', 'Function added. ' . $this->balanceNote($user, $function->function_type));
    }

    public function update(Request $request, User $user, EmployeeFunction $employeeFunction)
    {
        $this->authorizeTarget($request, $user);

        abort_if($employeeFunction->user_id !== $user->id, 404);

        $data = $request->validate([
            'label' => 'required|string|max:255',
            'output_outcome' => 'nullable|string|max:1000',
            'work_distribution_plan_ids' => 'nullable|array',
            'work_distribution_plan_ids.*' => 'exists:work_distribution_plans,id',
        ]);

        $weight = $this->resolveWeight($request, $user, $employeeFunction->function_type, $employeeFunction);
        $planIds = $data['work_distribution_plan_ids'] ?? [];

        DB::transaction(function () use ($employeeFunction, $data, $weight, $planIds, $user) {
            $employeeFunction->update([
                'label' => $data['label'],
                'output_outcome' => $data['output_outcome'] ?? null,
                'weight_percent' => $weight['weight_percent'],
                'weight_mode' => $weight['weight_mode'],
                // A synced row that is edited here stops being overwritten by the sync (its sync_source_key stays,
                // so the sync still recognises it and does not create a twin).
                'source_type' => $planIds ? EmployeeFunction::SOURCE_WDP : (
                    $employeeFunction->source_type === EmployeeFunction::SOURCE_LOAD_ASSIGNMENT
                        ? EmployeeFunction::SOURCE_LOAD_ASSIGNMENT
                        : EmployeeFunction::SOURCE_MANUAL
                ),
            ]);
            $employeeFunction->workDistributionPlans()->sync($planIds);
            FunctionWeightBalancer::rebalance($user->id);
        });

        return back()->with('success', 'Function updated. ' . $this->balanceNote($user, $employeeFunction->function_type));
    }

    /** Hands a typed-in weight back to the automatic split (synced faculty-loading rows go back to unit-based). */
    public function resetWeight(Request $request, User $user, EmployeeFunction $employeeFunction, EmployeeFunctionSyncService $service)
    {
        $this->authorizeTarget($request, $user);
        abort_if($employeeFunction->user_id !== $user->id, 404);

        $employeeFunction->update(['weight_mode' => 'auto', 'weight_percent' => null]);

        if ($employeeFunction->source_type === EmployeeFunction::SOURCE_LOAD_ASSIGNMENT) {
            $service->syncFromFacultyLoading($user); // restores unit-based weights and rebalances
        } else {
            FunctionWeightBalancer::rebalance($user->id);
        }

        return back()->with('success', 'Weight set back to automatic. ' . $this->balanceNote($user, $employeeFunction->function_type));
    }

    /** Live "what would happen" for the Add/Edit form — same calculation the save uses. */
    public function previewWeights(Request $request, User $user)
    {
        $this->authorizeTarget($request, $user);

        $data = $request->validate([
            'function_type' => 'required|in:core,support',
            'weight_mode' => 'nullable|in:auto,locked,by_units',
            'weight_percent' => 'nullable|numeric|min:0|max:100',
            'editing_id' => 'nullable|integer',
            'label' => 'nullable|string|max:255',
        ]);

        $rows = FunctionWeightBalancer::poolRows($user->id, $data['function_type']);
        $before = $rows->mapWithKeys(fn ($r) => [$r->id => $r->weight_percent === null ? null : (float) $r->weight_percent]);

        $mode = $data['weight_mode'] ?? 'auto';
        $editing = isset($data['editing_id']) ? $rows->firstWhere('id', $data['editing_id']) : null;
        if ($mode === 'by_units' && $editing?->weight_mode !== 'by_units') {
            $mode = 'auto';
        }
        $typed = $mode === 'locked' && ($data['weight_percent'] ?? '') !== '' ? (float) $data['weight_percent'] : null;
        if ($mode === 'locked' && $typed === null) {
            $mode = 'auto'; // nothing typed yet: show the automatic split
        }

        if ($editing) {
            $editing->weight_mode = $mode;
            $editing->weight_percent = $mode === 'locked' ? $typed : ($mode === 'by_units' ? $editing->weight_percent : null);
        } else {
            $new = new EmployeeFunction([
                'function_type' => $data['function_type'],
                'label' => $data['label'] ?: 'This function',
                'weight_mode' => $mode,
                'weight_percent' => $typed,
            ]);
            $new->id = -1;
            $rows->push($new);
        }

        $lockedElsewhere = FunctionWeightBalancer::lockedTotal($rows->reject(fn ($r) => $r === ($editing ?? $rows->last())));
        $after = FunctionWeightBalancer::compute($rows);
        $total = round((float) array_sum($after), 2);

        return response()->json([
            'rows' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'label' => $r->label,
                'mode' => $r->weight_mode,
                'before' => $before[$r->id] ?? null,
                'after' => $after[$r->id] ?? null,
                'is_target' => $editing ? $r->id === $editing->id : $r->id === -1,
            ])->values(),
            'total' => $total,
            'room' => round(max(0, 100 - $lockedElsewhere), 2),
            'over' => $total > 100.005 || ($typed !== null && $lockedElsewhere + $typed > 100.005),
            'auto_each' => null,
        ]);
    }

    /** One-line result of a rebalance for the success flash. */
    private function balanceNote(User $user, string $type): string
    {
        $total = round((float) FunctionWeightBalancer::poolRows($user->id, $type)->sum('weight_percent'), 2);
        $label = $type === EmployeeFunction::TYPE_CORE ? 'Core' : 'Support';

        return $total > 0 ? "{$label} total is {$total}%." : '';
    }

    public function destroy(Request $request, User $user, EmployeeFunction $employeeFunction)
    {
        $this->authorizeTarget($request, $user);

        abort_if($employeeFunction->user_id !== $user->id, 404);

        // If this row was auto-synced from Faculty Loading, remember that
        // its specific source is dismissed BEFORE deleting it — otherwise
        // the very next re-sync (which runs automatically on committee
        // create/update, not just the manual "Sync from Faculty Loading"
        // button) recreates an identical row via upsertRow()'s
        // updateOrCreate() the moment the underlying assignment is
        // touched again, and the delete never actually sticks. A manual
        // row (no sync_source_key) has nothing to dismiss.
        if ($employeeFunction->source_type === EmployeeFunction::SOURCE_LOAD_ASSIGNMENT && $employeeFunction->sync_source_key) {
            \App\Models\EmployeeFunctionSyncDismissal::firstOrCreate([
                'user_id' => $user->id,
                'sync_source_key' => $employeeFunction->sync_source_key,
            ]);
        }

        // Same idea for a row applied from the Functions catalogue: re-applying the entry
        // must not resurrect a function that was deliberately removed.
        if ($employeeFunction->catalog_id) {
            \App\Models\EmployeeFunctionSyncDismissal::firstOrCreate([
                'user_id' => $user->id,
                'sync_source_key' => \App\Services\FunctionCatalogService::dismissalKey($employeeFunction->catalog_id),
            ]);
        }

        // Pruning any orphaned IPCR V2 item this function had already
        // materialized is handled centrally by EmployeeFunction's own
        // `deleted` model event — see EmployeeFunction::booted().
        $employeeFunction->delete();

        return back()->with('success', 'Function removed.');
    }

    public function sync(Request $request, User $user, EmployeeFunctionSyncService $service)
    {
        $this->authorizeTarget($request, $user);

        // Committees and special assignments reach staff as well as faculty, so this is not faculty-only.
        $before = EmployeeFunction::where('user_id', $user->id)->autoSynced()->pluck('id');
        $service->syncFromFacultyLoading($user);
        $after = EmployeeFunction::where('user_id', $user->id)->autoSynced()->pluck('id');

        $added = $after->diff($before)->count();
        $removed = $before->diff($after)->count();
        $message = ($added || $removed)
            ? "Synced: {$added} added, {$removed} removed. Core and Support are re-balanced to 100%."
            : 'Already up to date. Nothing new from loads, committees or special assignments.';

        return back()->with('success', $message);
    }

    public function previewScope(Request $request, EmployeeFunctionScopeResolver $resolver)
    {
        $data = $this->validateScope($request);

        $employees = $this->inScope($request, $resolver->resolve($data['scope'], $data['user_ids'] ?? [], $data['filters'] ?? []));

        if ($data['scope'] === 'all') {
            return response()->json(['count' => $employees->count()]);
        }

        return response()->json([
            'count' => $employees->count(),
            'employees' => $employees->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'position' => $u->position,
                'office' => $u->office?->name,
                'division' => $u->division?->name,
            ])->values(),
        ]);
    }

    public function bulkStore(Request $request, EmployeeFunctionScopeResolver $resolver)
    {
        $scope = $this->validateScope($request);

        $data = $request->validate([
            'label' => 'required|string|max:255',
            'output_outcome' => 'nullable|string|max:1000',
            'work_distribution_plan_ids' => 'nullable|array',
            'work_distribution_plan_ids.*' => 'exists:work_distribution_plans,id',
        ]);

        $employees = $this->inScope($request, $resolver->resolve($scope['scope'], $scope['user_ids'] ?? [], $scope['filters'] ?? []))
            ->reject(fn (User $u) => $u->id === $request->user()->id && ! $this->access->isUnrestricted($request->user()));
        $planIds = $data['work_distribution_plan_ids'] ?? [];

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($employees, $data, $planIds, $request, &$created, &$skipped) {
            foreach ($employees as $employee) {
                $alreadyHasIt = EmployeeFunction::where('user_id', $employee->id)
                    ->where('function_type', EmployeeFunction::TYPE_SUPPORT)
                    ->whereRaw('LOWER(label) = ?', [mb_strtolower($data['label'])])
                    ->exists();

                if ($alreadyHasIt) {
                    $skipped++;
                    continue;
                }

                $function = EmployeeFunction::create([
                    'user_id' => $employee->id,
                    'function_type' => EmployeeFunction::TYPE_SUPPORT,
                    'source_type' => $planIds ? EmployeeFunction::SOURCE_WDP : EmployeeFunction::SOURCE_MANUAL,
                    'label' => $data['label'],
                    'output_outcome' => $data['output_outcome'] ?? null,
                    'weight_mode' => 'auto',
                    'created_by' => $request->user()->id,
                ]);
                $function->workDistributionPlans()->sync($planIds);
                FunctionWeightBalancer::rebalance($employee->id);
                $created++;
            }
        });

        $message = "Support function assigned to {$created} employee(s).";
        if ($skipped) {
            $message .= " Skipped {$skipped} who already had it.";
        }

        return back()->with('success', $message);
    }

    private function validateScope(Request $request): array
    {
        return $request->validate([
            'scope' => 'required|in:all,selected,filtered',
            'user_ids' => 'required_if:scope,selected|array',
            'user_ids.*' => 'exists:users,id',
            'filters' => 'nullable|array',
            'filters.position' => 'nullable|array',
            'filters.position.*' => 'string',
            'filters.role_id' => 'nullable|array',
            'filters.role_id.*' => 'exists:roles,id',
            'filters.office_id' => 'nullable|array',
            'filters.office_id.*' => 'exists:offices,id',
            'filters.division_id' => 'nullable|array',
            'filters.division_id.*' => 'exists:divisions,id',
            'filters.emp_category' => 'nullable|array',
            'filters.emp_category.*' => 'in:Plantilla Teaching,Plantilla Non-Teaching,COS Teaching,COS Non Teaching',
        ]);
    }
}
