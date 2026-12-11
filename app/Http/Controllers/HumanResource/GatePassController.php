<?php

namespace App\Http\Controllers\HumanResource;

use App\Http\Controllers\Controller;
use App\Http\Traits\SignsDocuments;
use App\Services\DigitalSignatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use App\Mail\GatePassCreatedMail;
use App\Mail\GatePassDeclinedMail;
use App\Mail\GatePassStatusMail;
use App\Mail\GatePassCancellationRequestedMail;
use App\Mail\GatePassCancellationDecidedMail;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\User;
use App\Services\HR\GatePassPdfService;
use App\Services\HR\GatePassUnitHeadResolver;
use App\Support\GatePassForm;
use App\Services\HR\GatePassPresenter;
use App\Services\NotificationService;
use Inertia\Inertia;

class GatePassController extends Controller
{
    use SignsDocuments;

    public function __construct(private DigitalSignatureService $sigService) {}

    public function index(Request $request)
    {
        // Row scoping (nobody sees more than they should by falling through to a
        // catch-all):
        //   - Administrator / OCD / hr.gatepass.cancel.force holders (HR): every gate pass.
        //   - Everyone else: their own gate passes, plus — when they are the chief of
        //     one or more divisions — their divisions' Pending requests and any with a
        //     pending cancellation request awaiting their decision.
        $user = $request->user();
        $badge = $user?->badge_id;
        $hasBadge = $badge !== null && $badge !== '';

        $chiefDivisionIds = $user
            ? Division::where('division_chief_id', $user->id)->pluck('id')
            : collect();
        $isDivisionChief = $chiefDivisionIds->isNotEmpty();

        $seesAll = $user && (
            $user->isSuperAdmin()
            || $user->hasRole('OCD')
            || $user->hasPermission('hr.gatepass.cancel.force')
        );

        $base = fn () => GatePass::query()
            ->leftJoin('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
            ->leftJoin('divisions', 'divisions.id', '=', 'users.division_id')
            ->leftJoin('users as division_chief', 'division_chief.id', '=', 'divisions.division_chief_id')
            ->leftJoin('users as unit_head_user', 'unit_head_user.id', '=', 'gatepass.unit_head_id')
            ->leftJoin('users as hr_checker', 'hr_checker.id', '=', 'gatepass.hr_checked_by')
            ->select(
                'gatepass.*',
                'users.name as name',
                'users.position as position',
                'users.division_id as requester_division_id',
                'users.name as requester_name',
                'users.position as requester_position',
                'divisions.division_name as division_name',
                'division_chief.name as division_chief_name',
                'unit_head_user.name as unit_head_name',
                'hr_checker.name as hr_checked_by_name',
            );

        if ($seesAll) {
            $rows = $base()->orderByDesc('gatepass.id')->get();
        } else {
            $rows = collect();

            if ($isDivisionChief) {
                $rows = $rows->merge(
                    $base()
                        ->whereIn('users.division_id', $chiefDivisionIds)
                        ->where(function ($q) {
                            $q->where('gatepass.status', 'Pending')
                              ->orWhere('gatepass.cancellation_status', 'pending');
                        })
                        ->orderByDesc('gatepass.id')
                        ->get()
                );
            }

            // A Unit Head sees the passes routed to them (QMS 4.10), whatever else they hold.
            if ($user) {
                $rows = $rows->merge(
                    $base()
                        ->where('gatepass.unit_head_id', $user->id)
                        ->orderByDesc('gatepass.id')
                        ->get()
                );
            }

            if ($hasBadge) {
                $rows = $rows->merge(
                    $base()
                        ->whereRaw('CAST(gatepass.badgeNumber AS CHAR) = ?', [(string) $badge])
                        ->orderByDesc('gatepass.id')
                        ->get()
                );
            }

            $rows = $rows->unique('id')->sortByDesc('id')->values();
        }

        // Server-computed row flags so the page never has to guess from role names:
        //   is_own          — the viewer's own gate pass (never approvable by themselves)
        //   is_my_division  — someone else's gate pass in a division the viewer chiefs
        //   g               — display-ready facts (formatted date/time, division, approval timeline)
        $signatures = GatePassPresenter::signaturesFor($rows->pluck('id'));
        $userId = $user?->id;
        $rows = $rows->map(function ($r) use ($badge, $hasBadge, $chiefDivisionIds, $signatures, $userId) {
            $isOwn = $hasBadge && (string) $r->badgeNumber === (string) $badge;
            $r->setAttribute('is_own', $isOwn);
            $r->setAttribute('is_my_division', ! $isOwn && $chiefDivisionIds->contains($r->requester_division_id));
            $r->setAttribute('is_my_unit_head', ! $isOwn && $userId !== null && (int) $r->unit_head_id === $userId && $r->status === 'Unit Head Pending');
            $r->setAttribute('g', GatePassPresenter::present($r, $signatures->get($r->id, collect())));

            return $r;
        })->values();

        $divisionChief = null;
        if ($request->user() && $request->user()->division_id) {
            $division = DB::table('divisions')->where('id', $request->user()->division_id)->first();
            if ($division && !empty($division->division_chief_id)) {
                $chief = DB::table('users')->where('id', $division->division_chief_id)->first();
                if ($chief) {
                    $divisionChief = [
                        'id' => $chief->id,
                        'name' => $chief->name,
                        'position' => $chief->position ?? 'Division Chief',
                    ];
                }
            }
        }

        // also resolve the campus director (division named 'Office of the Campus Director')
        $director = null;
        $officeDivision = DB::table('divisions')->where('division_name', 'Office of the Campus Director')->first();
        if ($officeDivision && !empty($officeDivision->division_chief_id)) {
            $d = DB::table('users')->where('id', $officeDivision->division_chief_id)->first();
            if ($d) {
                $director = [
                    'id' => $d->id,
                    'name' => $d->name,
                    'position' => $d->position ?? 'Director',
                ];
            }
        }

        $user         = $request->user();
        $hasPin       = ! empty($user?->signature_pin);
        $signatureUri = $user ? $this->sigService->getSignatureDataUri($user) : null;
        $isForceCanceller = $user ? $user->hasPermission('hr.gatepass.cancel.force') : false;

        return Inertia::render('HumanResource/GatePass/Index', [
            'unreturned'        => $user ? app(\App\Services\HR\GatePassReturnService::class)->noticeFor($user) : null,
            'rows'              => $rows,
            'divisionChief'     => $divisionChief,
            'director'          => $director,
            'hasPin'            => $hasPin,
            'signatureUri'      => $signatureUri,
            'isForceCanceller'  => $isForceCanceller,
            'isDivisionChief'   => $isDivisionChief,
            // OCD (or an Administrator) gets a shortcut to the review queue, with how many are waiting.
            'ocdQueueCount'     => ($user && ($user->isSuperAdmin() || $user->hasRole('OCD')))
                ? GatePass::where('status', 'Division Approved')->count()
                : null,
        ]);
    }

    public function store(Request $request)
    {
        $input = $request->only([
            'controlno','badgeNumber','badgeID','gatepass_type','gatepass_timeout','gatepass_timein','gatepass_date','gatepass_datefiled','destination','purpose','date_time_approved','actual_timeout','actual_timein','time_consumed'
        ]);

        $validator = \Illuminate\Support\Facades\Validator::make($input, [
            'controlno' => 'nullable|string|max:50',
            'badgeNumber' => 'nullable|integer',
            'badgeID' => 'nullable|integer',
            'gatepass_type' => 'nullable|string|max:100',
            'gatepass_timeout' => 'nullable|string|max:50',
            'gatepass_timein' => 'nullable|string|max:50',
            // Gate passes may only be filed for today or a future date — never
            // a past date (backdating is not allowed).
            'gatepass_date' => 'nullable|date|after_or_equal:today',
            'gatepass_datefiled' => 'nullable|string|max:50',
            'destination' => 'nullable|string|max:255',
            'purpose' => 'nullable|string|max:1000',
            'date_time_approved' => 'nullable|string|max:100',
            'actual_timeout' => 'nullable|string|max:100',
            'actual_timein' => 'nullable|string|max:100',
            'time_consumed' => 'nullable|string|max:50',
        ], [
            'gatepass_date.after_or_equal' => 'Gate pass date cannot be in the past. Please select today or a future date.',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        // Auto-generate controlno if not provided, following legacy pattern YEAR-MON-####
        if (empty($data['controlno'])) {
            $last = GatePass::query()->select('controlno')->orderByDesc('id')->value('controlno');
            $year = now()->format('Y');
            $mon = now()->format('m');

            if (!$last) {
                $seq = 1;
            } else {
                $parts = explode('-', $last);
                $prevYear = $parts[0] ?? null;
                $prevSeq = isset($parts[2]) ? intval($parts[2]) : 0;
                if ($year != $prevYear) {
                    $seq = 1;
                } else {
                    $seq = $prevSeq + 1;
                }
            }

            // ensure uniqueness in case of race
            do {
                $rowid = sprintf('%04d', $seq);
                $candidate = $year . '-' . $mon . '-' . $rowid;
                $exists = GatePass::query()->where('controlno', $candidate)->exists();
                if ($exists) $seq++;
            } while ($exists);

            $data['controlno'] = $candidate;
        }

        // Normalize and prepare insert data to match migration columns.
        $insert = [];

        // controlno guaranteed to exist from earlier generation
        $insert['controlno'] = $data['controlno'] ?? '';

        // badgeNumber: use current authenticated user's badge_id from users table when available
        if ($request->user()) {
            $badgeNumber = $request->user()->badge_id ?? $request->user()->badgeNumber ?? $request->user()->badgeID ?? null;
        } else {
            // fallback to provided badgeID if user not authenticated (unlikely)
            $badgeNumber = $data['badgeID'] ?? null;
        }

        // gatepass.badgeNumber is NOT NULL — fail with a clear message instead of
        // a raw DB constraint violation when the requester has no badge on file.
        if ($badgeNumber === null) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => ['badgeNumber' => ['Your account has no Badge ID on file. Please contact HR/GSU to have one assigned before filing a Gate Pass.']],
            ], 422);
        }

        $insert['badgeNumber'] = $badgeNumber;

        // other fields - ensure keys exist (DB columns are non-nullable in migration)
        $insert['gatepass_type'] = $data['gatepass_type'] ?? '';
        $insert['gatepass_timeout'] = $data['gatepass_timeout'] ?? '';
        $insert['gatepass_timein'] = $data['gatepass_timein'] ?? '';
        $insert['gatepass_date'] = $data['gatepass_date'] ?? '';
        $insert['destination'] = $data['destination'] ?? '';
        $insert['purpose'] = $data['purpose'] ?? '';
        $insert['date_time_approved'] = $data['date_time_approved'] ?? '';
        $insert['actual_timeout'] = $data['actual_timeout'] ?? '';
        $insert['actual_timein'] = $data['actual_timein'] ?? '';
        $insert['time_consumed'] = $data['time_consumed'] ?? '';

        // Determine whether to bypass Division Chief approval:
        // - Division Chief's own gatepass goes directly to OCD (no self-approval)
        // - Staff from the Office of the Campus Director (OCD division) also go directly to OCD
        $submitter        = $request->user();
        $submitterDivision = ($submitter && $submitter->division_id)
            ? DB::table('divisions')->where('id', $submitter->division_id)->first()
            : null;
        $isOCDDivision = $submitterDivision &&
            strtolower(trim($submitterDivision->division_name)) === strtolower('Office of the Campus Director');
        $bypassDivisionChief = $submitter && (
            $submitter->hasRole('DivisionChief')
            || $isOCDDivision
            || Division::where('division_chief_id', $submitter->id)->exists()
        );

        // QMS 4.10 routing. A Division Chief / OCD request goes to the Campus Director. Everyone else goes to
        // their Unit Head first when they have one, otherwise straight to the Division Chief.
        $unitHead = (! $bypassDivisionChief && $submitter)
            ? app(GatePassUnitHeadResolver::class)->for($submitter)
            : null;
        // A Unit Head who is also the requester's Division Chief would approve the same pass twice: skip the step.
        if ($unitHead && $submitterDivision && (int) $submitterDivision->division_chief_id === (int) $unitHead->id) {
            $unitHead = null;
        }

        // Status is always computed server-side — never trust client-supplied status.
        $insert['status'] = $bypassDivisionChief ? 'Division Approved' : ($unitHead ? 'Unit Head Pending' : 'Pending');
        $insert['unit_head_id'] = $unitHead?->id;
        // Controlled form: passes filed from this release on print on Rev2 (older ones keep Rev1).
        $insert['form_rev'] = GatePassForm::REV2;

        $this->requirePin($request);

        $created = GatePass::create($insert);
        $id = $created->id;

        // Fetch the created gatepass and include the requestor's name (if available)
        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        // Notification routing: bypass cases go straight to OCD; others go to their Division Chief.
        try {
            if ($bypassDivisionChief) {
                $ocdUsers = User::havingRole('OCD')->get();
                foreach ($ocdUsers as $ocd) {
                    if (!empty($ocd->email)) {
                        $approveUrl = URL::signedRoute('gatepass.ocd.approve', ['id' => $id, 'ocd' => $ocd->id], now()->addDays(7));
                        $declineUrl = URL::signedRoute('gatepass.ocd.decline', ['id' => $id, 'ocd' => $ocd->id], now()->addDays(7));
                        Mail::to($ocd->email)->send(new GatePassCreatedMail($row, $approveUrl, $declineUrl, $ocd->name, true));
                    }
                }
            } elseif ($unitHead) {
                // Has a Unit Head → they check and sign first (in-app, with their signing PIN).
                if (! empty($unitHead->email)) {
                    $reviewUrl = route('gatepass.index');
                    Mail::to($unitHead->email)->send(new GatePassCreatedMail($row, $reviewUrl, null, $unitHead->name, true, 'Unit Head'));
                }
            } elseif ($submitter && $submitter->division_id) {
                // Regular staff/faculty → notify their Division Chief
                $division = $submitterDivision; // already resolved above
                if ($division && !empty($division->division_chief_id)) {
                    $chief = DB::table('users')->where('id', $division->division_chief_id)->first();
                    if ($chief && !empty($chief->email)) {
                        $approveUrl = URL::signedRoute('gatepass.approve', ['id' => $id, 'chief' => $chief->id], now()->addDays(7));
                        $declineUrl = URL::signedRoute('gatepass.decline', ['id' => $id, 'chief' => $chief->id], now()->addDays(7));
                        Mail::to($chief->email)->send(new GatePassCreatedMail($row, $approveUrl, $declineUrl, $chief->name));
                    }
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send gatepass notification', ['error' => $e->getMessage()]);
            report($e);
        }

        $this->performSign($request, GatePass::class, (int) $id,
            'submission',
            "Gate Pass #{$id}",
            'GatePass' . $id . 'submission'
        );

        return response()->json(['row' => $row], 201);
    }

    public function update(Request $request, $id)
    {
        $input = $request->only([
            'controlno','badgeID','gatepass_type','gatepass_timeout','gatepass_timein','gatepass_date','gatepass_datefiled','destination','purpose','date_time_approved','actual_timeout','actual_timein','time_consumed','status','decline_reason','date_time_declined'
        ]);

        $validator = \Illuminate\Support\Facades\Validator::make($input, [
            'controlno' => 'nullable|string|max:50',
            'badgeID' => 'nullable|integer',
            'gatepass_type' => 'nullable|string|max:100',
            'gatepass_timeout' => 'nullable|string|max:50',
            'gatepass_timein' => 'nullable|string|max:50',
            // Gate passes may only be edited to today or a future date — never
            // backdated, even while still Pending.
            'gatepass_date' => 'nullable|date|after_or_equal:today',
            'gatepass_datefiled' => 'nullable|string|max:50',
            'destination' => 'nullable|string|max:255',
            'purpose' => 'nullable|string|max:1000',
            'date_time_approved' => 'nullable|string|max:100',
            'date_time_declined' => 'nullable|string|max:100',
            'decline_reason' => 'nullable|string|max:1000',
            'actual_timeout' => 'nullable|string|max:100',
            'actual_timein' => 'nullable|string|max:100',
            'time_consumed' => 'nullable|string|max:50',
            'status' => 'nullable|string|max:50',
        ], [
            'gatepass_date.after_or_equal' => 'Gate pass date cannot be in the past. Please select today or a future date.',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        // Prevent DivisionChief (or other approvers) from changing the requestor's badgeNumber.
        // Fetch existing row to preserve fields not provided.
        $existing = GatePass::find($id);
        if (!$existing) {
            return response()->json(['message' => 'Not found'], 404);
        }

        // Authorization is relationship-based, not role-name-based. What a caller may
        // change depends on how they relate to THIS gate pass:
        //   - Administrator / OCD ............ anything (unchanged behaviour)
        //   - The owner ...................... the request form fields, while still Pending
        //   - Chief of the requester's division  approve/decline a Pending gate pass
        //                                      (never their own — no self-approval)
        //   - HR-level (not just a chief) .... record actual time out/in
        $user = $request->user();
        abort_unless($user, 401);
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        
        // Full access is never delegated: a delegate approves through the Division Chief branch below, nothing wider.
        $isFullAccess = $user->isSuperAdmin() || $user->hasRole('OCD');
        $isOwner      = $user->badge_id !== null && $user->badge_id !== ''
            && (string) $user->badge_id === (string) $existing->badgeNumber;

        if (! $isFullAccess) {
            $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $existing->badgeNumber])->first();
            $isRequesterChief = ! $isOwner
                && $requester
                && $requester->division_id
                && Division::where('division_chief_id', $authority->id)->where('id', $requester->division_id)->exists();
            $isChiefOfAny = Division::where('division_chief_id', $user->id)->exists();
            $canRecordActual = ! $isOwner && (
                $user->hasPermission('hr.gatepass.cancel.force')
                || $user->hasPermission('hr.gatepass.returns.manage')
                || ($user->hasPermission('hr.gatepass.approve') && ! $isChiefOfAny)
            );

            $allowed = [];

            if ($isOwner && in_array($existing->status, ['Pending', 'Unit Head Pending'], true)) {
                $allowed = array_merge($allowed, [
                    'gatepass_type', 'gatepass_timeout', 'gatepass_timein', 'gatepass_date', 'destination', 'purpose',
                ]);
            }

            if ($isRequesterChief && isset($data['status'])) {
                if ($existing->status !== 'Pending') {
                    return response()->json(['message' => 'This gate pass is no longer pending, so it cannot be approved or declined here.'], 422);
                }
                if (! in_array($data['status'], ['Division Approved', 'Approved', 'Division Declined'], true)) {
                    return response()->json(['message' => 'A Division Chief can only approve or decline a gate pass.'], 422);
                }
                // QMS 4.10: the Division Chief's approval is the final one ('Division Approved' is what the
                // client has always sent for it; it is stored as 'Approved').
                if ($data['status'] === 'Division Approved') {
                    $data['status'] = 'Approved';
                }
                // Check the signing PIN BEFORE saving the status, so a wrong PIN can't leave an approved pass with no signature.
                if ($data['status'] === 'Approved') {
                    $this->requirePin($request);
                }
                $allowed = array_merge($allowed, ['status', 'decline_reason', 'date_time_approved', 'date_time_declined']);
            }

            if ($canRecordActual) {
                $allowed = array_merge($allowed, ['actual_timeout', 'actual_timein', 'time_consumed']);
            }

            abort_if($allowed === [], 403, 'You are not allowed to change this gate pass.');

            // Drop everything the caller isn't entitled to touch (incl. status, badgeNumber, controlno).
            $data = array_intersect_key($data, array_flip($allowed));
        }

        // If the Division Chief provided a decline reason, save it in the
        // `remarks` column so the reason is preserved on the record.
        if (isset($data['status']) && $data['status'] === 'Division Declined') {
            if (!empty($data['decline_reason'])) {
                $data['remarks'] = $data['decline_reason'];
            }
        }
        if (isset($data['decline_reason'])) unset($data['decline_reason']);

        // remove any incoming badgeID to avoid attempting to update a non-existent column
        if (isset($data['badgeID'])) unset($data['badgeID']);

        // A cleared time box arrives as null (empty strings are converted), but these columns are NOT NULL.
        foreach (['actual_timeout', 'actual_timein', 'time_consumed'] as $column) {
            if (array_key_exists($column, $data)) {
                $data[$column] ??= '';
            }
        }

        // Only keep keys that correspond to actual DB columns to avoid SQL errors
        // when migrations (e.g., adding `remarks`) haven't been applied yet.
        $availableColumns = Schema::getColumnListing('gatepass');
        $filteredData = array_intersect_key($data, array_flip($availableColumns));

        // Only update columns provided in $filteredData; preserve others by merging with existing values.
        $update = array_merge($existing->getAttributes(), $filteredData, ['updated_at' => now()]);
        // Remove id from update payload if present
        if (isset($update['id'])) unset($update['id']);

        // QMS 4.10 steps 5-6: once HR has the departure time of a finally approved pass it is checked — record
        // who and when. The return time is optional: not every official trip comes back to campus.
        $recordsActual = array_key_exists('actual_timeout', $filteredData) || array_key_exists('actual_timein', $filteredData);
        if ($recordsActual && trim((string) ($update['actual_timeout'] ?? '')) === '') {
            $update['hr_checked_by'] = null;
            $update['hr_checked_at'] = null;
        } elseif ($recordsActual && ! $isOwner && in_array($existing->status, GatePass::FINAL_STATUSES, true)) {
            $update['hr_checked_by'] = $user->id;
            $update['hr_checked_at'] = now();
        }

        if (($data['status'] ?? null) === 'Division Approved') {
            $this->requirePin($request);
        }

        GatePass::where('id', $id)->update($update);
        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        // When actual times are recorded, corrected or cleared, re-apply the DTR deduction.
        // recompute() derives the deduction live from this table, so it's safe to
        // call again on a later correction — not just the first recording.
        $actualTimeoutChanged = trim($existing->actual_timeout ?? '') !== trim($update['actual_timeout'] ?? '');
        $actualTimeinChanged  = trim($existing->actual_timein  ?? '') !== trim($update['actual_timein']  ?? '');

        if ($actualTimeoutChanged || $actualTimeinChanged) {
            try {
                $gateDate = \Carbon\Carbon::parse($existing->gatepass_date)->toDateString();
                $user     = User::whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $existing->badgeNumber])->first();
                if ($user && $gateDate) {
                    app(\App\Services\HR\DTRService::class)->applyGatepassToDate($user->id, $gateDate);
                }
            } catch (\Throwable $e) {
                logger()->warning('Failed to apply gate pass deduction to DTR', [
                    'gatepass_id' => $id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // If Division Chief declined via in-app update, notify requester by email
        try {
            if (isset($data['status']) && $data['status'] === 'Division Declined') {
                $requester = DB::table('users')->whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $row->badgeNumber])->first();
                $reason = $update['remarks'] ?? $row->remarks ?? null;
                if ($requester && ! empty($requester->email)) {
                    Mail::to($requester->email)->send(new GatePassDeclinedMail($row, $reason));
                }
            }
            // Division Chief approved (final): sign it and tell the requester. No Campus Director step any more.
            if (isset($data['status']) && $data['status'] === 'Approved' && ! $isFullAccess) {
                $this->performSign($request, GatePass::class, (int) $id,
                    'dc_approval',
                    "Gate Pass #{$id}",
                    'GatePass' . $id . 'dc_approval'
                );
                $requesterUser = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
                if ($requesterUser?->email) {
                    Mail::to($requesterUser->email)->send(new GatePassStatusMail($row, 'Approved', null, 'Division Chief'));
                }
                if ($requesterUser) {
                    NotificationService::notifyUser($requesterUser, 'Gate Pass', $row->controlno, 'Approved by Division Chief', route('gatepass.index'));
                }
            }
            // A full-access user setting the legacy 'Division Approved' status still hands off to the OCD.
            if (isset($data['status']) && $data['status'] === 'Division Approved') {
                $this->performSign($request, GatePass::class, (int) $id,
                    'dc_approval',
                    "Gate Pass #{$id}",
                    'GatePass' . $id . 'dc_approval'
                );

                try {
                    $notifyUsers = DB::table('users')->where('role_id', 7)->get();
                    foreach ($notifyUsers as $u) {
                        if (!empty($u->email)) {
                            try {
                                $approveUrl = URL::signedRoute('gatepass.ocd.approve', ['id' => $id, 'ocd' => $u->id], now()->addDays(7));
                                $declineUrl = URL::signedRoute('gatepass.ocd.decline', ['id' => $id, 'ocd' => $u->id], now()->addDays(7));
                                Mail::to($u->email)->send(new GatePassStatusMail($row, 'Division Approved', null, 'Division Chief', $approveUrl, $declineUrl, $u->name));
                            } catch (\Throwable $e) {
                                logger()->error('Failed to send gatepass notification to role_id=7 (in-app)', ['error' => $e->getMessage(), 'user_id' => $u->id]);
                                report($e);
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    logger()->error('Failed to notify role_id=7 users after division approval (in-app)', ['error' => $e->getMessage()]);
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send gatepass declined notification (in-app)', ['error' => $e->getMessage(), 'id' => $id]);
            report($e);
        }

        return response()->json(['row' => $row]);
    }

    /**
     * Permanently delete a gate pass. Locked down to Administrator-only, and
     * only while still Pending (nothing has happened yet, so there's nothing
     * to reverse). Anything past that point — already routed to a Division
     * Chief/OCD, or already used — must go through the cancellation flow so
     * there's an approval trail and any DTR deduction gets reversed.
     */
    public function destroy(Request $request, $id)
    {
        $row = GatePass::find($id);
        if (! $row) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $user = $request->user();
        abort_unless($user?->isSuperAdmin(), 403, 'Only an Administrator can permanently delete a gate pass.');

        if ($row->status !== 'Pending') {
            return response()->json(['message' => 'Only a Pending gate pass can be deleted. Use Cancel for anything already in progress.'], 422);
        }

        $row->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Render a printable gate pass as a Blade view.
     */
    /** The old print page is now a PDF; keep the URL working for bookmarks and old emails. */
    public function printView(Request $request, $id)
    {
        return redirect()->route('gatepass.pdf', ['id' => $id]);
    }

    /** The gate pass on its controlled form (Rev1 or Rev2 by the pass date), as an inline PDF. */
    public function pdf(Request $request, $id)
    {
        $row = GatePass::find($id);
        abort_if(! $row, 404);
        abort_unless($this->canViewPdf($request->user(), $row), 403, 'You are not allowed to open this gate pass.');

        $bytes = GatePassPdfService::render((int) $id);
        $controlno = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) GatePass::where('id', $id)->value('controlno')) ?: $id;

        return response($bytes, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Gate-Pass-'.$controlno.'.pdf"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    /**
     * Approve gatepass by Division Chief via signed link
     */
    public function approveByDivisionChief(Request $request, $id, $chief)
    {
        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();
        if (! $row) abort(404);

        // verify chief matches requester's division chief if available
        $requester = DB::table('users')->whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $row->badgeNumber])->first();
        if ($requester && $requester->division_id) {
            $division = DB::table('divisions')->where('id', $requester->division_id)->first();
            if ($division && ! empty($division->division_chief_id) && (int) $division->division_chief_id !== (int) $chief) {
                abort(403);
            }
        }

        if (in_array($row->status, ['Division Approved', 'Approved', 'OCD Approved'], true)) {
            return view('gatepass_approved', ['gatepass' => $row, 'already' => true]);
        }
        // Only a pass waiting on the Division Chief ('Pending') can be approved here — not one still with the Unit Head.
        if ($row->status !== 'Pending') {
            return view('gatepass_unavailable', ['gatepass' => $row, 'details' => GatePassPresenter::forMail($row)]);
        }

        // QMS 4.10: the Division Chief's approval is final.
        GatePass::where('id', $id)->update(['status' => 'Approved', 'date_time_approved' => now(), 'updated_at' => now()]);
        $chiefUser = User::find($chief);
        if ($chiefUser) {
            try {
                $this->sigService->sign(
                    signer:        $chiefUser,
                    signableType:  GatePass::class,
                    signableId:    (int) $id,
                    documentTitle: "Gate Pass #{$id}",
                    contentToHash: 'GatePass' . $id . 'dc_approval',
                    metadata:      ['stage' => 'dc_approval'],
                );
            } catch (\Throwable $e) {
                logger()->error('Failed to record Division Chief signature on gate pass', ['error' => $e->getMessage(), 'id' => $id]);
            }
        }
        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        try {
            $requester = DB::table('users')->whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $row->badgeNumber])->first();
            if ($requester && ! empty($requester->email)) {
                Mail::to($requester->email)->send(new GatePassStatusMail($row, 'Approved', null, 'Division Chief'));
            }
            if ($requester && ($requesterUser = User::find($requester->id))) {
                NotificationService::notifyUser($requesterUser, 'Gate Pass', $row->controlno, 'Approved by Division Chief', route('gatepass.index'));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify requester after Division Chief approval', ['error' => $e->getMessage(), 'id' => $id]);
            report($e);
        }

        return view('gatepass_approved', ['gatepass' => $row, 'already' => false]);
    }

    /**
     * Show decline form for signed decline link
     */
    public function showDeclineForm(Request $request, $id, $chief)
    {
        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();
        if (! $row) abort(404);

        if (in_array($row->status, ['Division Approved', 'Approved', 'OCD Approved'], true)) {
            return view('gatepass_approved', ['gatepass' => $row, 'already' => true]);
        }
        if ($row->status !== 'Pending') {
            return view('gatepass_unavailable', ['gatepass' => $row, 'details' => GatePassPresenter::forMail($row)]);
        }

        $postAction = route('gatepass.decline.submit', ['id' => $id, 'chief' => $chief])
            . '?' . $request->getQueryString();

        return view('gatepass_decline', ['gatepass' => $row, 'postAction' => $postAction, 'details' => GatePassPresenter::forMail($row)]);
    }

    /**
     * Handle decline submitted from signed decline form
     */
    public function submitDecline(Request $request, $id, $chief)
    {
        $request->validate(['reason' => 'required|string|max:1000']);

        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();
        if (! $row) abort(404);

        if (in_array($row->status, ['Division Approved', 'Approved', 'OCD Approved', 'Division Declined', 'Unit Head Declined', 'OCD Declined'], true)) {
            $reason = $row->remarks ?? '—';
            return view('gatepass_declined', ['gatepass' => $row, 'reason' => $reason]);
        }
        if ($row->status !== 'Pending') {
            return view('gatepass_unavailable', ['gatepass' => $row, 'details' => GatePassPresenter::forMail($row)]);
        }

        $updatePayload = [
            'status' => 'Division Declined',
            'remarks' => $request->input('reason'),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('gatepass', 'date_time_declined')) {
            $updatePayload['date_time_declined'] = now();
        }

        GatePass::where('id', $id)->update($updatePayload);

        $row = GatePass::find($id);

        // Attempt to notify requester by email (best-effort) using a Mailable
        try {
            $requester = DB::table('users')->whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $row->badgeNumber])->first();
            if ($requester && ! empty($requester->email)) {
                Mail::to($requester->email)->send(new GatePassDeclinedMail($row, $request->input('reason')));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify gatepass requester after decline', ['error' => $e->getMessage(), 'id' => $id]);
            report($e);
        }

        return view('gatepass_declined', ['gatepass' => $row, 'reason' => $request->input('reason')]);
    }

    /**
     * OCD approve via signed link
     */
    /**
     * GET of the emailed approve link. It only SHOWS the gate pass with Approve / Decline buttons; nothing
     * changes until the OCD presses Approve (POST below). A mail scanner or link preview that opens the
     * link therefore can't approve the pass.
     */
    public function showOcdReview(Request $request, $id, $ocd)
    {
        $row = GatePass::find($id);
        if (! $row) abort(404);

        if ($row->status === 'OCD Approved') {
            return view('gatepass_approved', ['gatepass' => $row, 'already' => true]);
        }
        $blocked = $this->ocdLinkBlocked($row, $ocd);
        if ($blocked) return $blocked;

        return view('gatepass_ocd_review', [
            'gatepass'   => $row,
            'details'    => GatePassPresenter::forMail($row),
            'postAction' => route('gatepass.ocd.approve.submit', ['id' => $id, 'ocd' => $ocd]) . '?' . $request->getQueryString(),
            'declineUrl' => URL::signedRoute('gatepass.ocd.decline', ['id' => $id, 'ocd' => $ocd], now()->addDays(7)),
        ]);
    }

    public function approveByOCD(Request $request, $id, $ocd)
    {
        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();
        if (! $row) abort(404);

        if ($row->status === 'OCD Approved') {
            return view('gatepass_approved', ['gatepass' => $row, 'already' => true]);
        }
        $blocked = $this->ocdLinkBlocked($row, $ocd);
        if ($blocked) return $blocked;

        GatePass::where('id', $id)->update(['status' => 'OCD Approved', 'updated_at' => now()]);

        $ocdUser = User::find($ocd);
        if ($ocdUser) {
            try {
                $this->sigService->sign(
                    signer:        $ocdUser,
                    signableType:  GatePass::class,
                    signableId:    (int) $id,
                    documentTitle: "Gate Pass #{$id}",
                    contentToHash: 'GatePass' . $id . 'ocd_approval',
                    metadata:      ['stage' => 'ocd_approval'],
                );
            } catch (\Throwable $e) {
                logger()->error('Failed to record OCD signature on gate pass', ['error' => $e->getMessage(), 'id' => $id]);
            }
        }

        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        try {
            $requester = DB::table('users')->whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $row->badgeNumber])->first();
            if ($requester && !empty($requester->email)) {
                Mail::to($requester->email)->send(new GatePassStatusMail($row, 'OCD Approved', null, 'Office of the Campus Director'));
            }
            if ($requester) {
                $user = User::find($requester->id);
                if ($user) {
                    NotificationService::notifyUser($user, 'Gate Pass', $row->controlno, 'Approved by OCD', route('gatepass.index'));
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send OCD-approved notification to requester', ['error' => $e->getMessage(), 'id' => $id]);
            report($e);
        }

        return view('gatepass_approved', ['gatepass' => $row, 'already' => false]);
    }

    /**
     * Guards shared by the signed OCD links. Returns a response when the link must not be used
     * (the pass isn't waiting for the OCD any more, or the link belongs to the employee who filed it).
     */
    private function ocdLinkBlocked($row, $ocd)
    {
        $actor = is_numeric($ocd) ? User::find((int) $ocd) : null;
        if ($actor && $this->isRequester($actor, $row)) {
            abort(403, \App\Http\Middleware\NoSelfApproval::MESSAGE);
        }

        if ($row->status !== 'Division Approved') {
            return view('gatepass_unavailable', [
                'gatepass' => $row,
                'details'  => GatePassPresenter::forMail($row),
            ]);
        }

        return null;
    }

    public function showOcdDeclineForm(Request $request, $id, $ocd)
    {
        $row = GatePass::find($id);
        if (! $row) abort(404);

        if ($row->status === 'OCD Approved') {
            return view('gatepass_approved', ['gatepass' => $row, 'already' => true]);
        }
        $blocked = $this->ocdLinkBlocked($row, $ocd);
        if ($blocked) return $blocked;

        $postAction = route('gatepass.ocd.decline.submit', ['id' => $id, 'ocd' => $ocd]) . '?' . $request->getQueryString();
        return view('gatepass_decline', ['gatepass' => $row, 'postAction' => $postAction, 'details' => GatePassPresenter::forMail($row)]);
    }

    public function submitOcdDecline(Request $request, $id, $ocd)
    {
        $request->validate(['reason' => 'required|string|max:1000']);

        $row = GatePass::find($id);
        if (! $row) abort(404);

        if (in_array($row->status, ['OCD Approved','OCD Declined'])) {
            $reason = $row->remarks ?? '—';
            return view('gatepass_declined', ['gatepass' => $row, 'reason' => $reason]);
        }
        $blocked = $this->ocdLinkBlocked($row, $ocd);
        if ($blocked) return $blocked;

        $updatePayload = ['status' => 'OCD Declined', 'remarks' => $request->input('reason'), 'updated_at' => now()];
        if (Schema::hasColumn('gatepass', 'date_time_declined')) $updatePayload['date_time_declined'] = now();
        GatePass::where('id', $id)->update($updatePayload);

        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        try {
            $requester = DB::table('users')->whereRaw("CAST(badge_id AS CHAR) = ?", [(string) $row->badgeNumber])->first();
            if ($requester && !empty($requester->email)) {
                Mail::to($requester->email)->send(new GatePassStatusMail($row, 'OCD Declined', $request->input('reason'), 'Office of the Campus Director'));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify requester after OCD decline', ['error' => $e->getMessage(), 'id' => $id]);
            report($e);
        }

        return view('gatepass_declined', ['gatepass' => $row, 'reason' => $request->input('reason')]);
    }

    /* =====================================================
     | OCD IN-APP APPROVAL DASHBOARD
     |=====================================================*/
    public function ocdApproval(Request $request)
    {
        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasRole('OCD')), 403, 'Only the Office of the Campus Director can review gate passes at this stage.');

        $search  = trim($request->query('search', ''));
        $perPage = \App\Support\PerPage::resolve(15, 50);

        $query = GatePassPresenter::baseQuery()
            ->whereNotNull('users.id')
            ->where('gatepass.status', 'Division Approved');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('gatepass.purpose', 'like', "%{$search}%")
                  ->orWhere('gatepass.destination', 'like', "%{$search}%")
                  ->orWhere('gatepass.controlno', 'like', "%{$search}%")
                  ->orWhere('users.name', 'like', "%{$search}%");
            });
        }

        // Soonest gate pass date first: that is the one the Director needs to decide on before the employee leaves.
        // A pass with no date sorts last.
        $requests = $query
            ->orderByRaw("gatepass.gatepass_date = '' asc")
            ->orderBy('gatepass.gatepass_date')
            ->orderBy('gatepass.created_at')
            ->paginate($perPage)
            ->withQueryString();

        $signatures = GatePassPresenter::signaturesFor($requests->getCollection()->pluck('id'));
        $requests->setCollection(
            $requests->getCollection()->map(fn ($r) => GatePassPresenter::present($r, $signatures->get($r->id, collect())))
        );

        // Headline counts cover everything waiting on the Director, not just the visible page or search.
        $today = now()->toDateString();
        $waiting = DB::table('gatepass')->where('status', 'Division Approved')->pluck('gatepass_date');
        $stats = [
            'total'    => $waiting->count(),
            'today'    => $waiting->filter(fn ($d) => $d === $today)->count(),
            'upcoming' => $waiting->filter(fn ($d) => $d !== '' && $d > $today)->count(),
            'past'     => $waiting->filter(fn ($d) => $d !== '' && $d < $today)->count(),
        ];

        return Inertia::render('HumanResource/GatePass/OCDApproval', [
            'requests'      => $requests,
            'filters'       => ['search' => $search],
            'stats'         => $stats,
            'has_pin'       => ! empty($user?->signature_pin),
            'signature_uri' => $user ? $this->sigService->getSignatureDataUri($user) : null,
        ]);
    }

