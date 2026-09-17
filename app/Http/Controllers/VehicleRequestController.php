<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\VehicleRequest;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use App\Mail\VehicleRequestCreatedMail;
use App\Models\User;
use Carbon\Carbon;
use App\Enums\ApprovalStep;
use App\Services\SnapshotService;
use App\Services\DigitalSignatureService;
use App\Http\Traits\SignsDocuments;

class VehicleRequestController extends Controller
{
    use SignsDocuments;

    public function __construct(
        private SnapshotService         $snapshots,
        private DigitalSignatureService $sigService,
    ) {}
    /**
     * Display a listing of vehicle requests.
     */
    public function index(Request $request)
    {

        $user = $request->user();
        $canViewAll = $user->hasAnyRole(['Administrator', 'GSU Head', 'OCD']);
        $search = trim($request->input('search', ''));
        $perPage = min(max((int) $request->input('per_page', 15), 10), 100);

        $requests = VehicleRequest::with(['requester:id,name', 'driver:id,name'])->latest();

        if (! $canViewAll) {
            if ($user->hasRole('DivisionChief')) {
                $requests->where(function ($q) use ($user) {
                    $q->where('requestor_id', $user->id)
                      ->orWhere('division_chief_id', $user->id);
                });
            } else {
                $requests->where('requestor_id', $user->id);
            }
        }

        // MySQL strict mode rejects DATE(date_needed) = '<non-date text>' with a
        // QueryException, so the date clause may only be added for date-shaped terms.
        $searchDate = null;
        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y'] as $format) {
            if ($search !== '' && \Carbon\Carbon::hasFormat($search, $format)) {
                $searchDate = \Carbon\Carbon::createFromFormat($format, $search)->format('Y-m-d');
                break;
            }
        }

