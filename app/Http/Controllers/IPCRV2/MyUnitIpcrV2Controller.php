<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Office;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2SummaryService;
use App\Services\IPCRV2\IpcrV2WorkflowService as Workflow;
use App\Services\IPCRV2\StrategicFunctionService;
use App\Services\PersonNameFormatter;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Read-only unit-head view of IPCR V2 records for the offices a user heads
 * (offices.unit_head). Successor of MyUnitIPCRController (V1).
 */
class MyUnitIpcrV2Controller extends Controller
{
    private const VIEWABLE_STATUSES = [
        Workflow::STATUS_FOR_RATING,
        Workflow::STATUS_RATED,
        Workflow::STATUS_SUBMITTED_HR,
        Workflow::STATUS_SUBMITTED_PMT,
        Workflow::STATUS_PMT_RETURNED,
        Workflow::STATUS_PMT_APPROVED,
        Workflow::STATUS_DIRECTOR_SIGNED,
    ];

    public function __construct(
        private StrategicFunctionService $strategic,
        private IpcrV2SummaryService $summaryService,
        private PersonNameFormatter $nameFormatter,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $offices = Office::where('unit_head', $user->id)->get();

        if ($offices->isEmpty()) {
            if ($user->isSuperAdmin()) {
                return redirect()->route('admin-ipcr-v2.index');
            }
            abort(403, 'You are not assigned as a Unit Head of any office.');
        }

        $records = IpcrV2Record::with('user.pds.personalInfo', 'period')
            ->whereHas('user', fn ($q) => $q->whereIn('office_id', $offices->pluck('id')))
            ->whereIn('status', self::VIEWABLE_STATUSES)
            ->latest('id')
            ->get();
        $records->each(fn ($record) => $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user)));

        return Inertia::render('IPCRV2/MyUnitIpcrV2Index', [
            'records' => $records,
            'offices' => $offices->map->only('id', 'name')->values(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $officeIds = Office::where('unit_head', $user->id)->pluck('id');

        if ($officeIds->isEmpty()) {
            if ($user->isSuperAdmin()) {
                return redirect()->route('admin-ipcr-v2.show', $id);
            }
            abort(403, 'You are not assigned as a Unit Head of any office.');
        }

        $record = IpcrV2Record::with(['user.pds.personalInfo', 'coreItems', 'supportItems', 'period', 'coachingSessions', 'statusLogs.actor'])
            ->findOrFail($id);

        abort_unless($officeIds->contains($record->user?->office_id), 403, 'This employee is not in your unit.');
        abort_unless(in_array($record->status, self::VIEWABLE_STATUSES, true), 403, 'This IPCR is not yet available for unit review.');

        $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user));
        $ocdUser = User::havingRole('OCD')->first();

        return Inertia::render('IPCRV2/MyUnitIpcrV2Show', [
            // First: it marks the not-applicable columns the other props print.
            'rowRaters' => app(\App\Services\IPCRV2\Rating\RowRaterView::class)->for($record, $request->user()),
            'evidence' => app(\App\Services\IPCRV2\IpcrV2EvidenceService::class)->forRecord($record),
            'trail' => app(\App\Services\IPCRV2\IpcrV2TrailService::class)->forRecord($record, $request->user()),
            'ipcr' => $record,
            'strategicIndicators' => $this->strategic->currentIndicators($record->period),
            'ocdUser' => $ocdUser ? [...$ocdUser->only('name', 'position'), 'formatted_name' => $this->nameFormatter->formal($ocdUser)] : null,
            'summary' => $this->summaryService->buildRows($record),
            // Read-only Submission Rating evidence (SWR-2026-0009); the office-head check above already limits who gets here.
            'submissionEvidence' => app(\App\Services\SubmissionRating\SubmissionRatingReportService::class)->evidenceForIpcr($record),
        ]);
    }
}
