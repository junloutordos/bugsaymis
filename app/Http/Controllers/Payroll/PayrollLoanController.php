<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLoan;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollLoanException;
use App\Services\Payroll\Workbench\PayrollLoanService;
use App\Services\Payroll\Workbench\SalaryBasisService;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PayrollLoanController extends Controller
{
    public function __construct(private PayrollLoanService $loans)
    {
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $lender = (string) $request->input('lender', '');
        $status = (string) $request->input('status', 'active');
        $ending = $request->boolean('ending');

        $loans = PayrollLoan::with(['user:id,name,position', 'component:id,code,label'])
            ->when($q !== '', fn ($query) => $query->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")))
            ->when(in_array($lender, PayrollLoan::LENDERS, true), fn ($query) => $query->where('lender', $lender))
            ->when($status !== '' && $status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($ending, fn ($query) => $query->where(fn ($w) => $w->whereBetween('end_period', [now()->startOfMonth(), now()->addMonths(2)->endOfMonth()])
                ->orWhereRaw('balance IS NOT NULL AND balance <= monthly_amortization * 2')))
            ->orderBy('user_id')->orderBy('component_id')
            ->paginate(PerPage::resolve(20))->withQueryString()
            ->through(fn (PayrollLoan $l) => $this->row($l));

        return Inertia::render('Payroll/Loans/Index', [
            'loans'      => $loans,
            'components' => $this->loanComponents(),
            'lenders'    => PayrollLoan::LENDERS,
            'filters'    => ['q' => $q, 'lender' => $lender, 'status' => $status, 'ending' => $ending],
        ]);
    }

    public function employee(User $user)
    {
        $loans = PayrollLoan::with(['component:id,code,label', 'entries' => fn ($e) => $e->latest('id')->limit(30)])
            ->where('user_id', $user->id)->orderByRaw("FIELD(status,'active','paused','completed','cancelled')")->get()
            ->map(fn (PayrollLoan $l) => $this->row($l) + ['entries' => $l->entries->map(fn ($e) => [
                'id' => $e->id, 'year' => $e->year, 'month' => $e->month, 'amount' => (float) $e->amount,
                'balance_after' => $e->balance_after === null ? null : (float) $e->balance_after, 'source' => $e->source, 'reason' => $e->reason,
            ])->values()]);

        return Inertia::render('Payroll/Loans/Show', [
            'employee' => ['id' => $user->id, 'name' => $user->name, 'position' => $user->position],
            'loans'    => $loans,
            'components' => $this->loanComponents(),
            'lenders'  => PayrollLoan::LENDERS,
        ]);
    }

    /** Employee picker for the Add-loan modal. */
    public function lookup(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $users = User::whereIn('emp_category', SalaryBasisService::PLANTILLA)->where('status', '<>', 'inactive')
            ->when($q !== '', fn ($query) => $query->where('name', 'like', "%{$q}%"))
            ->orderBy('name')->limit(15)->get(['id', 'name', 'position']);

        return response()->json($users);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id', 'component_id' => 'required|integer|exists:payroll_components,id',
            'lender' => 'required|string|max:12', 'monthly_amortization' => 'required|numeric|gt:0|max:9999999',
            'start_period' => 'required|date', 'end_period' => 'nullable|date', 'term_months' => 'nullable|integer|min:1|max:600',
            'principal' => 'nullable|numeric|min:0', 'opening_balance' => 'nullable|numeric|min:0',
            'reference_no' => 'nullable|string|max:60', 'notes' => 'nullable|string|max:1000',
        ]);

        return $this->run(fn () => $this->loans->create(User::findOrFail($data['user_id']), PayrollComponent::findOrFail($data['component_id']), $data, $request->user()->id), 'Loan recorded.');
    }

    public function update(Request $request, PayrollLoan $loan)
    {
        $data = $request->validate([
            'reason' => 'required|string|min:3|max:255', 'monthly_amortization' => 'sometimes|numeric|gt:0|max:9999999',
            'reference_no' => 'nullable|string|max:60', 'end_period' => 'nullable|date', 'term_months' => 'nullable|integer|min:1|max:600',
            'principal' => 'nullable|numeric|min:0', 'balance' => 'nullable|numeric|min:0', 'notes' => 'nullable|string|max:1000',
        ]);

        return $this->run(fn () => $this->loans->update($loan, $data, $data['reason'], $request->user()->id), 'Loan updated.');
    }

    public function pause(Request $request, PayrollLoan $loan)
    {
        return $this->lifecycle($request, fn ($reason) => $this->loans->pause($loan, $reason, $request->user()->id), 'Loan paused.');
    }

    public function resume(Request $request, PayrollLoan $loan)
    {
        return $this->lifecycle($request, fn ($reason) => $this->loans->resume($loan, $reason, $request->user()->id), 'Loan resumed.');
    }

    public function cancel(Request $request, PayrollLoan $loan)
    {
        return $this->lifecycle($request, fn ($reason) => $this->loans->cancel($loan, $reason, $request->user()->id), 'Loan cancelled.');
    }

    public function adjust(Request $request, PayrollLoan $loan)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:-9999999|max:9999999', 'reason' => 'required|string|min:3|max:255']);

        return $this->run(fn () => $this->loans->adjust($loan, (float) $data['amount'], $data['reason'], $request->user()->id), 'Balance adjusted.');
    }

    public function importForm()
    {
        return Inertia::render('Payroll/Loans/Import', ['defaultYear' => now()->subMonth()->year, 'defaultMonth' => now()->subMonth()->month]);
    }

    public function import(Request $request)
    {
        $data = $request->validate(['year' => 'required|integer|min:2020|max:2100', 'month' => 'required|integer|min:1|max:12', 'dry_run' => 'required|boolean']);

        return response()->json($this->loans->importFromPayrollItems((int) $data['year'], (int) $data['month'], ! $data['dry_run'], $request->user()->id));
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function lifecycle(Request $request, callable $do, string $ok)
    {
        $reason = $request->validate(['reason' => 'required|string|min:3|max:255'])['reason'];

        return $this->run(fn () => $do($reason), $ok);
    }

    private function run(callable $do, string $ok)
    {
        try {
            $do();
        } catch (PayrollLoanException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $ok);
    }

    private function loanComponents(): array
    {
        return PayrollComponent::active()->where('calc', 'loan')->get(['id', 'code', 'label', 'group'])->toArray();
    }

    private function row(PayrollLoan $l): array
    {
        return [
            'id' => $l->id, 'user' => $l->relationLoaded('user') ? ['id' => $l->user->id, 'name' => $l->user->name, 'position' => $l->user->position] : null,
            'component_id' => $l->component_id, 'type' => $l->component?->label, 'code' => $l->component?->code, 'lender' => $l->lender,
            'reference_no' => $l->reference_no, 'principal' => $l->principal === null ? null : (float) $l->principal,
            'monthly_amortization' => (float) $l->monthly_amortization, 'term_months' => $l->term_months,
            'start_period' => $l->start_period?->toDateString(), 'end_period' => $l->end_period?->toDateString(),
            'opening_balance' => $l->opening_balance === null ? null : (float) $l->opening_balance,
            'balance' => $l->balance === null ? null : (float) $l->balance, 'status' => $l->status, 'notes' => $l->notes,
        ];
    }
}