        $requests
            ->when($search !== '', fn ($q) => $q->where(function ($inner) use ($search, $searchDate) {
                $inner->where('id', 'like', "%{$search}%")
                    ->orWhere('purpose', 'like', "%{$search}%")
                    ->orWhere('destination', 'like', "%{$search}%")
                    ->orWhere('vehicle_type', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->when($searchDate, fn ($q2) => $q2->orWhereDate('date_needed', $searchDate))
                    ->orWhereHas('requester', fn ($rq) => $rq->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('driver', fn ($dq) => $dq->where('name', 'like', "%{$search}%"));
            }));

        $requests = $requests->paginate($perPage)->withQueryString();

        // also fetch vehicles for dropdown (only available vehicles)
        $vehicles = \App\Models\Vehicle::where('status','!=','Under Repair')->orderBy('name')->get();

        // fetch users with DivisionChief role to allow requester to pick an approver
        $divisionChiefs = \App\Models\User::havingRole('DivisionChief')
            ->orderBy('name')
            ->get(['id','name']);

        $isDivisionChief = $user->hasRole('DivisionChief');

        // Server-side check: does this user have any OCD Approved (unrated) vehicle requests?
        $hasPendingCsm = VehicleRequest::where('requestor_id', $user->id)
            ->where('status', 'OCD Approved')
            ->exists();

        return Inertia::render('VehicleRequests/Index', [
            'requests'        => $requests,
            'vehicles'        => $vehicles,
            'divisionChiefs'  => $divisionChiefs,
            'filters'         => ['search' => $search, 'per_page' => $perPage],
            'isDivisionChief' => $isDivisionChief,
            'hasPendingCsm'   => $hasPendingCsm,
            'hasPin'          => ! empty($user->signature_pin),
            'signatureUri'    => $this->sigService->getSignatureDataUri($user),
        ]);
    }

    /**
     * Show the form for creating a new vehicle request.
     */
    public function create()
    {
        return redirect()->route('vehicle-requests.index');
    }

    /**
     * Store a new vehicle request
     */
    public function store(Request $request)
    {
        $request->validate([
            'purpose' => 'required|string|max:255',
                'destination' => 'required|string|max:255',
            // allow multiple dates as an array of dates
                'date_needed' => 'required|array|min:1',
            'date_needed.*' => 'date',
                'time_of_departure' => 'required|date_format:H:i',
                'eta' => 'required|date_format:H:i',
                'vehicle_type' => 'required|string|max:255',
                'passengers' => 'required|integer|min:1',
                'division_chief_id' => 'required|exists:users,id',
        ]);

        $user = $request->user();

        // prepare dates array
        $dates = is_array($request->input('date_needed')) ? $request->input('date_needed') : ($request->input('date_needed') ? [$request->input('date_needed')] : []);

        // conflict detection: ensure the requested vehicle isn't already booked for any of the requested dates/time
        $vehicleName = $request->input('vehicle_type');
        $timeStart = $request->input('time_of_departure');
        $timeEnd = $request->input('eta');
        $vehicleConflicts = [];
        if ($vehicleName && count($dates) > 0) {
            foreach ($dates as $d) {
                $existing = VehicleRequest::where('vehicle_type', $vehicleName)
                    ->whereNotIn('status', ['Declined', 'Cancelled'])
                    ->where(function ($q) use ($d) {
                        $q->whereDate('date_needed', $d)
                          ->orWhereJsonContains('date_needed_multiple', $d);
                    })
                    ->get();

                foreach ($existing as $ex) {
                    // treat missing times as conflict
                    if (empty($ex->time_of_departure) || empty($ex->eta) || empty($timeStart) || empty($timeEnd)) {
                        $vehicleConflicts[] = $d;
                        break;
                    }

                    // compare times (H:i)
                    try {
                        $exStart = Carbon::createFromFormat('H:i:s', $ex->time_of_departure)->format('H:i');
                        $exEnd = Carbon::createFromFormat('H:i:s', $ex->eta)->format('H:i');
                    } catch (\Throwable $e) {
                        $exStart = substr($ex->time_of_departure,0,5);
                        $exEnd = substr($ex->eta,0,5);
                    }
                    $nStart = Carbon::createFromFormat('H:i', $timeStart)->format('H:i');
                    $nEnd = Carbon::createFromFormat('H:i', $timeEnd)->format('H:i');

                    if ($nStart < $exEnd && $nEnd > $exStart) {
                        $vehicleConflicts[] = $d;
                        break;
                    }
                }
            }
        }

        if (! empty($vehicleConflicts)) {
            $datesStr = implode(', ', array_unique($vehicleConflicts));
            return redirect()->back()->withInput()->withErrors(['vehicle' => "The vehicle {$vehicleName} is already booked on: {$datesStr}"]);
        }

        $vr = VehicleRequest::create([
            'requestor_id' => $user->id,
            'purpose' => $request->input('purpose'),
            'destination' => $request->input('destination'),
            // store first date in legacy `date_needed` and full array in `date_needed_multiple`
            'date_needed' => $dates[0] ?? null,
            'date_needed_multiple' => $dates,
            'time_of_departure' => $request->input('time_of_departure'),
            'eta' => $request->input('eta'),
            'vehicle_type' => $request->input('vehicle_type'),
            'passengers' => $request->input('passengers') ?? 1,
            'division_chief_id' => $request->input('division_chief_id'),
            'status' => 'Pending',
        ]);

        // send notification email to selected division chief (if provided)
        if ($vr->division_chief_id) {
            $chief = User::find($vr->division_chief_id);
            if ($chief && $chief->email) {
                $approveUrl = URL::signedRoute('vehicle-requests.approve', ['vehicleRequest' => $vr->id, 'chief' => $chief->id], now()->addDays(7));
                $declineUrl = URL::signedRoute('vehicle-requests.decline', ['vehicleRequest' => $vr->id, 'chief' => $chief->id], now()->addDays(7));
                try {
                    Mail::to($chief->email)->queue(new VehicleRequestCreatedMail($vr, $approveUrl, $declineUrl));
                } catch (\Throwable $e) {
                    // log but don't fail the request creation
                    logger()->error('Failed to send vehicle request email', ['error' => $e->getMessage()]);
                }
            }
        }

        $this->performSign($request, VehicleRequest::class, $vr->id,
            'submission',
            "Vehicle Request #{$vr->id}",
            VehicleRequest::class . $vr->id . 'submission'
        );

        return redirect()->route('vehicle-requests.index');
    }

    // Authenticated in-app approval by logged-in Division Chief
    public function approveInApp(Request $request, VehicleRequest $vehicleRequest)
    {
        $user = $request->user();
        logger()->info('approveInApp called', ['user_id' => $user->id ?? null, 'role' => $user->getRoleName(), 'vehicle_request_id' => $vehicleRequest->id]);

        if (! $user || ! $user->hasPermission('vehicles.dc-approve')) {
            logger()->warning('approveInApp forbidden - not division chief', ['user_id' => $user->id ?? null]);
            return back()->with('error', 'You are not authorized to approve this request.');
        }

        // Allow if assigned chief OR if the acting user is the chief of the requester's division
        $canAct = false;
        if ($vehicleRequest->division_chief_id && (int) $vehicleRequest->division_chief_id === (int) $user->id) {
            $canAct = true;
        } else {
            $requester = $vehicleRequest->requester;
            if ($requester && $requester->division_id) {
                $isChiefOfRequesterDivision = \App\Models\Division::where('id', $requester->division_id)
                    ->where('division_chief_id', $user->id)
                    ->exists();
                if ($isChiefOfRequesterDivision) $canAct = true;
            }
        }

        if (! $canAct) {
            logger()->warning('approveInApp forbidden - not assigned nor chief of requester division', ['vehicle_request_id' => $vehicleRequest->id, 'assigned_chief' => $vehicleRequest->division_chief_id ?? null, 'user_id' => $user->id]);
            return back()->with('error', 'You are not authorized to approve this request.');
        }

        if ($vehicleRequest->status === 'Cancelled') {
            return back()->with('error', 'This request was cancelled and can no longer be acted on.');
        }

        if ($vehicleRequest->status === 'Pending FAD Approval') return back()->with('success', 'Already forwarded for FAD approval.');

        $vehicleRequest->status = 'Pending FAD Approval';
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Approved by Division Chief — pending FAD', route('vehicle-requests.index')); }

        $this->snapshots->recordApproval(
            approvable: $vehicleRequest,
            step:       ApprovalStep::REQ_DIVISION_CHIEF,
            sequence:   1,
            action:     'approved',
            approver:   $user,
        );

        $this->performSign($request, VehicleRequest::class, $vehicleRequest->id,
            'dc_approval',
            "Vehicle Request #{$vehicleRequest->id}",
            VehicleRequest::class . $vehicleRequest->id . 'dc_approval'
        );

        try {
            $fadUsers = \App\Models\User::select('id', 'email', 'position')
                ->where('position', 'like', '%FAD%')
                ->whereNotNull('email')
                ->get();
            foreach ($fadUsers as $fad) {
                try {
                    $approveUrl = URL::signedRoute('vehicle-requests.fad.approve', ['vehicleRequest' => $vehicleRequest->id, 'fad' => $fad->id], now()->addDays(7));
                    $declineUrl = URL::signedRoute('vehicle-requests.fad.decline', ['vehicleRequest' => $vehicleRequest->id, 'fad' => $fad->id], now()->addDays(7));
                    Mail::to($fad->email)->queue(new \App\Mail\VehicleRequestFADMail($vehicleRequest, $approveUrl, $declineUrl));
                } catch (\Throwable $e) {
                    logger()->error('Failed to send FAD vehicle request notification', ['error' => $e->getMessage(), 'fad_id' => $fad->id]);
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify FAD users after DC approval', ['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Vehicle request approved and forwarded to FAD for recommendation.');
    }

    public function declineInApp(Request $request, VehicleRequest $vehicleRequest)
    {
        $user = $request->user();
        logger()->info('declineInApp called', ['user_id' => $user->id ?? null, 'role' => $user->getRoleName(), 'vehicle_request_id' => $vehicleRequest->id]);

        if (! $user || ! $user->hasPermission('vehicles.dc-approve')) {
            logger()->warning('declineInApp forbidden - not division chief', ['user_id' => $user->id ?? null]);
            return back()->with('error', 'You are not authorized to decline this request.');
        }

        $canAct = false;
        if ($vehicleRequest->division_chief_id && (int) $vehicleRequest->division_chief_id === (int) $user->id) {
            $canAct = true;
        } else {
            $requester = $vehicleRequest->requester;
            if ($requester && $requester->division_id) {
                $isChiefOfRequesterDivision = \App\Models\Division::where('id', $requester->division_id)
                    ->where('division_chief_id', $user->id)
                    ->exists();
                if ($isChiefOfRequesterDivision) $canAct = true;
            }
        }

        if (! $canAct) {
            logger()->warning('declineInApp forbidden - not assigned nor chief of requester division', ['vehicle_request_id' => $vehicleRequest->id, 'assigned_chief' => $vehicleRequest->division_chief_id ?? null, 'user_id' => $user->id]);
            return back()->with('error', 'You are not authorized to decline this request.');
        }

        $data = $request->validate(['reason' => 'required|string|max:1000']);

        if (in_array($vehicleRequest->status, ['Approved','Declined','Cancelled'])) return back()->with('success', 'Already processed');

        $vehicleRequest->status = 'Declined';
        $vehicleRequest->decline_reason = $data['reason'];
        $vehicleRequest->declined_at = now();
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Rejected by Division Chief', route('vehicle-requests.index')); }

        $this->snapshots->recordApproval(
            approvable: $vehicleRequest,
            step:       ApprovalStep::REQ_DIVISION_CHIEF,
            sequence:   1,
            action:     'rejected',
            approver:   $user,
        );

        try {
                $requester = $vehicleRequest->requester;
            $requesterEmail = $requester?->email ?? null;
            if ($requesterEmail) {
                Mail::to($requesterEmail)->queue(new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'Declined', $vehicleRequest->decline_reason ?? null));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send vehicle request declined notification', ['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Vehicle request declined.');
    }

    /**
     * Approve vehicle request by Division Chief via signed link
     */
    public function approveByDivisionChief(Request $request, VehicleRequest $vehicleRequest, $chief)
    {
        // Signed route ensures URL integrity. Verify that the chief in the link matches the assigned approver.
        if ($vehicleRequest->division_chief_id && (int) $vehicleRequest->division_chief_id !== (int) $chief) {
            abort(403);
        }

        if (in_array($vehicleRequest->status, ['Pending FAD Approval', 'FAD Approved', 'OCD Approved', 'Cancelled'])) {
            return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => true]);
        }

        $vehicleRequest->status = 'Pending FAD Approval';
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Approved by Division Chief — pending FAD', route('vehicle-requests.index')); }

        // Record DC digital signature (signed email link acts as authentication factor)
        $chiefUser = \App\Models\User::find($chief);
        if ($chiefUser) {
            try {
                $this->sigService->sign(
                    signer:        $chiefUser,
                    signableType:  VehicleRequest::class,
                    signableId:    $vehicleRequest->id,
                    documentTitle: "Vehicle Request #{$vehicleRequest->id}",
                    contentToHash: VehicleRequest::class . $vehicleRequest->id . 'dc_approval',
                    metadata:      ['stage' => 'dc_approval', 'source' => 'email_link'],
                );
            } catch (\Throwable $e) {
                logger()->warning('DC email-link sign failed', ['error' => $e->getMessage(), 'vehicle_request_id' => $vehicleRequest->id]);
            }
        }

        // Notify FAD Chief users (next step after DC approval)
        $fadUsers = \App\Models\User::select('id', 'email', 'position')
            ->where('position', 'like', '%FAD%')
            ->whereNotNull('email')
            ->get();
        foreach ($fadUsers as $fad) {
            if (! $fad->email) continue;
            try {
                $approveUrl = URL::signedRoute('vehicle-requests.fad.approve', ['vehicleRequest' => $vehicleRequest->id, 'fad' => $fad->id], now()->addDays(7));
                $declineUrl = URL::signedRoute('vehicle-requests.fad.decline', ['vehicleRequest' => $vehicleRequest->id, 'fad' => $fad->id], now()->addDays(7));
                \Mail::to($fad->email)->queue(new \App\Mail\VehicleRequestFADMail($vehicleRequest, $approveUrl, $declineUrl));
            } catch (\Throwable $e) {
                \Log::error('Failed to send FAD vehicle request notification', ['error' => $e->getMessage()]);
            }
        }

        return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => false]);
    }

    /**
     * Show decline form for signed decline link
     */
    public function showDeclineForm(Request $request, VehicleRequest $vehicleRequest, $chief)
    {
        // Ensure the chief matches the assigned approver
        if ($vehicleRequest->division_chief_id && (int) $vehicleRequest->division_chief_id !== (int) $chief) {
            abort(403);
        }

        // If already approved (or cancelled), show the approved page
        if (in_array($vehicleRequest->status, ['Approved', 'Cancelled'])) {
            return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => true]);
        }