    /**
     * The Office of the Campus Director's in-app decision (from this page or the Approvals Inbox).
     * Only a Division-Approved pass can be decided, only by the OCD (or an Administrator), and never by the
     * employee it belongs to. A decline must carry a reason, which is saved and sent to the requester.
     */
    public function approveByOCDInApp(Request $request, $id)
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
            'reason' => 'required_if:action,reject|nullable|string|max:1000',
        ], [
            'reason.required_if' => 'Please give a reason for declining this gate pass.',
        ]);

        $row = GatePass::find($id);
        if (! $row) abort(404);

        $user = $request->user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        abort_unless($user && ($authority->isSuperAdmin() || $authority->hasRole('OCD')), 403, 'Only the Office of the Campus Director can approve or decline a gate pass at this stage.');

        if ($this->isRequester($user, $row)) {
            return $this->ocdActionDenied($request, \App\Http\Middleware\NoSelfApproval::MESSAGE, 403);
        }

        if ($row->status !== 'Division Approved') {
            return $this->ocdActionDenied($request, "This gate pass is already {$row->status}, so it can no longer be approved or declined here.");
        }

        $approving = $request->action === 'approve';

        // Check the signing PIN BEFORE changing the status, so a wrong PIN can't leave an approved pass with no signature.
        if ($approving) {
            $this->requirePin($request);
        }

        $update = ['status' => $approving ? 'OCD Approved' : 'OCD Declined', 'updated_at' => now()];
        if (! $approving) {
            $update['remarks'] = $request->input('reason');
            if (Schema::hasColumn('gatepass', 'date_time_declined')) {
                $update['date_time_declined'] = now();
            }
        }
        GatePass::where('id', $id)->update($update);

        if ($approving) {
            $this->performSign($request, GatePass::class, (int) $id,
                'ocd_approval',
                "Gate Pass #{$id}",
                'GatePass' . $id . 'ocd_approval'
            );
        }

        $row = GatePass::query()
            ->leftJoin('users', DB::raw("CAST(users.badge_id AS CHAR)"), '=', DB::raw("CAST(gatepass.badgeNumber AS CHAR)"))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        try {
            $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
            if ($requester?->email) {
                Mail::to($requester->email)->send(new GatePassStatusMail(
                    $row,
                    $update['status'],
                    $approving ? null : $request->input('reason'),
                    $user->name
                ));
            }
            if ($requester) {
                NotificationService::notifyUser(
                    $requester,
                    'Gate Pass',
                    $row->controlno,
                    $approving ? 'Approved by OCD' : 'Declined by OCD',
                    route('gatepass.index')
                );
            }
        } catch (\Throwable $e) {
            logger()->error('GatePass OCD in-app action notification failed', ['error' => $e->getMessage()]);
            report($e);
        }

        return back()->with('success', $approving ? 'Gate pass approved.' : 'Gate pass declined.');
    }

    /**
     * The Unit Head's in-app decision (QMS 4.10 step 2: checks and signs). Only the Unit Head the pass was
     * routed to (or an Administrator), never the employee it belongs to, and only while it is waiting on them.
     * Approving signs (`uh_approval`) and hands the pass to the Division Chief; declining needs a reason.
     */
    public function decideAsUnitHead(Request $request, $id)
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
            'reason' => 'required_if:action,reject|nullable|string|max:1000',
        ], [
            'reason.required_if' => 'Please give a reason for declining this gate pass.',
        ]);

        $row = GatePass::find($id);
        if (! $row) abort(404);

        $user = $request->user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        abort_unless($user && ($authority->isSuperAdmin() || (int) $row->unit_head_id === (int) $authority->id), 403, 'Only this employee\'s Unit Head can check and sign this gate pass.');

        if ($this->isRequester($user, $row)) {
            return $this->ocdActionDenied($request, \App\Http\Middleware\NoSelfApproval::MESSAGE, 403);
        }

        if ($row->status !== 'Unit Head Pending') {
            return $this->ocdActionDenied($request, "This gate pass is already {$row->status}, so it is no longer waiting for the Unit Head.");
        }

        $approving = $request->action === 'approve';

        // Check the signing PIN BEFORE changing the status, so a wrong PIN can't leave a recommended pass with no signature.
        if ($approving) {
            $this->requirePin($request);
        }

        $update = [
            'status'             => $approving ? 'Pending' : 'Unit Head Declined',
            'unit_head_acted_at' => now(),
            'updated_at'         => now(),
        ];
        if (! $approving) {
            $update['remarks'] = $request->input('reason');
            $update['date_time_declined'] = now();
        }
        GatePass::where('id', $id)->update($update);

        if ($approving) {
            $this->performSign($request, GatePass::class, (int) $id, 'uh_approval', "Gate Pass #{$id}", 'GatePass'.$id.'uh_approval');
        }

        $row = GatePass::query()
            ->leftJoin('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
            ->select('gatepass.*', 'users.name as name', 'users.position as position')
            ->where('gatepass.id', $id)
            ->first();

        try {
            $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
            if ($approving) {
                // Hand over to the requester's Division Chief, with the same one-click links as a fresh filing.
                $chiefId = $requester?->division_id ? DB::table('divisions')->where('id', $requester->division_id)->value('division_chief_id') : null;
                $chief = $chiefId ? DB::table('users')->where('id', $chiefId)->first() : null;
                if ($chief && ! empty($chief->email)) {
                    $approveUrl = URL::signedRoute('gatepass.approve', ['id' => $id, 'chief' => $chief->id], now()->addDays(7));
                    $declineUrl = URL::signedRoute('gatepass.decline', ['id' => $id, 'chief' => $chief->id], now()->addDays(7));
                    Mail::to($chief->email)->send(new GatePassCreatedMail($row, $approveUrl, $declineUrl, $chief->name));
                }
            } elseif ($requester?->email) {
                Mail::to($requester->email)->send(new GatePassStatusMail($row, 'Unit Head Declined', $request->input('reason'), $user->name));
            }
            if ($requester) {
                NotificationService::notifyUser($requester, 'Gate Pass', $row->controlno, $approving ? 'Recommended by Unit Head' : 'Declined by Unit Head', route('gatepass.index'));
            }
        } catch (\Throwable $e) {
            logger()->error('GatePass Unit Head action notification failed', ['error' => $e->getMessage(), 'id' => $id]);
            report($e);
        }

        $message = $approving ? 'Gate pass recommended and sent to the Division Chief.' : 'Gate pass declined.';

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('success', $message);
    }

    /**
     * Who may open a gate pass PDF: the people involved in it. The employee, their Division Chief, the Unit Head it
     * was routed to, the Campus Director (OCD), an Administrator, and HR staff who record the actual times
     * (hr.gatepass.approve) or force-cancel (hr.gatepass.cancel.force). Same people the Gate Pass page already shows it to.
     */
    private function canViewPdf(?User $user, GatePass $row): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isSuperAdmin() || $user->hasRole('OCD')
            || $user->hasPermission('hr.gatepass.cancel.force') || $user->hasPermission('hr.gatepass.approve')) {
            return true;
        }
        if ($this->isRequester($user, $row) || (int) $row->unit_head_id === (int) $user->id) {
            return true;
        }

        $divisionId = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->value('division_id');

        return $divisionId && Division::where('id', $divisionId)->where('division_chief_id', $user->id)->exists();
    }

    /** Whether the acting user is the employee this gate pass belongs to (badge match, as everywhere in this module). */
    private function isRequester(?User $user, $row): bool
    {
        return $user !== null
            && $user->badge_id !== null && $user->badge_id !== ''
            && (string) $user->badge_id === (string) $row->badgeNumber;
    }

    private function ocdActionDenied(Request $request, string $message, int $status = 422)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return back()->withErrors(['message' => $message]);
    }

    /* =====================================================
     | CANCELLATION
     |
     | The owner can request a gate pass be cancelled at any stage. Nothing
     | reverses until the request is approved — this only records the intent
     | — so an already-used gate pass can't be quietly wiped just by asking.
     | The Division Chief decides (in-app or via a signed email link, mirroring
     | the original approve/decline flow). Administrator/HR (holders of
     | hr.gatepass.cancel.force) skip the approval step entirely.
     |=====================================================*/

    public function requestCancellation(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|min:10|max:1000']);

        $row = GatePass::find($id);
        if (! $row) abort(404);

        $user = $request->user();
        $isForce = $user->hasPermission('hr.gatepass.cancel.force');

        if (! $isForce) {
            $isOwner = (string) $user->badge_id === (string) $row->badgeNumber;
            abort_unless($isOwner, 403, 'You can only request cancellation of your own gate pass.');
        }

        if (in_array($row->status, ['Unit Head Declined', 'Division Declined', 'OCD Declined', 'Cancelled'], true)) {
            return response()->json(['message' => 'This gate pass cannot be cancelled.'], 422);
        }

        if ($isForce) {
            // Cancelling a request that is already pending (from the Approvals Inbox): the reason typed
            // here is the canceller's own remark, since the requester's reason is already on the row.
            $this->finalizeCancellation(
                $row,
                $user,
                $request->input('reason'),
                $row->cancellation_status === 'pending' ? $request->input('reason') : null
            );
            return response()->json(['row' => $row->fresh()]);
        }

        if ($row->cancellation_status === 'pending') {
            return response()->json(['message' => 'A cancellation request is already pending for this gate pass.'], 422);
        }

        $row->update([
            'cancellation_requested_by' => $user->id,
            'cancellation_requested_at' => now(),
            'cancellation_reason'       => $request->input('reason'),
            'cancellation_status'       => 'pending',
        ]);

        $this->notifyDivisionChiefOfCancellationRequest($row->fresh());

        return response()->json(['row' => $row->fresh()]);
    }

    public function withdrawCancellation(Request $request, $id)
    {
        $row = GatePass::find($id);
        if (! $row) abort(404);

        $user = $request->user();
        $isOwner = $user && (string) $user->badge_id === (string) $row->badgeNumber;
        abort_unless($isOwner, 403, 'You can only withdraw your own cancellation request.');

        if ($row->cancellation_status !== 'pending') {
            return response()->json(['message' => 'There is no pending cancellation request to withdraw.'], 422);
        }

        $row->update([
            'cancellation_requested_by'     => null,
            'cancellation_requested_at'     => null,
            'cancellation_reason'           => null,
            'cancellation_status'           => null,
            'cancellation_decided_by'       => null,
            'cancellation_decided_at'       => null,
            'cancellation_decision_remarks' => null,
        ]);

        return response()->json(['row' => $row->fresh()]);
    }

    /** In-app decide (Division Chief dashboard). */
    public function decideCancellationInApp(Request $request, $id)
    {
        $request->validate(['action' => 'required|in:approve,reject', 'remarks' => 'required|string|min:10|max:1000']);

        $row = GatePass::find($id);
        if (! $row) abort(404);

        $approver = $request->user();
        $this->assertCanDecideCancellation($row, \App\Services\Delegation\ActingFor::approver($request));
        $this->applyCancellationDecision($row, $approver, $request->action, $request->input('remarks'));

        return response()->json(['row' => $row->fresh()]);
    }

    /** Division Chief approve via signed email link — shows the remarks form. */
    public function approveCancellationByDivisionChief(Request $request, $id, $chief)
    {
        $row = GatePass::find($id);
        if (! $row) abort(404);
        $this->verifySignedChiefMatchesRequester($row, $chief);

        if ($row->cancellation_status !== 'pending') {
            return view('gatepass_cancellation_already_decided', ['gatepass' => $row]);
        }

        $postAction = route('gatepass.cancel.approve.submit', ['id' => $id, 'chief' => $chief])
            . '?' . $request->getQueryString();

        return view('gatepass_cancellation_approve', ['gatepass' => $row, 'postAction' => $postAction]);
    }

    public function submitCancellationApproval(Request $request, $id, $chief)
    {
        $request->validate(['remarks' => 'required|string|min:10|max:1000']);

        $row = GatePass::find($id);
        if (! $row) abort(404);
        $this->verifySignedChiefMatchesRequester($row, $chief);

        if ($row->cancellation_status !== 'pending') {
            return view('gatepass_cancellation_already_decided', ['gatepass' => $row]);
        }

        $this->applyCancellationDecision($row, User::find($chief), 'approve', $request->input('remarks'));

        return view('gatepass_cancellation_approved', ['gatepass' => $row->fresh()]);
    }

    /** Division Chief decline via signed email link — shows the reason form. */
    public function showCancellationDeclineForm(Request $request, $id, $chief)
    {
        $row = GatePass::find($id);
        if (! $row) abort(404);
        $this->verifySignedChiefMatchesRequester($row, $chief);

        if ($row->cancellation_status !== 'pending') {
            return view('gatepass_cancellation_already_decided', ['gatepass' => $row]);
        }

        $postAction = route('gatepass.cancel.decline.submit', ['id' => $id, 'chief' => $chief])
            . '?' . $request->getQueryString();

        return view('gatepass_decline', ['gatepass' => $row, 'postAction' => $postAction]);
    }

    public function submitCancellationDecline(Request $request, $id, $chief)
    {
        $request->validate(['reason' => 'required|string|min:10|max:1000']);

        $row = GatePass::find($id);
        if (! $row) abort(404);
        $this->verifySignedChiefMatchesRequester($row, $chief);

        if ($row->cancellation_status !== 'pending') {
            return view('gatepass_cancellation_already_decided', ['gatepass' => $row]);
        }

        $this->applyCancellationDecision($row, User::find($chief), 'reject', $request->input('reason'));

        return view('gatepass_cancellation_rejected', ['gatepass' => $row->fresh(), 'reason' => $request->input('reason')]);
    }

    private function assertCanDecideCancellation(GatePass $row, User $approver): void
    {
        if ($approver->isSuperAdmin()) {
            return;
        }
        // The Campus Director decides passes that went through him (Division Approved / OCD Approved).
        if (\App\Services\HR\OcdCancellationScope::decidesGatePass($approver, $row->status, (string) $row->badgeNumber)) {
            return;
        }

        $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
        $divisionIds = Division::where('division_chief_id', $approver->id)->pluck('id');

        abort_unless(
            $requester && $divisionIds->contains($requester->division_id),
            403,
            'You can only decide cancellation requests from employees in your division.'
        );
    }

    private function verifySignedChiefMatchesRequester(GatePass $row, $chief): void
    {
        $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
        if ($requester && $requester->division_id) {
            $division = Division::find($requester->division_id);
            if ($division && ! empty($division->division_chief_id) && (int) $division->division_chief_id !== (int) $chief) {
                abort(403);
            }
        }
    }

    private function applyCancellationDecision(GatePass $row, ?User $actor, string $decision, ?string $remarks = null): void
    {
        abort_unless($row->cancellation_status === 'pending', 409, 'There is no pending cancellation request for this gate pass.');
        abort_if(
            $actor && ! $actor->isSuperAdmin() && (string) $actor->badge_id === (string) $row->badgeNumber,
            403,
            'You cannot decide the cancellation of your own gate pass.'
        );

        if ($decision === 'approve') {
            $this->finalizeCancellation($row, $actor, $row->cancellation_reason, $remarks);
            return;
        }

        $row->update([
            'cancellation_status'           => 'rejected',
            'cancellation_decided_by'       => $actor?->id,
            'cancellation_decided_at'       => now(),
            'cancellation_decision_remarks' => $remarks,
        ]);

        $this->notifyRequesterOfCancellationDecision($row->fresh(), 'rejected');
    }

    /**
     * Commit the cancellation: mark the record Cancelled and, if it had
     * already been finally approved, re-run the DTR recompute so any
     * deduction reverses (it's derived live from the final statuses, so
     * flipping the status away from them and recomputing is all that's needed — see DTRService::applyGatepassToDate()).
     * If that day's DTR is already locked, the recompute silently no-ops and
     * the reversal has to be handled via the existing DTR admin recompute tool.
     */
    private function finalizeCancellation(GatePass $row, ?User $actor, ?string $reason, ?string $decidedRemarks = null): void
    {
        $wasFinal = in_array($row->status, GatePass::FINAL_STATUSES, true);

        $row->update([
            'status'                        => 'Cancelled',
            'cancellation_requested_by'     => $row->cancellation_requested_by ?? $actor?->id,
            'cancellation_requested_at'     => $row->cancellation_requested_at ?? now(),
            'cancellation_reason'           => $row->cancellation_reason ?? $reason,
            'cancellation_status'           => 'approved',
            'cancellation_decided_by'       => $actor?->id,
            'cancellation_decided_at'       => now(),
            'cancellation_decision_remarks' => $decidedRemarks,
        ]);

        if ($wasFinal) {
            try {
                $gateDate  = \Carbon\Carbon::parse($row->gatepass_date)->toDateString();
                $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
                if ($requester && $gateDate) {
                    app(\App\Services\HR\DTRService::class)->applyGatepassToDate($requester->id, $gateDate);
                }
            } catch (\Throwable $e) {
                logger()->warning('Failed to reverse gate pass DTR deduction after cancellation', [
                    'gatepass_id' => $row->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        $this->notifyRequesterOfCancellationDecision($row->fresh(), 'approved');
    }

    private function notifyDivisionChiefOfCancellationRequest(GatePass $row): void
    {
        try {
            $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
            if (! $requester) {
                return;
            }

            // Division Chief (signed approve/decline links, as before), HR (force-cancel holders), and
            // Administrators when no chief can decide (none assigned, or the requester is the chief).
            app(\App\Services\HR\CancellationRequestNotifier::class)->notify(
                requester: $requester,
                label: 'Gate Pass',
                controlNo: (string) $row->controlno,
                forcePermission: 'hr.gatepass.cancel.force',
                details: array_filter([
                    'Gate Pass Type' => $row->gatepass_type,
                    'Date'           => $row->gatepass_date,
                    'Destination'    => $row->destination,
                    'Current Status' => $row->status,
                ], fn ($v) => filled($v)),
                reason: $row->cancellation_reason,
                notifyOcd: \App\Services\HR\OcdCancellationScope::gatePassStatusInScope($row->status),
                chiefMail: function (User $chief) use ($row, $requester) {
                    $approveUrl = URL::signedRoute('gatepass.cancel.approve', ['id' => $row->id, 'chief' => $chief->id], now()->addDays(7));
                    $declineUrl = URL::signedRoute('gatepass.cancel.decline', ['id' => $row->id, 'chief' => $chief->id], now()->addDays(7));

                    return new GatePassCancellationRequestedMail($row, $requester, $approveUrl, $declineUrl);
                },
            );
        } catch (\Throwable $e) {
            logger()->error('Failed to notify approvers of gate pass cancellation request', ['error' => $e->getMessage(), 'id' => $row->id]);
            report($e);
        }
    }

    private function notifyRequesterOfCancellationDecision(GatePass $row, string $outcome): void
    {
        try {
            $requester = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $row->badgeNumber])->first();
            if (! $requester) {
                return;
            }
            if (! empty($requester->email)) {
                Mail::to($requester->email)->send(new GatePassCancellationDecidedMail($row, $outcome));
            }
            NotificationService::notifyUser(
                $requester,
                'Gate Pass',
                $row->controlno,
                $outcome === 'approved' ? 'Cancelled' : 'Cancellation Request Declined',
                route('gatepass.index')
            );
        } catch (\Throwable $e) {
            logger()->error('Failed to notify requester of gate pass cancellation decision', ['error' => $e->getMessage(), 'id' => $row->id]);
            report($e);
        }
    }
}
