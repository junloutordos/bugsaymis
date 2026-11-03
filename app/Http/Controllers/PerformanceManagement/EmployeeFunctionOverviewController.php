<?php

namespace App\Http\Controllers\PerformanceManagement;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionCatalog;
use App\Models\Office;
use App\Services\EmployeeFunctionAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;

class EmployeeFunctionOverviewController extends Controller
{
    public const CATEGORIES = ['Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching', 'COS Non Teaching'];

    public function __construct(private EmployeeFunctionAccess $access) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        abort_unless($this->access->canAccessPage($actor), 403);

        $filters = $request->validate([
            'office_id' => 'nullable|integer',
            'division_id' => 'nullable|integer',
            'emp_category' => 'nullable|in:' . implode(',', self::CATEGORIES),
            'no_functions' => 'nullable|boolean',
        ]);

        $employees = $this->access->scopedQuery($actor)
            ->when($filters['office_id'] ?? null, fn ($q, $v) => $q->where('office_id', $v))
            ->when($filters['division_id'] ?? null, fn ($q, $v) => $q->where('division_id', $v))
            ->when($filters['emp_category'] ?? null, fn ($q, $v) => $q->where('emp_category', $v))
            ->with(['office:id,name', 'division:id,division_name'])
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.position', 'users.office_id', 'users.division_id', 'users.emp_category']);

        $totals = EmployeeFunction::whereIn('user_id', $employees->pluck('id'))
            ->selectRaw("user_id,
                SUM(function_type = 'core') AS core_count,
                SUM(function_type = 'support') AS support_count,
                COALESCE(SUM(CASE WHEN function_type = 'core' THEN weight_percent END), 0) AS core_weight")
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $rows = $employees->map(function ($u) use ($totals) {
            $t = $totals->get($u->id);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'position' => $u->position,
                'office' => $u->office?->name,
                'division' => $u->division?->division_name,
                'emp_category' => $u->emp_category,
                'core_count' => (int) ($t->core_count ?? 0),
                'support_count' => (int) ($t->support_count ?? 0),
                'core_weight' => (float) ($t->core_weight ?? 0),
            ];
        });

        if ($filters['no_functions'] ?? false) {
            $rows = $rows->filter(fn ($r) => $r['core_count'] + $r['support_count'] === 0);
        }

        return Inertia::render('PerformanceManagement/EmployeeFunctions/Index', [
            'employees' => $rows->values(),
            'filters' => $filters,
            'filterOptions' => [
                'offices' => Office::select('id', 'name')->orderBy('name')->get(),
                'divisions' => Division::select('id', 'division_name as name')->orderBy('division_name')->get(),
                'categories' => self::CATEGORIES,
            ],
            'canManageCatalogue' => $actor->hasPermission('pm.function_catalog.manage'),
            'canUseCatalogue' => $this->access->canUseCatalogue($actor),
            'catalogue' => $this->access->canUseCatalogue($actor)
                ? EmployeeFunctionCatalog::with('plans:work_distribution_plans.id,success_indicator')
                    ->whereIn('applies_to', $this->access->catalogueAppliesTo($actor))
                    ->orderByDesc('is_active')->orderBy('label')->get()
                : [],
            'planOptions' => $actor->hasPermission('pm.function_catalog.manage')
                ? \App\Models\WorkDistributionPlan::select('id', 'success_indicator')->orderBy('success_indicator')->get()
                : [],
            'positionOptions' => $actor->hasPermission('pm.function_catalog.manage')
                ? \App\Models\User::employees()->where('status', '<>', 'inactive')->whereNotNull('position')->where('position', '<>', '')->distinct()->orderBy('position')->pluck('position')
                : [],
        ]);
    }
}
