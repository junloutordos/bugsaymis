<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionRequest;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\WorkDistributionPlan;
use App\Services\EmployeeFunctionRequestService;
use Illuminate\Http\Request;

/** The employee's side of function requests: file one, withdraw one, and search the plans that bring the success indicator. */
class EmployeeFunctionRequestController extends Controller
{
    public function __construct(private EmployeeFunctionRequestService $requests) {}

    public function store(Request $request, int $id)
    {
        $ipcr = IpcrV2Record::findOrFail($id);
        abort_unless($ipcr->user_id === $request->user()->id, 403, 'You can only file requests on your own IPCR.');

        $data = $request->validate([
            'action' => 'required|in:add,remove',
            'function_type' => 'required_if:action,add|nullable|in:core,support',
            'label' => 'required_if:action,add|nullable|string|max:255',
            'output_outcome' => 'nullable|string|max:1000',
            'work_distribution_plan_ids' => 'nullable|array',
            'work_distribution_plan_ids.*' => 'integer',
            'employee_function_id' => 'required_if:action,remove|nullable|integer',
            'reason' => 'required|string|max:1000',
        ]);

        if ($data['action'] === EmployeeFunctionRequest::ACTION_ADD) {
            $this->requests->fileAdd($request->user(), $ipcr, $data['function_type'], $data['label'], $data['output_outcome'] ?? null, $data['work_distribution_plan_ids'] ?? [], $data['reason']);
            $message = 'Request sent. Your rater will review it.';
        } else {
            $function = EmployeeFunction::findOrFail($data['employee_function_id']);
            $this->requests->fileRemove($request->user(), $ipcr, $function, $data['reason']);
            $message = 'Removal request sent. Your rater will review it.';
        }

        return back()->with('success', $message);
    }

    public function withdraw(Request $request, EmployeeFunctionRequest $functionRequest)
    {
        $this->requests->withdraw($request->user(), $functionRequest);

        return back()->with('success', 'Request withdrawn.');
    }

    public function plans(Request $request, int $id)
    {
        $ipcr = IpcrV2Record::findOrFail($id);
        abort_unless($ipcr->user_id === $request->user()->id, 403, 'You can only search plans for your own IPCR.');

        return $this->searchPlans((string) $request->query('q', ''));
    }

    /** The approver's plan picker: only someone who can decide this request may search. */
    public function decisionPlans(Request $request, EmployeeFunctionRequest $functionRequest)
    {
        abort_unless($this->requests->canDecide($request->user(), $functionRequest), 403, 'You cannot decide this request.');

        return $this->searchPlans((string) $request->query('q', ''));
    }

    private function searchPlans(string $q)
    {
        $q = trim($q);
        $year = IPCRRatingPeriod::current()->value('year') ?? (int) now()->format('Y');

        return WorkDistributionPlan::forFiscalYear($year)
            ->select('id', 'success_indicator', 'rated_by')
            ->when($q !== '', function ($query) use ($q) {
                if (preg_match('/^#?(\d+)$/', $q, $m)) {
                    $query->where(fn ($w) => $w->where('id', (int) $m[1])->orWhere('success_indicator', 'like', '%' . $q . '%'));
                } else {
                    // Tolerate stray double spaces in the stored text, as in "100%  reports…".
                    $query->whereRaw("REPLACE(success_indicator, '  ', ' ') like ?", ['%' . preg_replace('/\s+/', ' ', $q) . '%']);
                }
            })
            ->orderBy('success_indicator')->limit(20)->get();
    }
}
