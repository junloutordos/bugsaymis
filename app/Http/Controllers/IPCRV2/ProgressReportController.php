<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2ProgressReport;
use App\Models\IPCRV2\IpcrV2ProgressReview;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRRatingPeriod;
use App\Services\IPCRV2\IpcrV2ProgressReportService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ratee submits a progress report; the immediate supervisor (or OCD / Administrator) reviews it. */
class ProgressReportController extends Controller
{
    public function __construct(
        private IpcrV2ProgressReportService $reports,
        private IpcrV2WorkflowService $workflow,
    ) {}

    public function store(Request $request, int $id)
    {
        $data = $request->validate([
            'cycle_key' => 'required|string|max:12',
            'narrative' => 'required|string|min:10|max:2000',
        ]);

        $record = IpcrV2Record::with('period')->findOrFail($id);
        $this->reports->submit($record, $request->user(), $data['cycle_key'], $data['narrative']);

        return back()->with('success', 'Progress report submitted.');
    }

    public function review(Request $request, IpcrV2ProgressReport $report)
    {
        $record = $report->record()->with('user')->firstOrFail();
        abort_unless(
            $request->user()->isSuperAdmin() || $this->workflow->canManage($request->user(), $record),
            403,
            'Only the immediate supervisor can review this progress report.'
        );

        $data = $request->validate([
            'action'              => ['required', Rule::in(['acknowledge', 'request_action'])],
            'comment'             => 'nullable|string|max:2000',
            'flags'               => 'nullable|array|max:100',
            'flags.*.item_type'   => ['required', Rule::in(['core', 'support'])],
            'flags.*.item_id'     => 'required|integer',
            'flags.*.flag'        => ['required', Rule::in(IpcrV2ProgressReview::FLAGS)],
            'flags.*.comment'     => 'nullable|string|max:1000',
        ]);

        $this->reports->review($report, $request->user(), $data['flags'] ?? [], $data['comment'] ?? null, $data['action']);

        return back()->with('success', $data['action'] === 'request_action' ? 'Sent back to the employee.' : 'Progress report reviewed.');
    }

    /** Admin: how often employees report in a rating period. */
    public function setCadence(Request $request, IPCRRatingPeriod $period)
    {
        $data = $request->validate(['progress_cadence' => ['required', Rule::in(IpcrV2ProgressReportService::CADENCES)]]);
        $period->update($data);

        return back()->with('success', 'Progress report cadence updated.');
    }
}
