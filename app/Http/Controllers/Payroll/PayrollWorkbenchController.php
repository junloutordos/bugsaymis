<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\HR\DtrRecord;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollFeedService;
use App\Services\Payroll\Workbench\PayrollGateService;
use App\Services\Payroll\Workbench\PayrollPeriodException;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use App\Services\Payroll\Workbench\PayrollWorkbenchPresenter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PayrollWorkbenchController extends Controller
{
    public function __construct(
        private PayrollPeriodService $periods,
        private PayrollComputeService $compute,
        private PayrollGateService $gate,
        private PayrollFeedService $feed,
        private PayrollWorkbenchPresenter $present,
        private \App\Services\Payroll\Workbench\PayrollCertificationService $certification,
    ) {
    }

    public function index(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $periods = PayrollPeriod::where('year', $year)->orderBy('month')->get()->map(fn ($p) => $this->present->period($p));

        $last = PayrollPeriod::orderByDesc('year')->orderByDesc('month')->first();
        $next = $last ? Carbon::create($last->year, $last->month, 1)->addMonth() : Carbon::parse(config('payroll.go_live').'-01');

        return Inertia::render('Payroll/Workbench/Index', [
            'year'       => $year,
            'years'      => PayrollPeriod::query()->select('year')->distinct()->orderByDesc('year')->pluck('year'),
            'periods'    => $periods,
            'nextMonth'  => ['year' => $next->year, 'month' => $next->month],
            'goLive'     => config('payroll.go_live'),
            'fundCluster' => config('payroll.fund_cluster'),
            'canEdit'    => $this->canEdit($request),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['year' => 'required|integer|min:'.(int) substr((string) config('payroll.go_live'), 0, 4).'|max:2100', 'month' => 'required|integer|min:1|max:12']);

        try {
            $period = $this->periods->create((int) $data['year'], (int) $data['month'], $request->user()->id);
        } catch (PayrollPeriodException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('payroll.workbench.show', $period)->with('success', 'Payroll period started.');
    }

    public function show(Request $request, PayrollPeriod $period)
    {
        $components = PayrollComponent::active()->get();
        $byId = $components->keyBy('id');
        $lines = $period->lines()->with('amounts')->orderBy('serial')->get()->map(fn ($l) => $this->present->line($l, $byId))->values();

        return Inertia::render('Payroll/Workbench/Period', [
            'period'     => $this->present->period($period),
            'lines'      => $lines,
            'components' => $this->present->components($components),
            'gate'       => $this->gate->check($period->year, $period->month),
            'canEdit'    => $this->canEdit($request) && $period->isEditable(),
            'certification' => $this->certification->panel($period, $request->user()) + [
                'canSubmit' => $this->canEdit($request) && $period->status === 'computed',
                'canRelease' => $this->canEdit($request) && $period->status === 'paid',
                'canUploadScan' => $this->canEdit($request),
            ],
        ]);
    }

    /** Drawer detail: the sources behind one employee's numbers. */
    public function line(PayrollPeriodLine $line): JsonResponse
    {
        $period = $line->period;
        $byId = PayrollComponent::active()->get()->keyBy('id');
        $feed = $this->feed->forUser($line->user, $period->year, $period->month, null);

        $dtr = DtrRecord::where('user_id', $line->user_id)
            ->whereYear('work_date', $period->attendance_year)->whereMonth('work_date', $period->attendance_month)
            ->whereRaw('(late_minutes + undertime_minutes) > 0')->orderBy('work_date')
            ->get(['work_date', 'late_minutes', 'undertime_minutes'])
            ->map(fn ($r) => ['date' => Carbon::parse($r->work_date)->toDateString(), 'late' => (float) $r->late_minutes, 'undertime' => (float) $r->undertime_minutes]);

        $history = AuditLog::where('auditable_type', PayrollPeriodLine::class)->where('auditable_id', $line->id)
            ->latest()->limit(20)->get(['action', 'new_values', 'created_at', 'user_id'])
            ->map(fn ($a) => ['action' => $a->action, 'values' => $a->new_values, 'at' => $a->created_at?->toIso8601String(), 'by' => User::whereKey($a->user_id)->value('name')]);

        return response()->json([
            'line' => $this->present->line($line, $byId), 'feed' => $feed, 'dtr' => $dtr, 'history' => $history,
            'attendance' => ['year' => $period->attendance_year, 'month' => $period->attendance_month],
        ]);
    }

    public function compute(Request $request, PayrollPeriod $period)
    {
        if (! $period->isEditable()) {
            $msg = 'This payroll period is closed and cannot be recomputed.';

            return $request->boolean('preview') ? response()->json(['message' => $msg], 422) : back()->with('error', $msg);
        }

        $gate = $this->gate->check($period->year, $period->month);

        if ($request->boolean('preview')) {
            $r = $this->compute->previewResult($period);

            return response()->json(['gate' => $gate, 'diffs' => $r['diffs'], 'created' => $r['created'], 'removed' => $r['removed']]);
        }

        $reason = null;
        if (! $gate['ok']) {
            $reason = $request->validate(['override_reason' => 'required|string|min:5|max:255'])['override_reason'];
        }

        try {
            $r = $this->compute->compute($period, $request->user()->id);
        } catch (\LogicException $e) {
            return back()->with('error', $e->getMessage());
        }

        AuditLogger::log([
            'action' => 'payroll_computed', 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $period->id,
            'new_values' => ['created' => $r['created'], 'updated' => $r['updated'], 'removed' => $r['removed'], 'gate_issues' => array_column($gate['issues'], 'code'), 'override_reason' => $reason],
        ]);

        return back()->with('success', "Payroll computed: {$r['created']} added, {$r['updated']} refreshed, {$r['removed']} removed.");
    }

    public function update(Request $request, PayrollPeriod $period)
    {
        $data = $request->validate([
            'payroll_no' => 'sometimes|required|string|max:30', 'fund_cluster' => 'sometimes|required|string|max:20',
            'ors_burs_no' => 'nullable|string|max:60', 'jev_no' => 'nullable|string|max:60', 'ors_date' => 'nullable|date', 'jev_date' => 'nullable|date',
        ]);

        try {
            $this->periods->updateMeta($period, $data, $request->user()->id);
        } catch (PayrollPeriodException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Payroll details saved.');
    }

    public function amount(Request $request, PayrollPeriodLine $line, PayrollComponent $component): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|numeric|min:-9999999|max:9999999', 'note' => 'nullable|string|max:255']);

        return $this->edit($line, fn () => $this->periods->setAmount($line, $component, (float) $data['amount'], (string) ($data['note'] ?? ''), $request->user()->id));
    }

    public function clearOverride(Request $request, PayrollPeriodLine $line, PayrollLineAmount $amount): JsonResponse
    {
        abort_unless($amount->line_id === $line->id, 404);

        return $this->edit($line, fn () => $amount->origin === 'manual'
            ? $this->periods->restoreLedger($amount, $request->user()->id)
            : $this->periods->clearOverride($amount, $request->user()->id));
    }

    public function days(Request $request, PayrollPeriodLine $line): JsonResponse
    {
        $data = $request->validate(['days' => 'required|integer|min:0|max:31', 'note' => 'required|string|min:3|max:255']);

        return $this->edit($line, fn () => $this->periods->setDaysEmployed($line, (int) $data['days'], $data['note'], $request->user()->id));
    }

    public function addEmployee(Request $request, PayrollPeriod $period)
    {
        $data = $request->validate(['user_id' => 'required|integer|exists:users,id', 'reason' => 'required|string|min:3|max:255']);

        try {
            $this->periods->addEmployee($period, User::findOrFail($data['user_id']), $data['reason'], $request->user()->id);
        } catch (PayrollPeriodException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Employee added to this payroll.');
    }

    public function removeEmployee(Request $request, PayrollPeriodLine $line)
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:255']);

        try {
            $this->periods->removeEmployee($line, $data['reason'], $request->user()->id);
        } catch (PayrollPeriodException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Employee removed from this payroll.');
    }

    /** Run a cell edit and return the refreshed line (and period totals) for the grid. */
    private function edit(PayrollPeriodLine $line, callable $do): JsonResponse
    {
        try {
            $do();
        } catch (PayrollPeriodException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['note' => [$e->getMessage()]]], 422);
        }

        $line = $line->fresh(['amounts', 'period']);

        return response()->json([
            'line'   => $this->present->line($line, PayrollComponent::active()->get()->keyBy('id')),
            'totals' => $line->period->totals_json,
        ]);
    }

    private function canEdit(Request $request): bool
    {
        return (bool) $request->user()?->hasPermission('payroll.workbench.edit');
    }
}
