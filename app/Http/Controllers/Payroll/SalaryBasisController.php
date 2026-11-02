<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Payroll\Workbench\SalaryBasisService;
use App\Support\PerPage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Inertia\Inertia;

class SalaryBasisController extends Controller
{
    public function __construct(private SalaryBasisService $basis)
    {
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $today = now();

        $employees = User::whereIn('emp_category', SalaryBasisService::PLANTILLA)->where('status', '<>', 'inactive')
            ->when($q !== '', fn ($query) => $query->where('name', 'like', "%{$q}%"))
            ->orderBy('name')
            ->paginate(PerPage::resolve(20))->withQueryString()
            ->through(function (User $u) use ($today) {
                $r = $this->basis->resolve($u, $today);

                return [
                    'id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'category' => $u->emp_category,
                    'monthly_rate' => $r['amount'] ?? null, 'source' => $r['source'] ?? 'none', 'ref' => $r['ref'] ?? null,
                ];
            });

        return Inertia::render('Payroll/SalaryBasis/Index', ['employees' => $employees, 'filters' => ['q' => $q]]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id', 'monthly_rate' => 'required|numeric|gt:0|max:9999999',
            'effective_from' => 'required|date', 'reason' => 'required|string|min:3|max:255',
            'salary_grade' => 'nullable|integer|min:1|max:33', 'salary_step' => 'nullable|integer|min:1|max:8',
        ]);

        try {
            $this->basis->set(User::findOrFail($data['user_id']), (float) $data['monthly_rate'], Carbon::parse($data['effective_from']),
                $data['reason'], $request->user()->id, $data['salary_grade'] ?? null, $data['salary_step'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Salary basis saved.');
    }
}