        // Build POST action preserving signature query parameters so signed middleware validates POST as well
        $postAction = route('vehicle-requests.decline.submit', ['vehicleRequest' => $vehicleRequest->id, 'chief' => $chief])
            . '?' . $request->getQueryString();

        return view('vehicle_request_decline', ['vehicleRequest' => $vehicleRequest, 'postAction' => $postAction]);
    }

    /**
     * OCD approve via signed link
     */
    public function approveByOCD(Request $request, VehicleRequest $vehicleRequest, $ocd)
    {
        // Signed route ensures integrity. No further role check here, as it's validated by signature.
        if (in_array($vehicleRequest->status, ['OCD Approved', 'Cancelled'])) {
            return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => true]);
        }

        $vehicleRequest->status = 'OCD Approved';
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Fully Approved — request scheduled', route('vehicle-requests.index')); }

        // Notify requester
        $requester = $vehicleRequest->requester;
        if ($requester && $requester->email) {
            try {
                \Mail::to($requester->email)->queue(new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'OCD Approved', null, 'Office of the Campus Director'));
            } catch (\Throwable $e) {
                \Log::error('Failed to send vehicle request OCD approved notification', ['error' => $e->getMessage()]);
            }
        }

        return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => false]);
    }

    public function showOcdDeclineForm(Request $request, VehicleRequest $vehicleRequest, $ocd)
    {
        // If already approved (or cancelled), show approved page
        if (in_array($vehicleRequest->status, ['Approved', 'OCD Approved', 'Cancelled'])) {
            return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => true]);
        }

        $postAction = route('vehicle-requests.ocd.decline.submit', ['vehicleRequest' => $vehicleRequest->id, 'ocd' => $ocd])
            . '?' . $request->getQueryString();

        return view('vehicle_request_decline', ['vehicleRequest' => $vehicleRequest, 'postAction' => $postAction]);
    }

    public function submitOcdDecline(Request $request, VehicleRequest $vehicleRequest, $ocd)
    {
        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        if (in_array($vehicleRequest->status, ['Approved','Declined','OCD Approved','Cancelled'])) {
            $reason = $vehicleRequest->decline_reason ?? '—';
            return view('vehicle_request_declined', ['vehicleRequest' => $vehicleRequest, 'reason' => $reason]);
        }

        $vehicleRequest->status = 'Declined';
        $vehicleRequest->decline_reason = $request->input('reason');
        $vehicleRequest->declined_at = now();
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Declined by OCD', route('vehicle-requests.index')); }

        // Notify requester
        $requester = $vehicleRequest->requester;
        if ($requester && $requester->email) {
            try {
                \Mail::to($requester->email)->queue(new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'Declined', $vehicleRequest->decline_reason, 'Office of the Campus Director'));
            } catch (\Throwable $e) {
                \Log::error('Failed to send vehicle request declined notification', ['error' => $e->getMessage()]);
            }
        }

        return view('vehicle_request_declined', ['vehicleRequest' => $vehicleRequest, 'reason' => $vehicleRequest->decline_reason]);
    }

    /**
     * Handle decline submission
     */
    public function submitDecline(Request $request, VehicleRequest $vehicleRequest, $chief)
    {
        // Ensure the chief matches the assigned approver
        if ($vehicleRequest->division_chief_id && (int) $vehicleRequest->division_chief_id !== (int) $chief) {
            abort(403);
        }

        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        // If already processed
        if (in_array($vehicleRequest->status, ['Approved','Declined','Cancelled'])) {
            $reason = $vehicleRequest->decline_reason ?? '—';
            return view('vehicle_request_declined', ['vehicleRequest' => $vehicleRequest, 'reason' => $reason]);
        }

        $vehicleRequest->status = 'Declined';
        $vehicleRequest->decline_reason = $request->input('reason');
        $vehicleRequest->declined_at = now();
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Rejected by Division Chief', route('vehicle-requests.index')); }

        // Notify requester via email (declined by Division Chief)
        $requester = $vehicleRequest->requester;
        if ($requester && $requester->email) {
            try {
                \Mail::to($requester->email)->queue(new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'Declined', $vehicleRequest->decline_reason, 'Division Chief'));
            } catch (\Throwable $e) {
                \Log::error('Failed to send vehicle request declined notification', ['error' => $e->getMessage()]);
            }
        }

        return view('vehicle_request_declined', ['vehicleRequest' => $vehicleRequest, 'reason' => $vehicleRequest->decline_reason]);
    }

    /**
     * Update the specified vehicle request (admin only)
     */
    public function update(Request $request, VehicleRequest $vehicleRequest)
    {
        $isAdmin = $request->user()->isSuperAdmin();
        if (! $isAdmin) {
            abort(403);
        }


        $request->validate([
            'purpose' => 'required|string|max:255',
            'destination' => 'required|string|max:255',
            'date_needed' => 'required|array|min:1',
            'date_needed.*' => 'date',
            'time_of_departure' => 'required|date_format:H:i',
            'eta' => 'required|date_format:H:i',
            'vehicle_type' => 'required|string|max:255',
            'passengers' => 'required|integer|min:1',
            'status' => 'nullable|string|max:255',
            'division_chief_id' => 'required|exists:users,id',
        ]);

        // Update both legacy single date and the new multiple dates json column
        $data = $request->only(['purpose','destination','vehicle_type','passengers','status','division_chief_id']);
        $dates = $request->input('date_needed');
        if (is_array($dates)) {
            $data['date_needed_multiple'] = $dates;
            $data['date_needed'] = $dates[0] ?? null;
        } else {
            $data['date_needed'] = $request->input('date_needed');
        }
        $data['time_of_departure'] = $request->input('time_of_departure');
        $data['eta'] = $request->input('eta');

        $vehicleRequest->update($data);

        return redirect()->route('vehicle-requests.index');
    }

    /**
     * Remove the specified vehicle request (admin only)
     */
    public function destroy(VehicleRequest $vehicleRequest)
    {
        $isAdmin = auth()->user()->isSuperAdmin();
        if (! $isAdmin) {
            abort(403);
        }
        $vehicleRequest->delete();
        return redirect()->route('vehicle-requests.index');
    }

    /**
     * Cancel a vehicle request — self-service for the requester, or the
     * GSU Head/Administrator on any request. Immediately frees the vehicle
     * for other bookers (see the `store()` conflict query above).
     */
    public function cancel(Request $request, VehicleRequest $vehicleRequest)
    {
        $user = $request->user();
        $isOwner = $user->id === $vehicleRequest->requestor_id;

        if (! $isOwner && ! $user->hasPermission('vehicles.manage')) {
            abort(403);
        }

        if (in_array($vehicleRequest->status, ['Declined', 'Cancelled'])) {
            return back()->with('error', 'This request has already been ' . strtolower($vehicleRequest->status) . '.');
        }

        $data = $request->validate([
            'cancel_reason' => ($isOwner ? 'nullable' : 'required') . '|string|max:500',
        ]);

        $vehicleRequest->status        = 'Cancelled';
        $vehicleRequest->cancel_reason = $data['cancel_reason'] ?? null;
        $vehicleRequest->cancelled_at  = now();
        $vehicleRequest->cancelled_by  = $user->id;
        $vehicleRequest->save();

        if (! $isOwner) {
            try {
                $requesterEmail = $vehicleRequest->requester?->email ?? null;
                if ($requesterEmail) {
                    Mail::to($requesterEmail)->queue(new \App\Mail\VehicleRequestStatusMail(
                        $vehicleRequest, 'Cancelled', $vehicleRequest->cancel_reason, $user->name
                    ));
                }
            } catch (\Throwable $e) {
                logger()->error('Failed to send vehicle request cancellation notification', ['error' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'Vehicle request cancelled.');
    }

    /**
     * Return JSON bookings for calendar display.
     * Includes both 'Approved' and 'OCD Approved' requests.
     */
    public function bookings(Request $request)
    {
        $rows = VehicleRequest::whereIn('status', ['Approved', 'OCD Approved'])
            ->with(['user'])
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $dates = [];
            if ($r->date_needed_multiple && is_array($r->date_needed_multiple) && count($r->date_needed_multiple) > 0) {
                $dates = $r->date_needed_multiple;
            } elseif ($r->date_needed) {
                $dates = [$r->date_needed];
            }
            foreach ($dates as $d) {
                $out[] = [
                    'id' => $r->id,
                    'vehicle_name' => $r->vehicle_type,
                    'plate_no' => optional(\App\Models\Vehicle::where('name', $r->vehicle_type)->first())->plate_no ?? null,
                    'date' => $d,
                    'start_time' => $r->time_of_departure,
                    'end_time' => $r->eta,
                    'purpose' => $r->purpose,
                    'status' => $r->status,
                ];
            }
        }

        return response()->json($out);
    }

    /**
     * Show a printable trip ticket (HTML) for a vehicle request.
     * Only accessible to Admin and GSU Head via route middleware.
     */
    public function printTicket(Request $request, VehicleRequest $vehicleRequest)
    {
        $user = $request->user();

        if (! $user->hasPermission('vehicles.manage')) {
            abort(403);
        }

        // Allow printing once OCD has approved (includes Completed requests)
        if (! in_array($vehicleRequest->status, ['OCD Approved', 'Completed'])) {
            abort(403, 'Request not ready for printing');
        }

        $vehicleRequest->load(['requester', 'driver', 'divisionChief']);

        $director    = User::havingRole('OCD')->first();
        $directorSig = $this->sigDataUri($director?->electronic_signature);

        $sigs = $this->loadSigsForPrint(VehicleRequest::class, $vehicleRequest->id);

        // Resolve requester signature as a data URI (S3-safe)
        $requesterSigUri = $this->sigService->getSignatureDataUri($vehicleRequest->user);

        // Resolve Division Chief signature as a data URI (S3-safe fallback)
        $dcSigUri = $sigs['dc_approval']['uri'] ?? null;
        if (! $dcSigUri) {
            $dcPath = $vehicleRequest->divisionChief?->electronic_signature ?? null;
            if ($dcPath) {
                $dcSigUri = $this->sigService->getImageDataUriFromPath($dcPath);
            }
        }

        // Resolve FAD Chief signature as a data URI (S3-safe fallback for older requests
        // that predate the FAD digital-signature step)
        $fadSigUri = null;
        if (! isset($sigs['fad_approval']['uri'])) {
            try {
                $fadDiv = \App\Models\Division::where(function ($q) {
                    $q->where('division_name', 'Finance and Administrative Division')
                      ->orWhere('division_name', 'Finance & Administrative Division')
                      ->orWhereRaw('lower(division_name) like ?', ['%finance%administrative%'])
                      ->orWhereRaw('lower(division_name) like ?', ['%finance%admin%']);
                })->first();
                $fadPath = $fadDiv?->divisionchief?->electronic_signature
                        ?? $fadDiv?->signature_path
                        ?? null;
                if ($fadPath) {
                    $fadSigUri = $this->sigService->getImageDataUriFromPath($fadPath);
                }
            } catch (\Throwable) {}
        }

        $verifyUrl = route('document.verify.doc', ['type' => 'vehicle', 'id' => $vehicleRequest->id]);
        $qrSvg     = base64_encode(\SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(120)->margin(1)->generate($verifyUrl));

        return view('vehicle_requests.print_ticket', [
            'request'         => $vehicleRequest,
            'director'        => $director,
            'directorSig'     => $directorSig,
            'sigs'            => $sigs,
            'requesterSigUri' => $requesterSigUri,
            'dcSigUri'        => $dcSigUri,
            'fadSigUri'       => $fadSigUri,
            'qrSvg'           => $qrSvg,
            'verifyUrl'       => $verifyUrl,
        ]);
    }

    private function sigDataUri(?string $storedPath): ?string
    {
        if (! $storedPath || $storedPath === '0') {
            return null;
        }

        $ext  = strtolower(pathinfo($storedPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif'         => 'image/gif',
            'webp'        => 'image/webp',
            default       => 'image/png',
        };

        foreach (['s3', 'public'] as $disk) {
            try {
                if (Storage::disk($disk)->exists($storedPath)) {
                    $contents = Storage::disk($disk)->get($storedPath);
                    if ($contents) {
                        return 'data:' . $mime . ';base64,' . base64_encode($contents);
                    }
                }
            } catch (\Throwable $e) {
                logger()->warning("VehicleRequestController: sig load failed on {$disk}", [
                    'path' => $storedPath, 'error' => $e->getMessage(),
                ]);
            }
        }

        return null;
    }

    /* =====================================================
     | DIVISION CHIEF IN-APP APPROVAL DASHBOARD
     |=====================================================*/
    public function divisionChiefApproval(Request $request)
    {
        $user = $request->user();
        if (! $user->hasPermission('vehicles.dc-approve')) {
            abort(403);
        }

        $search  = trim($request->query('search', ''));
        $perPage = min((int) $request->query('per_page', 15), 50);

        $requests = VehicleRequest::with('requester:id,name')
            ->where('status', 'Pending')
            ->where('division_chief_id', $user->id)
            ->when($search, fn ($q) => $q->where(function ($inner) use ($search) {
                $inner->where('purpose',     'like', "%{$search}%")
                      ->orWhere('destination', 'like', "%{$search}%")
                      ->orWhereHas('requester', fn ($u) => $u->where('name', 'like', "%{$search}%"));
            }))
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('VehicleRequests/DivisionChiefApproval', [
            'requests'     => $requests,
            'filters'      => ['search' => $search],
            'hasPin'       => ! empty($user->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($user),
        ]);
    }

    /* =====================================================
     | FAD IN-APP APPROVAL DASHBOARD
     |=====================================================*/
    public function fadApproval(Request $request)
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! str_contains($user->position ?? '', 'FAD')) {
            abort(403);
        }

        $search  = trim($request->query('search', ''));
        $perPage = min((int) $request->query('per_page', 15), 50);

        $requests = VehicleRequest::with('requester:id,name')
            ->where('status', 'Pending FAD Approval')
            ->when($search, fn ($q) => $q->where(function ($inner) use ($search) {
                $inner->where('purpose',      'like', "%{$search}%")
                      ->orWhere('destination', 'like', "%{$search}%")
                      ->orWhereHas('requester', fn ($u) => $u->where('name', 'like', "%{$search}%"));
            }))
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('VehicleRequests/FADApproval', [
            'requests'     => $requests,
            'filters'      => ['search' => $search],
            'hasPin'       => ! empty($user->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($user),
        ]);
    }

    public function fadApproveInApp(Request $request, VehicleRequest $vehicleRequest)
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! str_contains($user->position ?? '', 'FAD')) {
            return back()->with('error', 'You are not authorized to act on this request.');
        }

        if ($vehicleRequest->status === 'Cancelled') {
            return back()->with('error', 'This request was cancelled and can no longer be acted on.');
        }

        $request->validate(['action' => 'required|in:approve,reject']);

        if ($request->action === 'approve') {
            if ($vehicleRequest->status !== 'Pending FAD Approval') {
                return back()->with('error', 'This request is not pending FAD approval.');
            }

            $vehicleRequest->update(['status' => 'FAD Approved']);
            if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'FAD recommendation recorded', route('vehicle-requests.index')); }

            $this->snapshots->recordApproval(
                approvable: $vehicleRequest,
                step:       ApprovalStep::REQ_FAD,
                sequence:   2,
                action:     'approved',
                approver:   $user,
            );

            $this->performSign($request, VehicleRequest::class, $vehicleRequest->id,
                'fad_approval',
                "Vehicle Request #{$vehicleRequest->id}",
                VehicleRequest::class . $vehicleRequest->id . 'fad_approval'
            );

            // Notify GSU Head to assign driver (previously happened after DC approval)
            try {
                $gsuHeads = \App\Models\User::havingRole('GSU Head')->get();
                foreach ($gsuHeads as $gsuHead) {
                    if ($gsuHead->email) {
                        try {
                            Mail::to($gsuHead->email)->queue(new \App\Mail\VehicleRequestGSUHeadMail($vehicleRequest));
                        } catch (\Throwable $e) {
                            logger()->error('Failed to send GSU Head notification after FAD approval', ['error' => $e->getMessage()]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                logger()->error('Failed to notify GSU after FAD approval', ['error' => $e->getMessage()]);
            }
        } else {
            $vehicleRequest->update(['status' => 'Declined', 'decline_reason' => 'Declined by FAD.']);
            if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Declined by FAD', route('vehicle-requests.index')); }

            $this->snapshots->recordApproval(
                approvable: $vehicleRequest,
                step:       ApprovalStep::REQ_FAD,
                sequence:   2,
                action:     'rejected',
                approver:   $user,
            );

            try {
                if ($vehicleRequest->requester?->email) {
                    Mail::to($vehicleRequest->requester->email)->queue(
                        new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'Declined', 'Declined by FAD.', $user->name)
                    );
                }
            } catch (\Throwable $e) {
                logger()->error('Vehicle FAD declined email failed', ['error' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'FAD action recorded.');
    }

    /** Signed-link FAD approval from email */
    public function fadApproveByEmail(Request $request, VehicleRequest $vehicleRequest, $fad)
    {
        if (in_array($vehicleRequest->status, ['FAD Approved', 'OCD Approved', 'Cancelled'])) {
            return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => true]);
        }

        if ($vehicleRequest->status !== 'Pending FAD Approval') {
            return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => true]);
        }

        $vehicleRequest->status = 'FAD Approved';
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'FAD recommendation recorded', route('vehicle-requests.index')); }

        // Notify GSU Head to assign driver
        $gsuHeads = \App\Models\User::havingRole('GSU Head')->get();
        foreach ($gsuHeads as $gsuHead) {
            if ($gsuHead->email) {
                try {
                    \Mail::to($gsuHead->email)->queue(new \App\Mail\VehicleRequestGSUHeadMail($vehicleRequest));
                } catch (\Throwable $e) {
                    \Log::error('Failed to send GSU Head notification after FAD email approval', ['error' => $e->getMessage()]);
                }
            }
        }

        return view('vehicle_request_approved', ['vehicleRequest' => $vehicleRequest, 'already' => false]);
    }

    /** Signed-link FAD decline from email */
    public function fadDeclineByEmail(Request $request, VehicleRequest $vehicleRequest, $fad)
    {
        if (in_array($vehicleRequest->status, ['Declined', 'FAD Approved', 'OCD Approved', 'Cancelled'])) {
            return view('vehicle_request_declined', ['vehicleRequest' => $vehicleRequest, 'reason' => $vehicleRequest->decline_reason ?? '—']);
        }

        $vehicleRequest->status = 'Declined';
        $vehicleRequest->decline_reason = 'Declined by FAD.';
        $vehicleRequest->declined_at = now();
        $vehicleRequest->save();
        if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Declined by FAD', route('vehicle-requests.index')); }

        $requester = $vehicleRequest->requester;
        if ($requester?->email) {
            try {
                \Mail::to($requester->email)->queue(new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'Declined', 'Declined by FAD.', 'FAD Chief'));
            } catch (\Throwable $e) {
                \Log::error('Failed to send vehicle declined notification after FAD email decline', ['error' => $e->getMessage()]);
            }
        }

        return view('vehicle_request_declined', ['vehicleRequest' => $vehicleRequest, 'reason' => $vehicleRequest->decline_reason]);
    }

    /* =====================================================
     | OCD IN-APP APPROVAL DASHBOARD
     |=====================================================*/
    public function ocdApproval(Request $request)
    {
        $search  = trim($request->query('search', ''));
        $perPage = min((int) $request->query('per_page', 15), 50);

        $requests = VehicleRequest::with('requester:id,name')
            ->whereIn('status', ['FAD Approved', 'Approved']) // 'Approved' = legacy pre-FAD-step
            ->when($search, fn($q) => $q->where(function ($inner) use ($search) {
                $inner->where('purpose',     'like', "%{$search}%")
                      ->orWhere('destination','like', "%{$search}%")
                      ->orWhereHas('requester', fn($u) => $u->where('name', 'like', "%{$search}%"));
            }))
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('VehicleRequests/OCDApproval', [
            'requests'     => $requests,
            'filters'      => ['search' => $search],
            'hasPin'       => ! empty($request->user()->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($request->user()),
        ]);
    }

    public function approveByOCDInApp(Request $request, VehicleRequest $vehicleRequest)
    {
        if ($vehicleRequest->status === 'Cancelled') {
            return back()->with('error', 'This request was cancelled and can no longer be acted on.');
        }

        $request->validate(['action' => 'required|in:approve,reject']);

        if ($request->action === 'approve') {
            if (! in_array($vehicleRequest->status, ['FAD Approved', 'Approved'])) {
                return back()->with('error', 'This request is not yet ready for OCD approval.');
            }

            $vehicleRequest->update(['status' => 'OCD Approved']);
            if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Fully Approved — request scheduled', route('vehicle-requests.index')); }

            $this->snapshots->recordApproval(
                approvable: $vehicleRequest,
                step:       ApprovalStep::REQ_OCD,
                sequence:   4,
                action:     'approved',
                approver:   $request->user(),
            );

            $this->performSign($request, VehicleRequest::class, $vehicleRequest->id,
                'ocd_approval',
                "Vehicle Request #{$vehicleRequest->id}",
                VehicleRequest::class . $vehicleRequest->id . 'ocd_approval'
            );

            try {
                $requester = $vehicleRequest->requester;
                if ($requester?->email) {
                    \Mail::to($requester->email)->queue(
                        new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'OCD Approved', null, $request->user()->name)
                    );
                }
            } catch (\Throwable $e) {
                logger()->error('Vehicle OCD approved email failed', ['error' => $e->getMessage()]);
            }
        } else {
            $vehicleRequest->update(['status' => 'Declined', 'decline_reason' => 'Declined by OCD.']);
            if ($vehicleRequest->requester) { NotificationService::notifyUser($vehicleRequest->requester, 'Vehicle Request', "#{$vehicleRequest->id}", 'Declined by OCD', route('vehicle-requests.index')); }

            $this->snapshots->recordApproval(
                approvable: $vehicleRequest,
                step:       ApprovalStep::REQ_OCD,
                sequence:   4,
                action:     'rejected',
                approver:   $request->user(),
            );

            try {
                $requester = $vehicleRequest->requester;
                if ($requester?->email) {
                    \Mail::to($requester->email)->queue(
                        new \App\Mail\VehicleRequestStatusMail($vehicleRequest, 'Declined', 'Declined by OCD.', $request->user()->name)
                    );
                }
            } catch (\Throwable $e) {
                logger()->error('Vehicle OCD declined email failed', ['error' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'OCD action recorded.');
    }

    public function signCompletion(Request $request, VehicleRequest $vehicleRequest)
    {
        if ($vehicleRequest->requestor_id !== $request->user()->id) {
            abort(403);
        }

        $this->performSign(
            $request,
            VehicleRequest::class,
            $vehicleRequest->id,
            'completion',
            "Vehicle Request #{$vehicleRequest->id}",
            VehicleRequest::class . $vehicleRequest->id . 'completion'
        );

        return response()->json(['ok' => true]);
    }
}
