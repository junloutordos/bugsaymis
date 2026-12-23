<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalStep;
use App\Http\Traits\SignsDocuments;
use App\Models\PMS;
use App\Models\User;
use App\Models\ICTEquipment;
use App\Models\Room;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\DigitalSignatureService;
use App\Services\PmsAttendanceService;
use App\Services\SnapshotService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class PMSController extends Controller
{
    use SignsDocuments;

    public function __construct(
        private SnapshotService         $snapshots,
        private DigitalSignatureService $sigService,
        private PmsAttendanceService    $attendance,
    ) {}

    public function index(Request $request)
    {
        $search    = $request->input('search');
        $status    = $request->input('status');
        $frequency = $request->input('frequency');

        $query = PMS::with([
            'performedBy:id,name',
            'createdBy:id,name,position,electronic_signature',
            'approvedBy:id,name,position,electronic_signature',
            'equipments' => function ($q) {
                $q->select(
                    'ict_equipments.id',
                    'description',
                    'room_id',
                    'owner_id',
                    'serial_no',
                    'category'
                )
                ->with([
                    'room:id,name,code',
                    'owner:id,name',
                ]);
            },
            'dates',
        ]);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('office_area', 'like', "%{$search}%")
                  ->orWhere('school_year', 'like', "%{$search}%");
            });
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($frequency) {
            $query->where('frequency', $frequency);
        }

        $pmsSchedules = $query->paginate(\App\Support\PerPage::resolve(15))->withQueryString();

        $users = User::employees()->select('id','name')->orderBy('name')->get();

        $equipments = ICTEquipment::with([
            'room:id,name,code',
            'owner:id,name',
        ])->orderBy('description')->get();

        $user = $request->user();

        return Inertia::render('ITJobRequests/PMS', [
            'pmsSchedules'      => $pmsSchedules,
            'users'             => $users,
            'equipments'        => $equipments,
            'rooms'             => Room::orderBy('name')->get(['id', 'name', 'code']),
            'currentSchoolYear' => SchoolYear::where('is_current', true)->first(['id', 'name']),
            'signatories'       => $this->signatoriesFor($pmsSchedules->getCollection()),
            'filters'           => $request->only('search', 'status', 'frequency'),
            'hasPin'            => ! empty($user->signature_pin),
            'signatureUri'      => $this->sigService->getSignatureDataUri($user),
        ]);
    }



    /**
     * Prepared-By / Noted-By block per schedule on the page (keyed by PMS id): name, position, signed date and
     * the signer's signature image. One signatures query for the page; each signer's image is read once.
     */
    private function signatoriesFor($schedules): array
    {
        $sigs = \App\Models\DigitalSignature::where('signable_type', PMS::class)
            ->whereIn('signable_id', $schedules->pluck('id'))
            ->get()
            ->groupBy('signable_id');

        $uris = [];
        $uriOf = function ($user) use (&$uris) {
            if (! $user) {
                return null;
            }
            return $uris[$user->id] ??= $this->sigService->getSignatureDataUri($user);
        };

        $out = [];
        foreach ($schedules as $pms) {
            $byStage = ($sigs[$pms->id] ?? collect())->keyBy(fn ($s) => $s->metadata['stage'] ?? '');
            $prep = $byStage['prepared_by'] ?? null;
            $note = $byStage['noted_by'] ?? null;

            $out[$pms->id] = [
                'prepared_by' => [
                    'name'          => $pms->createdBy?->name,
                    'position'      => $pms->createdBy?->position,
                    'signed_at'     => $prep?->signed_at?->toIso8601String(),
                    'signature_uri' => $prep ? $uriOf($pms->createdBy) : null,
                ],
                'noted_by' => $pms->approval_status === 'approved' ? [
                    'name'          => $pms->approvedBy?->name,
                    'position'      => $pms->approvedBy?->position,
                    'signed_at'     => ($note?->signed_at ?? $pms->approved_at)?->toIso8601String(),
                    'signature_uri' => $note ? $uriOf($pms->approvedBy) : null,
                ] : null,
                'approval_status' => $pms->approval_status,
            ];
        }

        return $out;
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title'                  => 'required|string|max:255',
            'frequency'              => 'required|string|max:255',
            'room_id'                => 'required|integer|exists:rooms,id',
            'status'                 => 'required|string|max:255',
            'remarks'                => 'nullable|string',
            'schedule_dates'         => 'required|array',
            'schedule_dates.*.date'  => 'required|date',
            'pin'                    => 'nullable|string',
        ]);

        $room           = Room::findOrFail($data['room_id']);
        $currentSchoolYear = SchoolYear::where('is_current', true)->first();

        if (! $currentSchoolYear) {
            return back()->withErrors([
                'school_year' => 'No active school year is set in Faculty Loading. Set one before creating a PMS schedule.',
            ]);
        }

        // Create PMS
        $this->requirePin($request);

        $pms = PMS::create([
            'title'           => $data['title'],
            'frequency'       => $data['frequency'],
            'room_id'         => $room->id,
            'office_area'     => $room->code ?: $room->name,
            'school_year_id'  => $currentSchoolYear->id,
            'school_year'     => $currentSchoolYear->name,
            'status'          => $data['status'],
            'remarks'         => $data['remarks'] ?? null,
            'performed_by'    => Auth::id(),
            'created_by'      => Auth::id(),
            'approval_status' => 'pending',
        ]);

        // Store multiple schedule dates
        foreach ($data['schedule_dates'] as $date) {
            $pms->dates()->create([
                'schedule_date' => $date['date'],
            ]);
        }

        // Prepared By — creator's digital signature (best-effort, matches
        // performSign() convention used across the app: doesn't block creation
        // if the PIN is missing/wrong, just skips recording the signature).
        $this->performSign(
            $request,
            PMS::class,
            $pms->id,
            'prepared_by',
            "PMS Schedule: {$pms->title}",
            PMS::class . $pms->id . 'prepared_by',
        );

        $this->snapshots->recordApproval(
            approvable: $pms,
            step:       ApprovalStep::PMS_PREPARED,
            sequence:   1,
            action:     'prepared',
            approver:   $request->user(),
        );

        return redirect()->back()->with('success', 'PMS Schedule added successfully.');
    }

    public function update(Request $request, PMS $pms)
    {
        $data = $request->validate([
            'title'                  => 'required|string|max:255',
            'frequency'              => 'required|string|max:255',
            'room_id'                => 'required|integer|exists:rooms,id',
            'status'                 => 'required|string|max:255',
            'remarks'                => 'nullable|string',
            'schedule_dates'         => 'required|array',
            'schedule_dates.*.date'  => 'required|date',
        ]);

        $room = Room::findOrFail($data['room_id']);

        // Update PMS — school_year/school_year_id are intentionally left untouched:
        // they're fixed at creation time and must not silently jump to "current"
        // just because an old schedule's frequency/dates/remarks are being edited.
        $pms->update([
            'title'        => $data['title'],
            'frequency'    => $data['frequency'],
            'room_id'      => $room->id,
            'office_area'  => $room->code ?: $room->name,
            'status'       => $data['status'],
            'remarks'      => $data['remarks'] ?? null,
            'performed_by' => Auth::id(),
        ]);

        // Only add and drop what changed, so dates that stay keep their done status.
        $wanted = collect($data['schedule_dates'])->map(fn ($d) => Carbon::parse($d['date'])->toDateString())->unique();
        $current = $pms->dates()->get()->keyBy(fn ($d) => $d->schedule_date->format('Y-m-d'));
        $current->toBase()->except($wanted->all())->each->delete();
        foreach ($wanted->diff($current->keys()) as $date) {
            $pms->dates()->create(['schedule_date' => $date]);
        }
        $this->attendance->refreshDateStatuses($pms);

        return redirect()->back()->with('success', 'PMS Schedule updated successfully.');
    }

    public function destroy(PMS $pms)
    {
        $pms->delete();
        return redirect()->back()->with('success', 'PMS Schedule deleted successfully.');
    }

    /**
     * OCD approves a PMS schedule (Noted By) — PIN-gated digital signature +
     * immutable approval snapshot. Approval runs in parallel with the
     * schedule's normal Pending/Ongoing/Completed operational status; it does
     * not block PMS activity logging.
     */
    public function approveByOCD(Request $request, PMS $pms)
    {
        if ($pms->approval_status !== 'pending') {
            return back()->with('error', 'This schedule has already been acted upon.');
        }

        $this->requirePin($request);

        $pms->update([
            'approval_status' => 'approved',
            'approved_by'     => $request->user()->id,
            'approved_at'     => now(),
        ]);

        $this->snapshots->recordApproval(
            approvable: $pms,
            step:       ApprovalStep::PMS_OCD,
            sequence:   2,
            action:     'approved',
            approver:   $request->user(),
        );

        $this->performSign(
            $request,
            PMS::class,
            $pms->id,
            'noted_by',
            "PMS Schedule: {$pms->title}",
            PMS::class . $pms->id . 'noted_by',
        );

        \App\Services\Approvals\ApprovalDecisionNotifier::send($pms->createdBy, 'PMS Schedule', $pms->title ?? "PMS #{$pms->id}", 'approved', remarks: null);

        return back()->with('success', 'PMS Schedule approved.');
    }

    /**
     * OCD declines a PMS schedule. No digital signature is recorded on
     * decline (matches the convention used elsewhere — rejections aren't
     * "signed"), but the decision is still captured immutably.
     */
    public function declineByOCD(Request $request, PMS $pms)
    {
        if ($pms->approval_status !== 'pending') {
            return back()->with('error', 'This schedule has already been acted upon.');
        }

        $data = $request->validate(['reason' => 'required|string|min:1|max:1000']);

        $pms->update([
            'approval_status' => 'declined',
            'declined_reason' => $data['reason'],
        ]);

        $this->snapshots->recordApproval(
            approvable: $pms,
            step:       ApprovalStep::PMS_OCD,
            sequence:   2,
            action:     'declined',
            approver:   $request->user(),
            remarks:    $data['reason'],
        );

        \App\Services\Approvals\ApprovalDecisionNotifier::send($pms->createdBy, 'PMS Schedule', $pms->title ?? "PMS #{$pms->id}", 'declined', remarks: $data['reason']);

        return back()->with('success', 'PMS Schedule declined.');
    }

    public function assignEquipments(Request $request, $pmsId)
    {
        $data = $request->validate([
            'equipment_ids'   => 'required|array',
            'equipment_ids.*' => 'exists:ict_equipments,id',
        ]);

        $pms = PMS::findOrFail($pmsId);
        // Adding an item that was removed earlier restores it rather than making a second row.
        $pms->allEquipments()->syncWithoutDetaching($data['equipment_ids']);
        $this->attendance->restore($pms, $data['equipment_ids']);

        return redirect()->back()->with('success', 'Equipments assigned to PMS successfully.');
    }

    public function showEquipments(Request $request, PMS $pms)
    {
        // Only real attendance records count: Atlas Sentinel "Agent Check" entries also hang off
        // the schedule and must not show up as maintenance done. Scoped to THIS schedule.
        $pms->load([
            'allEquipments' => fn ($q) => $q->orderBy('ict_pms_equipment.id'),
            'allEquipments.histories' => fn ($q) => $q->where('ict_pms_id', $pms->id)
                ->whereIn('type', PmsAttendanceService::MARK_TYPES)
                ->with('creator:id,name')
                ->orderBy('id'),
            'allEquipments.room:id,name,code',
            'allEquipments.owner:id,name',
            'dates' => fn ($q) => $q->orderBy('schedule_date'),
            'createdBy:id,name,position',
            'approvedBy:id,name,position',
        ]);

        $sigs = $this->loadSigsForPrint(PMS::class, $pms->id);

        $pms->schedule_dates = $pms->dates->map(fn ($d) => [
            'schedule_date' => $d->schedule_date->format('Y-m-d'),
            'status'        => $d->status,
        ]);

        $removers = User::whereIn('id', $pms->allEquipments->pluck('pivot.removed_by')->filter())->pluck('name', 'id');

        $equipments = $pms->allEquipments->map(fn ($eq) => [
            'id'          => $eq->id,
            'description' => $eq->description,
            'serial_no'   => $eq->serial_no,
            'property_no' => $eq->property_no,
            'category'    => $eq->category,
            'status'      => $eq->status,
            'room'        => $eq->room ? ($eq->room->code ?: $eq->room->name) : null,
            'moved'       => $pms->room_id !== null && $eq->room_id !== $pms->room_id,
            'owner'       => $eq->owner?->name,
            'removed'     => $eq->pivot->removed_at ? [
                'at'      => Carbon::parse($eq->pivot->removed_at)->toIso8601String(),
                'by'      => $removers[$eq->pivot->removed_by] ?? null,
                'reason'  => $eq->pivot->removal_reason,
                'remarks' => $eq->pivot->removal_remarks,
            ] : null,
            'marks'       => $eq->histories->map(fn ($h) => [
                'id'             => $h->id,
                'outcome'        => $h->type === PmsAttendanceService::DONE ? 'done' : 'not_attended',
                'scheduled_date' => $h->scheduled_date?->format('Y-m-d'),
                'actual_date'    => $h->pms_date?->format('Y-m-d'),
                'reason'         => $h->reason,
                'description'    => $h->description,
                'remarks'        => $h->remarks,
                'cost_of_repair' => (float) $h->cost_of_repair,
                'by'             => $h->creator?->name,
            ])->values(),
        ])->values();

        $pms->unsetRelation('allEquipments');

        return Inertia::render('ITJobRequests/PMSEquipments', [
            'pms'        => $pms,
            'equipments' => $equipments,
            'rooms'      => Room::orderBy('name')->get(['id', 'name', 'code']),
            'can_manage' => $request->user()->hasPermission('it.equipment.manage'),
            'prepared_by' => [
                'name'          => $pms->createdBy?->name,
                'position'      => $pms->createdBy?->position,
                'signed_at'     => $sigs['prepared_by']['signed_at'] ?? null,
                'signature_uri' => isset($sigs['prepared_by']) ? ($sigs['prepared_by']['uri'] ?? null) : null,
            ],
            'noted_by' => $pms->approval_status === 'approved' ? [
                'name'          => $sigs['noted_by']['name'] ?? $pms->approvedBy?->name,
                'position'      => $pms->approvedBy?->position,
                'signed_at'     => $sigs['noted_by']['signed_at'] ?? optional($pms->approved_at)->toIso8601String(),
                'signature_uri' => isset($sigs['noted_by']) ? ($sigs['noted_by']['uri'] ?? null) : null,
            ] : null,
            'approval_status' => $pms->approval_status,
            'declined_reason' => $pms->declined_reason,
        ]);
    }

}
