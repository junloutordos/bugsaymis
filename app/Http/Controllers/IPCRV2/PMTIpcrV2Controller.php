<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2Record;
use App\Services\DigitalSignatureService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PersonNameFormatter;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PMTIpcrV2Controller extends Controller
{
    public function __construct(
        private IpcrV2WorkflowService $workflow,
        private \App\Services\IPCRV2\StrategicFunctionService $strategic = new \App\Services\IPCRV2\StrategicFunctionService(),
        private \App\Services\IPCRV2\IpcrV2SummaryService $summaryService = new \App\Services\IPCRV2\IpcrV2SummaryService(),
        private DigitalSignatureService $sigService = new DigitalSignatureService(),
        private PersonNameFormatter $nameFormatter = new PersonNameFormatter()
    ) {}

    public function index()
    {
        $records = IpcrV2Record::with('user.pds.personalInfo', 'period')
            ->whereIn('status', [
                IpcrV2WorkflowService::STATUS_SUBMITTED_PMT,
                IpcrV2WorkflowService::STATUS_PMT_APPROVED,
                IpcrV2WorkflowService::STATUS_PMT_RETURNED,
            ])
            ->latest('id')
            ->get();
        $records->each(fn ($record) => $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user)));

        return Inertia::render('IPCRV2/PMTIpcrV2Index', ['records' => $records]);
    }

    public function show(Request $request, int $id)
    {
        $record = IpcrV2Record::with(['user.pds.personalInfo', 'coreItems', 'supportItems', 'period', 'statusLogs.actor'])->findOrFail($id);
        $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user));
        $ocdUser = \App\Models\User::havingRole('OCD')->first();

        return Inertia::render('IPCRV2/PMTIpcrV2Show', [
            // First: it marks the not-applicable columns the other props print.
            'rowRaters' => app(\App\Services\IPCRV2\Rating\RowRaterView::class)->for($record, $request->user()),
            'evidence' => app(\App\Services\IPCRV2\IpcrV2EvidenceService::class)->forRecord($record),
            'ipcr' => $record,
            'strategicIndicators' => $this->strategic->currentIndicators($record->period),
            'ocdUser' => $ocdUser ? [...$ocdUser->only('name', 'position'), 'formatted_name' => $this->nameFormatter->formal($ocdUser)] : null,
            'summary' => $this->summaryService->buildRows($record),
            'isMutable' => $record->isMutable(),
            'canApprove' => $this->workflow->canPmtApprove($request->user(), $record),
            'canDirectorSign' => $this->workflow->canDirectorSign($request->user()),
            'hasPin' => ! empty($request->user()->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($request->user()),
        ]);
    }

    public function approve(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        abort_unless($this->workflow->canPmtApprove($request->user(), $record), 403, 'You cannot approve this IPCR as PMT.');

        $data = $request->validate(['pin' => 'nullable|string']);
        $this->sigService->assertSigningPin($request->user(), $data['pin'] ?? null);

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_PMT_APPROVED,
            actor: $request->user(),
            actionType: 'approved',
            signedViaPin: ! empty($request->user()->signature_pin),
        );

        return back()->with('success', 'Approved by PMT.');
    }

    public function returnForRevision(Request $request, int $id)
    {
        abort_unless($this->workflow->canActAsPmt($request->user()), 403, 'Only the PMT or the Campus Director can do this.');

        $record = IpcrV2Record::findOrFail($id);

        $data = $request->validate(['remarks' => 'required|string|max:1000']);

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_PMT_RETURNED,
            actor: $request->user(),
            remarks: $data['remarks'],
            actionType: 'returned',
        );

        return back()->with('success', 'Returned for revision.');
    }

    public function directorSign(Request $request, int $id)
    {
        abort_unless($this->workflow->canDirectorSign($request->user()), 403, 'Only the Campus Director can sign as Director.');

        $record = IpcrV2Record::findOrFail($id);
        $data = $request->validate(['pin' => 'nullable|string']);

        $this->workflow->finalize($record, $request->user(), $data['pin'] ?? null);

        return back()->with('success', 'Director signed.');
    }
}
