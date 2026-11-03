<?php

namespace App\Http\Controllers\PerformanceManagement;

use App\Http\Controllers\Controller;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionCatalog;
use App\Services\EmployeeFunctionAccess;
use App\Services\FunctionCatalogService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Function catalogue. HR/Administrator manage entries; HR, Division Chiefs, Unit Heads and Academic Unit Heads apply within scope. */
class FunctionCatalogController extends Controller
{
    public function __construct(
        private EmployeeFunctionAccess $access,
        private FunctionCatalogService $service,
    ) {}

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $entry = EmployeeFunctionCatalog::create($this->attributes($data) + ['created_by' => $request->user()->id]);
        $entry->plans()->sync($data['plan_ids'] ?? []);

        return back()->with('success', 'Catalogue entry added.');
    }

    public function update(Request $request, EmployeeFunctionCatalog $catalog)
    {
        $data = $this->validated($request);

        // Rows already applied carry the old type (and weight); changing it here would leave them wrong.
        if ($data['function_type'] !== $catalog->function_type && EmployeeFunction::where('catalog_id', $catalog->id)->exists()) {
            return back()->withErrors(['function_type' => 'This entry is already applied to employees, so its type cannot change. Retire it and add a new entry.']);
        }

        $catalog->update($this->attributes($data));
        $catalog->plans()->sync($data['plan_ids'] ?? []);

        return back()->with('success', 'Catalogue entry updated.');
    }

    /** Retire rather than delete: rows already applied keep working, and re-apply is switched off. */
    public function destroy(EmployeeFunctionCatalog $catalog)
    {
        $catalog->update(['is_active' => false]);

        return back()->with('success', 'Catalogue entry retired.');
    }

    public function preview(Request $request, EmployeeFunctionCatalog $catalog)
    {
        $this->authorizeApply($request, $catalog);

        return response()->json($this->service->preview($catalog, $request->user()));
    }

    public function apply(Request $request, EmployeeFunctionCatalog $catalog)
    {
        $this->authorizeApply($request, $catalog);

        $result = $this->service->apply($catalog, $request->user());

        $message = "Applied: {$result['created']} added, {$result['updated']} updated, {$result['skipped']} skipped.";
        if ($result['blocked']) {
            $message .= ' ' . count($result['blocked']) . ' blocked (core weight would exceed 100%).';
        }

        return back()->with('success', $message);
    }

    private function authorizeApply(Request $request, EmployeeFunctionCatalog $catalog): void
    {
        abort_unless($this->access->canUseCatalogue($request->user()), 403);
        abort_unless($this->access->canApplyCatalogueEntry($request->user(), $catalog), 403);
        abort_unless($catalog->is_active, 422, 'This catalogue entry is retired.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'function_type' => 'required|in:core,support',
            'label' => 'required|string|max:255',
            'output_outcome' => 'nullable|string|max:1000',
            'default_weight_percent' => 'required_if:function_type,core|nullable|numeric|min:0.01|max:100',
            'positions' => 'nullable|array',
            'positions.*' => 'string|max:255',
            'office_ids' => 'nullable|array',
            'office_ids.*' => 'exists:offices,id',
            'division_ids' => 'nullable|array',
            'division_ids.*' => 'exists:divisions,id',
            'emp_categories' => 'nullable|array',
            'applies_to' => 'nullable|in:' . implode(',', EmployeeFunctionCatalog::APPLIES_TO),
            'emp_categories.*' => 'in:' . implode(',', EmployeeFunctionCatalog::categoriesFor(EmployeeFunctionCatalog::APPLIES_BOTH)),
            'plan_ids' => 'nullable|array',
            'plan_ids.*' => 'exists:work_distribution_plans,id',
            'is_active' => 'nullable|boolean',
        ]);

        $appliesTo = $data['applies_to'] ?? EmployeeFunctionCatalog::APPLIES_NON_TEACHING;

        // Teaching staff get their Core functions from Designations and Faculty Loading, so only Support entries can reach them.
        if ($data['function_type'] === 'core' && $appliesTo !== EmployeeFunctionCatalog::APPLIES_NON_TEACHING) {
            throw ValidationException::withMessages(['applies_to' => 'Core functions apply to Non-Teaching personnel only. Teaching staff get theirs from Designations and Faculty Loading.']);
        }

        $stray = array_diff($data['emp_categories'] ?? [], EmployeeFunctionCatalog::categoriesFor($appliesTo));
        if ($stray) {
            throw ValidationException::withMessages(['emp_categories' => 'These categories do not match "Applies to": ' . implode(', ', $stray) . '.']);
        }

        $data['applies_to'] = $appliesTo;

        return $data;
    }

    private function attributes(array $data): array
    {
        return [
            'function_type' => $data['function_type'],
            'label' => $data['label'],
            'output_outcome' => $data['output_outcome'] ?? null,
            'default_weight_percent' => $data['function_type'] === 'core' ? $data['default_weight_percent'] : null,
            'positions' => $data['positions'] ?? [],
            'office_ids' => $data['office_ids'] ?? [],
            'division_ids' => $data['division_ids'] ?? [],
            'emp_categories' => $data['emp_categories'] ?? [],
            'applies_to' => $data['applies_to'],
        ] + (array_key_exists('is_active', $data) ? ['is_active' => (bool) $data['is_active']] : []);
    }
}
