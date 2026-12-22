<?php

namespace App\Http\Controllers\HR;

use App\Enums\ApprovalStep;
use App\Http\Controllers\Controller;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\FacultyLoading\SalarySchedule;
use App\Models\Division;
use App\Services\HR\ApprovalService;
use App\Services\HR\LeaveCreditService;
use App\Services\HR\LeaveDayCounter;
use App\Services\HR\LeaveFilingRules;
use App\Services\HR\LeaveReasonOptions;
use App\Services\HR\LeaveDocumentStore;
use App\Services\NotificationService;
use App\Services\SnapshotService;
use App\Services\DigitalSignatureService;
use App\Http\Traits\SignsDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveApplicationController extends Controller
{
    use SignsDocuments;

    private const NOT_EDITABLE = 'This leave application can no longer be edited.';

    public function __construct(
        private LeaveCreditService      $credits,
        private ApprovalService         $approvals,
        private SnapshotService         $snapshots,
        private DigitalSignatureService $sigService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('hr.leave.view');

        $query = LeaveApplication::with(['user', 'leaveType'])
            ->orderByDesc('filed_at');

        // Regular employees only see their own
        if (! Auth::user()->hasAnyPermission(['hr.leave.approve', 'hr.employee.manage'])) {
            $query->where('user_id', Auth::id());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));

            $query->where(function ($q) use ($search) {
                $q->where('control_no', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('date_from', 'like', "%{$search}%")
                    ->orWhere('date_to', 'like', "%{$search}%")
                    ->orWhere('filed_at', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    })
                    ->orWhereHas('leaveType', function ($typeQuery) use ($search) {
                        $typeQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        return Inertia::render('HR/Leave/Index', [
            'applications' => $query->paginate(\App\Support\PerPage::resolve(20))->withQueryString(),
            'leaveTypes'   => LeaveType::where('is_active', true)->orderBy('sort_order')->get(),
            'filters'      => $request->only('status', 'search'),
        ]);
    }

    public function create()
    {
        $this->authorize('hr.leave.file');

        return Inertia::render('HR/Leave/Create', $this->formProps());
    }

    /** What the filing form needs, whether filing or editing. */
    private function formProps(): array
    {
        $balances = $this->credits->getEmployeeLeaveBalance(Auth::id(), now()->year);

        $authUser = Auth::user();
        $isCos    = $this->credits->isCos($authUser);

        return [
            'leaveTypes'     => LeaveType::where('is_active', true)->orderBy('sort_order')->get()
                ->map(fn (LeaveType $t) => array_merge($t->toArray(), [
                    'filing_rule'    => app(LeaveFilingRules::class)->describe($t),
                    'emergency_mode' => $t->emergencyMode(),
                ]))->values(),
            // The date picker marks holidays and greys out dates the type no longer accepts.
            'reasonOptions'  => ['urgent' => LeaveReasonOptions::URGENT, 'planned' => LeaveReasonOptions::PLANNED],
            'today'          => now()->toDateString(),
            'holidays'       => $this->holidaysFor($authUser),
            'credits'        => $isCos ? [] : LeaveCredit::where('user_id', Auth::id())
                ->where('year', now()->year)
                ->with('leaveType')
                ->get(),
            'balances'       => $balances,
            // "isTeaching" = Service-Credit eligible (Plantilla Teaching); COS never is.
            'isTeaching'     => $this->credits->isServiceCreditEligible($authUser),
            'isCos'          => $isCos,
            'cosNotice'      => $isCos ? LeaveCreditService::COS_WITHOUT_PAY_NOTICE : null,
            'hasPin'         => ! empty($authUser->signature_pin),
            'signatureUri'   => $this->sigService->getSignatureDataUri($authUser),
            // Employment type (permanent/casual/contractual/coterminous/substitute), when on
            // file, is used by the frontend to grey out (never hide/block) leave types that
            // don't list the employee's type in applicable_employment_types.
            'employmentType' => $authUser->employeeProfile?->employment_type,
        ];
    }

    public function edit(LeaveApplication $leaveApplication)
    {
        $this->authorizeEdit($leaveApplication);

        return Inertia::render('HR/Leave/Create', array_merge($this->formProps(), [
            'application' => [
                'id'                    => $leaveApplication->id,
                'control_no'            => $leaveApplication->control_no,
                'revision'              => $leaveApplication->revision,
                'leave_type_id'         => $leaveApplication->leave_type_id,
                'leave_type_code'       => $leaveApplication->leaveType?->code,
                'dates'                 => $leaveApplication->leaveDates(),
                'leave_details'         => $leaveApplication->leave_details,
                'leave_details_specify' => $leaveApplication->leave_details_specify,
                'reason'                => $leaveApplication->reason,
                'reason_codes'          => $leaveApplication->reason_codes ?? [],
                'urgent_reason'         => app(LeaveReasonOptions::class)->isUrgentAsFiled($leaveApplication),
                'emergency_declared'    => (bool) $leaveApplication->emergency_declared,
                'has_document'          => (bool) $leaveApplication->supporting_document,
            ],
        ]));
    }

    private function authorizeEdit(LeaveApplication $leaveApplication): void
    {
        $this->authorize('hr.leave.file');
        abort_unless((int) $leaveApplication->user_id === (int) Auth::id(), 403, 'You can only edit your own leave application.');
        abort_unless($leaveApplication->isEditableBy(Auth::user()), 409, self::NOT_EDITABLE);
    }

    public function update(Request $request, LeaveApplication $leaveApplication)
    {
        $this->authorizeEdit($leaveApplication);

        $data = $request->validate($this->filingValidation() + [
            'remove_document' => 'nullable|boolean',
            'seen_revision'   => 'nullable|integer',
        ]);
        $seenRevision = (int) ($data['seen_revision'] ?? 0);

        $dates     = collect($data['dates'])->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())->sort()->values()->all();
        $leaveType = LeaveType::findOrFail($data['leave_type_id']);
        $user      = Auth::user();

        $changes = [
            'leave_type_id'         => $leaveType->id,
            'dates'                 => $dates,
            'date_from'             => $dates[0],
            'date_to'               => $dates[count($dates) - 1],
            'days_applied'          => app(LeaveDayCounter::class)->count($dates, $leaveType),
            'leave_details'         => $data['leave_details'] ?? null,
            'leave_details_specify' => $data['leave_details_specify'] ?? null,
        ];

        // The filing rules judge the type and dates. Leave both alone and the original flag stands.
        if ($leaveType->id !== (int) $leaveApplication->leave_type_id || $dates !== $leaveApplication->leaveDates()) {
            $changes = array_merge($changes, $this->applyFilingRules($leaveType, $dates, (bool) ($data['late_filing_ack'] ?? false)));
            $urgent  = $changes['emergency_declared'];
        } else {
            $urgent = app(LeaveReasonOptions::class)->isUrgentAsFiled($leaveApplication);
        }
        $changes = array_merge($changes, app(LeaveReasonOptions::class)->resolve($leaveType, $urgent, $data));

        $this->flashBalanceWarnings($user, $leaveType, $changes['days_applied']);
        $this->requirePin($request);

        // A bad file fails the request here, before anything changes.
        if (! empty($data['supporting_document_base64'])) {
            $changes['supporting_document'] = app(LeaveDocumentStore::class)->store($data['supporting_document_base64'], $user->id);
        } elseif (! empty($data['remove_document'])) {
            $changes['supporting_document'] = null;
        }

        $revision = DB::transaction(function () use ($leaveApplication, $user, $changes, $seenRevision) {
            $locked = LeaveApplication::lockForUpdate()->findOrFail($leaveApplication->id);
            abort_unless($locked->isEditableBy($user), 409, self::NOT_EDITABLE);
            if ($locked->revision !== $seenRevision) {
                throw ValidationException::withMessages(['revision' => LeaveApplication::STALE_MESSAGE]);
            }
            $locked->update($changes + ['revision' => $locked->revision + 1, 'edited_at' => now()]);

            return $locked->revision;
        });

        $signed = $this->performSign($request, LeaveApplication::class, $leaveApplication->id,
            'submission',
            "Leave Application #{$leaveApplication->id}",
            LeaveApplication::class . $leaveApplication->id . 'submission' . $revision,
            ['revision' => $revision],
        );

        $redirect = redirect()->route('hr.leave.show', $leaveApplication);

        return $signed
            ? $redirect->with('success', 'Leave application updated.')
            : $redirect->with('warning', 'Changes saved, but your digital signature could not be saved. Please tell HR.');
    }

    /** Non-working holidays that apply to this employee, from last year to two years ahead. */
    private function holidaysFor($user): array
    {
        $years = range(now()->year - 1, now()->year + 2);

        return \App\Models\HR\Holiday::where('is_active', true)
            ->whereIn('type', \App\Models\HR\Holiday::EXCUSING_TYPES)
            ->get()
            ->filter(fn ($h) => $h->appliesToEmployee($user->emp_category))
            ->flatMap(function ($h) use ($years) {
                $date = \Carbon\Carbon::parse($h->holiday_date);
                $dates = $h->is_recurring
                    ? collect($years)->filter(fn ($y) => $y >= $date->year)->map(fn ($y) => sprintf('%04d-%s', $y, $date->format('m-d')))
                    : collect([$date->toDateString()]);

                return $dates->map(fn ($d) => ['date' => $d, 'name' => $h->name, 'coverage' => $h->coverage_label]);
            })
            ->values()
            ->all();
    }

    /**
     * GET /hr/leave/filing-check?leave_type_id=&dates[]=  — what the filing rules say about these dates.
     * The form calls this as the filer picks dates, so it never carries a second copy of the rules.
     */
    public function filingCheck(Request $request)
    {
        $this->authorize('hr.leave.file');

        $data = $request->validate([
            'leave_type_id' => 'required|exists:leave_types,id',
            'dates'         => 'nullable|array|max:400',
            'dates.*'       => 'date',
            'ack'           => 'nullable|boolean',
        ]);

        $type  = LeaveType::findOrFail($data['leave_type_id']);
        $dates = collect($data['dates'] ?? [])->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())->unique()->sort()->values()->all();

        return response()->json(array_merge(
            app(LeaveFilingRules::class)->evaluate($type, $dates, null, (bool) ($data['ack'] ?? false)),
            ['days_counted' => app(LeaveDayCounter::class)->count($dates, $type), 'rule' => app(LeaveFilingRules::class)->describe($type)],
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('hr.leave.file');

        $data = $request->validate($this->filingValidation());

        // Sort dates and derive date_from / date_to for range queries
        $sortedDates       = collect($data['dates'])->map(fn($d) => \Carbon\Carbon::parse($d)->toDateString())->sort()->values();
        $data['date_from'] = $sortedDates->first();
        $data['date_to']   = $sortedDates->last();
        $data['dates']     = $sortedDates->all();

        $leaveType  = LeaveType::findOrFail($data['leave_type_id']);
        $days       = app(LeaveDayCounter::class)->count($data['dates'], $leaveType);
        $user       = Auth::user();

        $data = array_merge($data, $this->applyFilingRules($leaveType, $data['dates'], (bool) ($data['late_filing_ack'] ?? false)));
        unset($data['late_filing_ack']);
        $data = array_merge($data, app(LeaveReasonOptions::class)->resolve($leaveType, $data['emergency_declared'], $data));

        $this->flashBalanceWarnings($user, $leaveType, $days);

        $data['user_id']      = $user->id;
        $data['days_applied'] = $days;
        $data['status']       = 'pending';

        // A bad file fails the request here, before anything is filed.
        $documentDataUri = $data['supporting_document_base64'] ?? null;
        unset($data['supporting_document_base64']);
        if ($documentDataUri) {
            $data['supporting_document'] = app(LeaveDocumentStore::class)->store($documentDataUri, $user->id);
        }

        $this->requirePin($request);

        $leaveApplication = LeaveApplication::create($data);

        $this->performSign($request, LeaveApplication::class, $leaveApplication->id,
            'submission',
            "Leave Application #{$leaveApplication->id}",
            LeaveApplication::class . $leaveApplication->id . 'submission'
        );

        // Head of Agency (OCD): HR still certifies her leave credits first, and the
        // leave is approved automatically on that certification. Tell HR it is waiting.
        if ($this->approvals->isHeadOfAgency($user)) {
            $this->notifyHrOfHeadOfAgencyFiling($leaveApplication);

            return redirect()->route('hr.leave.index')
                ->with('success', 'Leave application filed. It will be approved automatically once HR certifies your leave credits.');
        }

        return redirect()->route('hr.leave.index')->with('success', 'Leave application filed.');
    }

    private function filingValidation(): array
    {
        return [
            'leave_type_id'         => 'required|exists:leave_types,id',
            'dates'                 => 'required|array|min:1',
            'dates.*'               => 'required|date',
            'leave_details'         => 'nullable|string',
            'leave_details_specify' => 'nullable|string|max:255',
            // Typed or ticked, depending on the filing: see LeaveReasonOptions.
            'reason'                => 'nullable|string|max:1000',
            'reason_codes'          => 'nullable|array',
            'reason_codes.*'        => 'string',
            // The emergency box: see LeaveFilingRules for when it is shown and required.
            'late_filing_ack'       => 'nullable|boolean',
            // Base64 data URI in the JSON body — multipart uploads are refused by nginx and Cloudflare.
            // 5 MB of file is about 7 MB of base64.
            'supporting_document_base64' => 'nullable|string|max:7500000',
        ];
    }

    /** @return array{filing_flag: ?string, emergency_declared: bool} or a validation error on the dates or the tick. */
    private function applyFilingRules(LeaveType $leaveType, array $dates, bool $acknowledged): array
    {
        $filing = app(LeaveFilingRules::class)->evaluate($leaveType, $dates, null, $acknowledged);
        if ($filing['blocked']) {
            throw ValidationException::withMessages(['dates' => $filing['message']]);
        }
        if ($filing['needs_ack']) {
            throw ValidationException::withMessages(['late_filing_ack' => $filing['message']]);
        }

        // A tick only counts where the box was actually asked for.
        return ['filing_flag' => $filing['flag'], 'emergency_declared' => $filing['show_emergency'] && $acknowledged];
    }

    private function flashBalanceWarnings(\App\Models\User $user, LeaveType $leaveType, float $days): void
    {
        // ── Balance validation before filing ──────────────────────────────────
        // Only validate for deductible leave types with a tracked credit balance
        if ($this->credits->isCos($user)) {
            // COS are not entitled to credits — filing is allowed but always without pay
            session()->flash('credit_warning', LeaveCreditService::COS_WITHOUT_PAY_NOTICE);
        } elseif ($leaveType->is_deductible) {
            if ($this->credits->isTeaching($user) && $leaveType->code === 'SL') {
                // Teaching staff draw SL from real SL balance first (SSD/CID
                // special division chief exception), then Service Credits —
                // checking the raw SL balance alone always read 0 and warned
                // of LWOP even when Service Credits fully covered the filing.
                $coverage = $this->credits->previewTeachingSickLeaveCoverage($user, $days, now()->year);

                if ($coverage['lwop'] > 0) {
                    session()->flash('credit_warning',
                        "Your Sick Leave balance and Service Credits together cover {$coverage['from_sl']} + {$coverage['from_sc']} of the {$days} day(s) applied for. "
                        . "The remaining {$coverage['lwop']} day(s) will be treated as Leave Without Pay (LWOP)."
                    );
                } elseif ($coverage['from_sc'] > 0) {
                    session()->flash('credit_info',
                        "{$coverage['from_sc']} day(s) of this Sick Leave filing will be covered by your Service Credits."
                    );
                }
            } else {
                $balances = $this->credits->getEmployeeLeaveBalance($user->id, now()->year);
                $balance  = $balances[$leaveType->code]['balance'] ?? 0;

                if ($days > $balance) {
                    // Do not block filing — CSC allows LWOP; surface warning instead
                    // The is_without_pay flag will be set upon approval deduction
                    session()->flash('credit_warning',
                        "Your {$leaveType->code} balance is {$balance} day(s) but you are applying for {$days} day(s). "
                        . "Days in excess of your balance will be treated as Leave Without Pay (LWOP)."
                    );
                }
            }
        }
    }

    /** Bell-notify HR (holders of hr.leave.cancel.force, the same HR audience cancellation requests use). */
    private function notifyHrOfHeadOfAgencyFiling(LeaveApplication $leaveApplication): void
    {
        try {
            $hr = \App\Models\User::query()
                ->where('status', '<>', 'inactive')
                ->where('id', '<>', $leaveApplication->user_id)
                ->whereHas('roles.permissions', fn ($q) => $q->where('name', 'hr.leave.cancel.force'))
                ->get();

            foreach ($hr as $officer) {
                NotificationService::notifyUser(
                    $officer,
                    'Leave Application',
                    (string) $leaveApplication->control_no,
                    'For HR certification (Head of Agency, approved automatically after certification)',
                    route('approvals.inbox'),
                );
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify HR of Head of Agency leave filing', ['error' => $e->getMessage(), 'id' => $leaveApplication->id]);
        }
    }

    public function show(LeaveApplication $leaveApplication)
    {
        $this->authorize('hr.leave.view');

        $authUser = Auth::user();
        abort_unless($this->canViewApplication($leaveApplication, $authUser), 403, 'You are not allowed to view this leave application.');
        $ipcrWorkflow = app(\App\Services\PerformanceManagement\IPCRWorkflowService::class);
        $requiresAuh = $leaveApplication->user
            ? $ipcrWorkflow->requiresLeaveAuhRecommendation($leaveApplication->user)
            : false;

        return Inertia::render('HR/Leave/Show', [
            'application' => $leaveApplication->load([
                'user', 'leaveType',
                'hrOfficer',        // Stage 1
                'academicUnitHead', // Stage 2 (CID teaching faculty only)
                'divisionChief',    // Stage 3
                'approvedBy',       // Stage 4
                'cancellationRequestedBy',
                'cancellationDecidedBy',
                'partialCancellations.decidedBy:id,name',
            ]),
            'canEdit' => $leaveApplication->isEditableBy($authUser) && $authUser->hasPermission('hr.leave.file'),
            // Dates the employee can pick from when cancelling only part of a multi-date leave
            // (weekends carry no leave day), and why that isn't available, if it isn't.
            'cancellableDates' => collect($leaveApplication->leaveDates())
                ->map(fn ($d) => ['date' => $d, 'days' => \Carbon\Carbon::parse($d)->isWeekend() ? 0 : 1])
                ->values(),
            'partialCancelBlockedReason' => app(\App\Services\HR\LeavePartialCancellationService::class)->unsupportedReason($leaveApplication),
            'hasPin'       => ! empty($authUser->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($authUser),
            'requiresAuh'  => $requiresAuh,
            // Hides "Review Application" when the next stage belongs to another post.
            'canActOnStage' => match ($leaveApplication->status) {
                'pending'   => $this->approvals->mayActAtStage($authUser, 'hr_officer'),
                'forwarded' => $this->approvals->mayActAtStage($authUser, 'campus_director'),
                default     => true,
            },
            'isForceCanceller'       => $authUser->hasPermission('hr.leave.cancel.force'),
            'isHeadOfAgency'         => $this->approvals->isHeadOfAgency($leaveApplication->user),
            'canDecideCancellation'  => $this->canDecideCancellationFor($leaveApplication, $authUser),
            // Recall for exigency of service: what the chief can recall, and the recalls already made on this leave.
            'recallTarget' => $this->recallTargetFor($leaveApplication, $authUser),
            'recalls'      => $this->recallsFor($leaveApplication, $authUser),
            'declined'     => $this->declinedFor($leaveApplication),
            // Which signing stages this application has already committed to
            // (action recorded, status advanced) but have no matching
            // DigitalSignature record — lets the page offer a "Re-sign"
            // affordance instead of leaving the gap invisible until print.
            'missingSignatureStages' => $this->missingSignatureStages($leaveApplication),
            // Lets the "Review Application" button show for the specific
            // resolved recommender even when they hold no RBAC permission
            // for it (e.g. ACIDAA recommending their own leave).
            'isAuhRecommender' => $requiresAuh
                && ($recommender = $ipcrWorkflow->leaveRecommenderFor($leaveApplication->user))
                && (int) $recommender->id === (int) $authUser->id,
            'eligibleSubstitutes' => \App\Models\User::employees()
                ->where('id', '!=', $leaveApplication->user_id)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    /**
     * Stages that have already recorded an action (their *_id/*_action
     * columns are set) but have no matching DigitalSignature row — e.g. the
     * signer's PIN failed silently before the fix in approve() that now
     * blocks the transition on a bad PIN. Lets the page offer "Re-sign"
     * for already-affected applications instead of leaving the gap
     * invisible until someone prints the form.
     */
    private function missingSignatureStages(LeaveApplication $leaveApplication): array
    {
        $stageActedColumns = [
            'hr_officer'         => 'hr_officer_id',
            'academic_unit_head' => 'auh_id',
            'division_chief'     => 'division_chief_id',
            'campus_director'    => 'approved_by',
        ];

        $signedStages = \App\Models\DigitalSignature::where('signable_type', LeaveApplication::class)
            ->where('signable_id', $leaveApplication->id)
            ->get()
            ->map(fn ($sig) => $sig->metadata['stage'] ?? null)
            ->filter()
            ->all();

        $missing = [];
        foreach ($stageActedColumns as $stage => $column) {
            if ($leaveApplication->{$column} && ! in_array($stage, $signedStages, true)) {
                $missing[] = $stage;
            }
        }

        return $missing;
    }

    /**
     * Leave approval workflow (4 stages for CID teaching faculty, 3 for everyone else):
     *   Stage 1 — hr_officer        : HR Officer certifies leave credits    (pending       → hr_verified)
     *   Stage 2 — academic_unit_head: AUH (or CID Chief for an AUH's own leave)
     *                                 recommends — CID teaching faculty only (hr_verified   → auh_verified)
     *   Stage 3 — division_chief    : Division Chief recommends              (hr_verified/auh_verified → forwarded)
     *   Stage 4 — campus_director   : Campus Director final approval         (forwarded     → approved/rejected)
     */
    /** A declined leave must tell the employee why, in at least this many characters. */
    public const MIN_DECLINE_REASON = 10;

    public function approve(Request $request, LeaveApplication $leaveApplication)
    {
        // Declining needs a reason the employee can read; other actions keep remarks optional.
        $remarksRules = $request->input('action') === 'rejected'
            ? ['required', 'string', 'min:'.self::MIN_DECLINE_REASON, 'max:500']
            : ['nullable', 'string', 'max:500'];

        $data = $request->validate([
            'stage'   => 'required|in:hr_officer,academic_unit_head,division_chief,campus_director',
            'action'  => 'required|string',
            'remarks' => $remarksRules,
        ], [
            'remarks.required' => 'Give the employee a reason for declining (at least '.self::MIN_DECLINE_REASON.' characters).',
            'remarks.min'      => 'Give the employee a reason for declining (at least '.self::MIN_DECLINE_REASON.' characters).',
        ]);

        // The academic_unit_head stage is authorized purely by identity (must
        // be the applicant's specific resolved recommender, checked below) —
        // an ACIDAA holder recommending their own leave has no dedicated RBAC
        // role/permission, mirroring how ApprovalInboxController already
        // treats ACIDAA designation membership as sufficient on its own.
        // Under an Inbox delegation, authority and stage identity are the delegator's; PIN, signature and the
        // recorded approver stay the signed-in delegate's.
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        if ($data['stage'] !== 'academic_unit_head') {
            \Illuminate\Support\Facades\Gate::forUser($authority)->authorize('hr.leave.approve');
        }
        abort_unless($this->approvals->mayActAtStage($authority, $data['stage']), 403, 'Your role cannot act at this approval stage.');

        $approver = Auth::user();

        // Nobody may act on their own leave application at any stage — even if
        // they separately hold HR Officer/AUH/Division Chief/Campus Director permission.
        abort_if(
            $leaveApplication->user_id === $approver->id || $leaveApplication->user_id === $authority->id,
            403,
            'You cannot act on your own leave application.'
        );

        // Academic Unit Head (or CID Chief, for an AUH's own leave) may only
        // act on the specific applicant they are the resolved recommender for.
        if ($data['stage'] === 'academic_unit_head' && ! $authority->isSuperAdmin()) {
            $ipcrWorkflow = app(\App\Services\PerformanceManagement\IPCRWorkflowService::class);
            $recommender = $leaveApplication->user
                ? $ipcrWorkflow->leaveRecommenderFor($leaveApplication->user)
                : null;
            abort_unless(
                $recommender && (int) $recommender->id === (int) $authority->id,
                403,
                'You are not the Academic Unit Head recommender for this employee.'
            );
        }

        // Division Chiefs may only act on leave from their own division
        if ($data['stage'] === 'division_chief' && ! $authority->isSuperAdmin()) {
            $divisionIds = \App\Models\Division::where('division_chief_id', $authority->id)
                ->pluck('id');
            abort_unless(
                $divisionIds->contains($leaveApplication->user?->division_id),
                403,
                'You can only act on leave applications from employees in your division.'
            );
        }

        $isSigningAction = in_array($data['action'], ['certified', 'recommended', 'forwarded', 'approved'], true);

        // Verify the signature PIN BEFORE committing the stage transition —
        // otherwise a wrong/missing PIN silently leaves the application
        // advanced (e.g. status='hr_verified') with no matching
        // DigitalSignature record, and nobody finds out until printing.
        if ($isSigningAction) {
            $this->requirePin($request);
        }

        $this->approvals->processLeave(
            application: $leaveApplication,
            stage:       $data['stage'],
            action:      $data['action'],
            remarks:     $data['remarks'] ?? '',
            approver:    $approver,
            seenRevision: (int) $request->input('seen_revision', 0),
        );
        // The service decided on its own locked copy.
        $leaveApplication->refresh();

        // HR's certification of the Head of Agency's leave also finalised it;
        // record the Campus Director signature for the auto-approval.
        $autoApproved = $data['stage'] === 'hr_officer' && $leaveApplication->is_auto_approved;
        if ($autoApproved) {
            $this->approvals->signHeadOfAgencyApproval($leaveApplication);
        }

        if ($isSigningAction) {
            $signed = $this->performSign($request, LeaveApplication::class, $leaveApplication->id,
                $data['stage'],
                "Leave Application #{$leaveApplication->id}",
                LeaveApplication::class . $leaveApplication->id . $data['stage']
            );

            if (! $signed) {
                // The stage transition already committed (processLeave() ran
                // in its own transaction) — the PIN passed requirePin() above,
                // so this is an unexpected failure (e.g. signing service
                // error), not a wrong PIN. Surface it so HR knows to use the
                // "Re-sign" affordance rather than assuming it worked.
                logger()->error('Leave approval committed but digital signature failed', [
                    'leave_application_id' => $leaveApplication->id,
                    'stage'                => $data['stage'],
                ]);

                return back()->with('warning', 'Action recorded, but your digital signature could not be saved. Please use "Re-sign" on this application.');
            }
        }

        return back()->with('success', $autoApproved
            ? 'Leave credits certified. The Head of Agency\'s leave is now automatically approved.'
            : 'Action recorded.');
    }

    /**
     * Re-sign a stage that was already acted upon (its *_id/*_action columns
     * are set, so the workflow already advanced) but has no matching
     * DigitalSignature record — the historical gap left by the silent-PIN-
     * failure bug in approve() before it started blocking on a bad PIN.
     * Does NOT re-run processLeave() — the stage transition already
     * happened; this only creates the missing signature record.
     */
    public function resign(Request $request, LeaveApplication $leaveApplication)
    {
        $data = $request->validate([
            'stage' => 'required|in:hr_officer,academic_unit_head,division_chief,campus_director',
        ]);
        $stage = $data['stage'];

        $stageActedColumns = [
            'hr_officer'         => 'hr_officer_id',
            'academic_unit_head' => 'auh_id',
            'division_chief'     => 'division_chief_id',
            'campus_director'    => 'approved_by',
        ];

        $actedColumn = $stageActedColumns[$stage];
        abort_unless($leaveApplication->{$actedColumn}, 404, 'This stage has not been acted upon yet.');

        // Only the original signer for that stage may re-sign it — this is
        // filling a gap in their own past action, not a new approval.
        $originalSignerId = $leaveApplication->{$actedColumn};
        abort_unless(
            (int) $originalSignerId === (int) Auth::id() || Auth::user()->isSuperAdmin(),
            403,
            'Only the original signer for this stage can re-sign it.'
        );

        abort_if(
            in_array($stage, $this->missingSignatureStages($leaveApplication), true) === false,
            409,
            'This stage already has a signature on file.'
        );

        $this->requirePin($request);

        $signed = $this->performSign($request, LeaveApplication::class, $leaveApplication->id,
            $stage,
            "Leave Application #{$leaveApplication->id}",
            LeaveApplication::class . $leaveApplication->id . $stage
        );

        if (! $signed) {
            return back()->with('warning', 'Signature could not be saved. Please try again.');
        }

        return back()->with('success', 'Signature saved.');
    }

    /**
     * Owner requests cancellation. Nothing about the application changes
     * until a Division Chief decides (or an Administrator/HR holder of
     * hr.leave.cancel.force force-cancels instantly) — this only records the
     * request so it can't be used to instantly erase a leave someone has
     * already gone on.
     */
    public function requestCancellation(Request $request, LeaveApplication $leaveApplication)
    {
        $request->validate([
            'reason'  => 'required|string|min:10|max:1000',
            // Dates to drop from a multi-date leave; omitted or "all of them" cancels the whole application.
            'dates'   => 'nullable|array',
            'dates.*' => 'date',
        ]);

        $user = Auth::user();
        $isForce = $user->hasPermission('hr.leave.cancel.force');

        if (! $isForce && $leaveApplication->user_id !== $user->id) {
            abort(403, 'You can only request cancellation of your own leave application.');
        }

        if (! in_array($leaveApplication->status, ['pending', 'hr_verified', 'auh_verified', 'forwarded', 'approved'], true)) {
            return back()->with('error', 'This application cannot be cancelled.');
        }

        $partial = app(\App\Services\HR\LeavePartialCancellationService::class);

        if ($isForce) {
            // Cancelling a request that is already pending (from the Approvals Inbox): the reason typed
            // here is the canceller's own remark, since the requester's reason is already on the row, and
            // the dates are the ones the requester asked for.
            $isPending = $leaveApplication->cancellation_status === 'pending';
            $dates     = $partial->normaliseSelection($leaveApplication, $isPending ? $leaveApplication->cancellation_dates : $request->input('dates'));

            $this->finalizeCancellation(
                $leaveApplication,
                $user,
                $request->input('reason'),
                $isPending ? $request->input('reason') : null,
                $dates
            );
            return back()->with('success', $dates ? 'Selected dates cancelled.' : 'Application cancelled.');
        }

        if ($leaveApplication->cancellation_status === 'pending') {
            return back()->with('error', 'A cancellation request is already pending for this application.');
        }

        $dates = $partial->normaliseSelection($leaveApplication, $request->input('dates'));

        $leaveApplication->update([
            'cancellation_requested_by' => $user->id,
            'cancellation_requested_at' => now(),
            'cancellation_reason'       => $request->input('reason'),
            'cancellation_status'       => 'pending',
            'cancellation_dates'        => $dates,
        ]);

        $this->notifyCancellationApproverOfRequest($leaveApplication->fresh());

        return back()->with('success', $this->approvals->isHeadOfAgency($leaveApplication->user)
            ? 'Cancellation requested — awaiting HR approval.'
            : 'Cancellation requested — awaiting Division Chief approval.');
    }

    public function withdrawCancellation(LeaveApplication $leaveApplication)
    {
        abort_unless($leaveApplication->user_id === Auth::id(), 403);
        abort_unless($leaveApplication->cancellation_status === 'pending', 422, 'There is no pending cancellation request to withdraw.');

        $leaveApplication->update([
            'cancellation_requested_by'     => null,
            'cancellation_requested_at'     => null,
            'cancellation_reason'           => null,
            'cancellation_status'           => null,
            'cancellation_dates'            => null,
            'cancellation_decided_by'       => null,
            'cancellation_decided_at'       => null,
            'cancellation_decision_remarks' => null,
        ]);

        return back()->with('success', 'Cancellation request withdrawn.');
    }

    /** Division Chief (or Administrator) decides a pending cancellation request. */
    public function decideCancellation(Request $request, LeaveApplication $leaveApplication)
    {
        $data = $request->validate([
            'action'  => 'required|in:approve,reject',
            'remarks' => 'required|string|min:10|max:1000',
        ]);

        abort_unless($leaveApplication->cancellation_status === 'pending', 422, 'There is no pending cancellation request for this application.');

        $approver = Auth::user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);   // the covered chief under a delegation
        abort_if($leaveApplication->user_id === $approver->id, 403, 'You cannot decide the cancellation of your own leave application.');
        abort_unless($this->canDecideCancellationFor($leaveApplication, $authority), 403,
            'You can only decide cancellation requests from employees in your division.');

        if ($data['action'] === 'approve') {
            $dates = app(\App\Services\HR\LeavePartialCancellationService::class)
                ->normaliseSelection($leaveApplication, $leaveApplication->cancellation_dates);
            $this->finalizeCancellation($leaveApplication, $approver, $leaveApplication->cancellation_reason, $data['remarks'] ?? null, $dates);
        } else {
            $leaveApplication->update([
                'cancellation_status'           => 'rejected',
                'cancellation_decided_by'       => $approver->id,
                'cancellation_decided_at'       => now(),
                'cancellation_decision_remarks' => $data['remarks'] ?? null,
            ]);
            $this->notifyRequesterOfCancellationDecision($leaveApplication->fresh(), 'rejected');
        }

        return back()->with('success', 'Cancellation request decided.');
    }

    /** Who declined this application, in which role, when and why; null when it was not declined. */
    private function declinedFor(LeaveApplication $leave): ?array
    {
        $decline = $leave->decline;
        if (! $decline) {
            return null;
        }
        $by = match ($decline['stage']) {
            'hr_officer'         => $leave->hrOfficer,
            'academic_unit_head' => $leave->academicUnitHead,
            'division_chief'     => $leave->divisionChief,
            default              => $leave->approvedBy,
        };

        return ['label' => $decline['label'], 'by' => $by?->name, 'at' => $decline['at'], 'reason' => $decline['reason']];
    }

    /** The dates a Division Chief can still recall on this leave, or null when they may not recall it. */
    private function recallTargetFor(LeaveApplication $leave, $user): ?array
    {
        $service = app(\App\Services\HR\LeaveRecallService::class);
        if (! $service->canRecommend($user, $leave)) {
            return null;
        }

        return [
            'name'       => $leave->user?->name,
            'type_name'  => $leave->leaveType?->name,
            'dates'      => $service->upcomingDates($leave),
            'recall_url' => route('hr.leave.recalls.store', $leave->id),
        ];
    }

    /** Recalls on this leave for the people who may see them: the employee, the chief who recommended, HR, the Director. */
    private function recallsFor(LeaveApplication $leave, $user): array
    {
        $seesAll = $user->isSuperAdmin() || $user->hasPermission('hr.leave.monitor.view') || \App\Services\HR\OcdCancellationScope::isOcd($user);

        return $leave->recalls()->with(['recommendedBy:id,name', 'decidedBy:id,name'])->latest('id')->get()
            ->filter(fn ($r) => $seesAll || $leave->user_id === $user->id || $r->recommended_by === $user->id)
            ->map(fn ($r) => [
                'id'               => $r->id,
                'recall_no'        => $r->recall_no,
                'status'           => $r->status,
                'dates'            => $r->dates,
                'exigency'         => $r->exigency,
                'recommended_by'   => $r->recommendedBy?->name,
                'decided_by'       => $r->decidedBy?->name,
                'decided_at'       => $r->decided_at?->toISOString(),
                'decision_remarks' => $r->decision_remarks,
                'credits_restored' => (float) $r->credits_restored,
                'acknowledged_at'  => $r->acknowledged_at?->toISOString(),
                'can_acknowledge'  => $r->status === 'approved' && $r->acknowledged_at === null && $leave->user_id === $user->id,
                'memo_url'         => $r->status === 'approved' ? route('hr.leave.recalls.memo', $r->id) : null,
                'acknowledge_url'  => route('hr.leave.recalls.acknowledge', $r->id),
            ])->values()->all();
    }

    private function canDecideCancellationFor(LeaveApplication $leaveApplication, $user): bool
    {
        if ($leaveApplication->user_id === $user->id) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }
        // The Campus Director decides leave that is forwarded to him or approved.
        if (\App\Services\HR\OcdCancellationScope::decidesLeave($user, $leaveApplication->status, (int) $leaveApplication->user_id)) {
            return true;
        }
        // The Head of Agency has no Division Chief above her: HR decides her cancellations.
        if ($this->approvals->isHeadOfAgency($leaveApplication->user)
            && $user->hasPermission('hr.leave.cancel.force')) {
            return true;
        }

        $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
        return $divisionIds->contains($leaveApplication->user?->division_id);
    }

    /**
     * Commit the cancellation. With $dates null the whole application is cancelled: credits restored if
     * they had been deducted (only true once the leave reached 'approved'), any active substitution
     * revoked, the DTR days released, and the application marked cancelled. With $dates only those dates
     * are dropped and the rest of the leave stays in force (see LeavePartialCancellationService).
     *
     * @param  array<int, string>|null  $dates  normalised partial selection, or null for the whole application
     */
    private function finalizeCancellation(LeaveApplication $leaveApplication, $actor, ?string $reason, ?string $decidedRemarks = null, ?array $dates = null): void
    {
        if ($dates !== null) {
            $result = app(\App\Services\HR\LeavePartialCancellationService::class)
                ->apply($leaveApplication, $dates, $actor, $reason, $decidedRemarks);

            if ($result['locked_dtr'] > 0) {
                session()->flash('warning', "{$result['locked_dtr']} locked DTR day(s) still show this leave; unlock them to update.");
            }

            $this->notifyRequesterOfCancellationDecision($leaveApplication->fresh(), 'approved', 'Selected dates cancelled');

            return;
        }

        app(\App\Services\HR\LeaveCancellationService::class)
            ->cancelWhole($leaveApplication, $actor, $reason, $decidedRemarks);

        $this->notifyRequesterOfCancellationDecision($leaveApplication->fresh(), 'approved');
    }

    private function notifyCancellationApproverOfRequest(LeaveApplication $leaveApplication): void
    {
        try {
            $requester = $leaveApplication->user;
            if (! $requester) {
                return;
            }

            // Division Chief, HR (force-cancel holders), and Administrators when no chief can decide.
            app(\App\Services\HR\CancellationRequestNotifier::class)->notify(
                requester: $requester,
                label: 'Leave Application',
                controlNo: (string) $leaveApplication->control_no,
                forcePermission: 'hr.leave.cancel.force',
                details: array_filter([
                    'Leave Type'     => $leaveApplication->leaveType?->name,
                    'Date From'      => $leaveApplication->date_from?->format('M d, Y'),
                    'Date To'        => $leaveApplication->date_to?->format('M d, Y'),
                    'Days Applied'   => $leaveApplication->days_applied,
                    'Dates to cancel' => $leaveApplication->cancellation_dates
                        ? implode(', ', array_map(fn ($d) => \Carbon\Carbon::parse($d)->format('M d, Y'), $leaveApplication->cancellation_dates))
                            . ' (only these dates; the rest of the leave stays)'
                        : null,
                    'Current Status' => $leaveApplication->status,
                ], fn ($v) => filled($v)),
                reason: $leaveApplication->cancellation_reason,
                notifyOcd: \App\Services\HR\OcdCancellationScope::leaveStatusInScope($leaveApplication->status),
            );
        } catch (\Throwable $e) {
            logger()->error('Failed to notify approvers of leave cancellation request', ['error' => $e->getMessage(), 'id' => $leaveApplication->id]);
        }
    }

    private function notifyRequesterOfCancellationDecision(LeaveApplication $leaveApplication, string $outcome, ?string $approvedLabel = null): void
    {
        try {
            if (! $leaveApplication->user) {
                return;
            }
            NotificationService::notifyUser(
                $leaveApplication->user,
                'Leave Application',
                $leaveApplication->control_no,
                $outcome === 'approved' ? ($approvedLabel ?? 'Cancelled') : 'Cancellation Request Declined',
                route('hr.leave.show', $leaveApplication->id),
            );
        } catch (\Throwable $e) {
            logger()->error('Failed to notify requester of leave cancellation decision', ['error' => $e->getMessage(), 'id' => $leaveApplication->id]);
        }
    }

    // ── Employee Credit Dashboard ─────────────────────────────────────────────

    /**
     * GET /hr/leave-credits/my
     * Personal leave credit balances + deduction history for the logged-in user.
     */
    public function myCredits(Request $request)
    {
        $this->authorize('hr.leave.credits.view');

        $userId = Auth::id();
        $year   = (int) $request->input('year', now()->year);

        $balances = $this->credits->getEmployeeLeaveBalance($userId, $year);

        // Full credit rows for the breakdown table
        $creditRows = LeaveCredit::with('leaveType')
            ->where('user_id', $userId)
            ->where('year', $year)
            ->get();

        // Transaction ledger for the year
        $transactions = \App\Models\HR\LeaveCreditTransaction::with(['leaveType', 'recorder'])
            ->where('user_id', $userId)
            ->where('year', $year)
            ->orderByDesc('created_at')
            ->paginate(\App\Support\PerPage::resolve(20))
            ->withQueryString();

        // Leave applications for the year with deduction info
        $applications = \App\Models\HR\LeaveApplication::with('leaveType')
            ->where('user_id', $userId)
            ->whereYear('date_from', $year)
            ->orderByDesc('date_from')
            ->get(['id', 'control_no', 'leave_type_id', 'date_from', 'date_to', 'dates',
                   'days_applied', 'days_deducted', 'is_without_pay', 'status']);

        // Service Credits are Plantilla Teaching only; COS personnel get neither credits nor SC.
        $isTeaching = $this->credits->isServiceCreditEligible(Auth::user());
        $isCos      = $this->credits->isCos(Auth::user());

        // Service credit records (Plantilla Teaching only) — all statuses, all years
        $serviceRecords = $isTeaching
            ? ServiceCreditRecord::where('user_id', $userId)
                ->orderByDesc('service_date')
                ->get(['id', 'service_date', 'service_type', 'hours_rendered',
                       'days_equivalent', 'status', 'expires_at', 'remarks',
                       'approved_at'])
                ->toArray()
            : [];

        // Rest-day / holiday work on the DTR in the last 12 months (≥ 4 h), with whether a
        // service credit for that date is already filed. Prefills the claim form.
        $restDayWork = [];
        if ($isTeaching) {
            $filedDates = ServiceCreditRecord::where('user_id', $userId)
                ->whereIn('status', ['pending', 'approved', 'consumed'])
                ->pluck('service_date')
                ->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())
                ->flip();

            $restDayWork = \App\Models\HR\DtrRecord::with('holiday:id,name')
                ->where('user_id', $userId)
                ->where('is_rest_day_work', true)
                ->where('hours_worked', '>=', 4)
                ->whereBetween('work_date', [now()->subYear()->toDateString(), now()->toDateString()])
                ->orderByDesc('work_date')
                ->get()
                ->map(function ($r) use ($filedDates) {
                    $date = $r->work_date->toDateString();

                    return [
                        'date'    => $date,
                        'label'   => $r->holiday?->name ?? ($r->work_date->format('l') . ' (rest day)'),
                        'hours'   => min(24, floor(((float) $r->hours_worked) * 2) / 2),
                        'claimed' => $filedDates->has($date),
                    ];
                })
                ->values()
                ->all();
        }

        return Inertia::render('HR/Leave/MyCredits', [
            'restDayWork'    => $restDayWork,
            'balances'       => $balances,
            'creditRows'     => $creditRows,
            'transactions'   => $transactions,
            'applications'   => $applications,
            'serviceRecords' => $serviceRecords,
            'year'           => $year,
            'years'          => range(now()->year, max(now()->year - 5, 2024)),
            'isTeaching'     => $isTeaching,
            'isCos'          => $isCos,
            'tardiness'      => \App\Models\HR\LeaveTardinessDeduction::where('user_id', $userId)
                ->where('year', $year)
                ->where('status', 'posted')
                ->orderByDesc('month')
                ->get(['id', 'year', 'month', 'basis', 'late_minutes', 'undertime_minutes', 'day_equivalent',
                       'charged_vl', 'charged_sl', 'lwop_days', 'salary_deduction_amount', 'posted_at']),
        ]);
    }

    /**
     * POST /leave-credits/my/service-credits
     * Faculty submits a service credit earning record (status = pending).
     */
    public function myServiceCreditsStore(Request $request)
    {
        $this->authorize('hr.leave.credits.view');

        $user = Auth::user();
        if (! $this->credits->isServiceCreditEligible($user)) {
            abort(403, 'Service credits are for Plantilla Teaching personnel only.');
        }

        $data = $request->validate([
            'service_date'   => 'required|date|before_or_equal:today',
            'service_type'   => 'required|in:extra_teaching_load,committee_work,school_activity,special_assignment,other',
            'hours_rendered' => 'required|numeric|min:4|max:24',
            'remarks'        => 'nullable|string|max:500',
        ]);

        try {
            $this->credits->addServiceCredits(
                userId:        Auth::id(),
                hoursRendered: (float) $data['hours_rendered'],
                serviceType:   $data['service_type'],
                serviceDate:   $data['service_date'],
                remarks:       $data['remarks'] ?? '',
            );
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Service credit record submitted and is pending HR approval.');
    }

    // ── Real-time balance check (AJAX) ────────────────────────────────────────

    /**
     * Return the current leave balance for the authenticated user.
     * Called by the Leave Create/Edit form via fetch() to show a live indicator.
     *
     * GET /hr/leave/balance?leave_type_id=1&days=3
     */
    public function checkBalance(Request $request)
    {
        $this->authorize('hr.leave.file');

        $request->validate([
            'leave_type_id' => 'required|exists:leave_types,id',
            'days'          => 'required|numeric|min:0.5',
        ]);

        $leaveType = LeaveType::findOrFail($request->leave_type_id);

        if ($this->credits->isCos(Auth::user())) {
            return response()->json([
                'leave_type'   => $leaveType->code,
                'balance'      => 0,
                'days_applied' => (float) $request->days,
                'sufficient'   => false,
                'lwop_days'    => (float) $request->days,
                'not_entitled' => true,
            ]);
        }

        $balances  = $this->credits->getEmployeeLeaveBalance(Auth::id(), now()->year);
        $entry     = $balances[$leaveType->code] ?? null;
        $balance   = $entry['balance'] ?? 0;
        $days      = (float) $request->days;

        return response()->json([
            'leave_type'   => $leaveType->code,
            'balance'      => $balance,
            'days_applied' => $days,
            'sufficient'   => $balance >= $days,
            'lwop_days'    => max(0, $days - $balance),
        ]);
    }

    /**
     * Streams the supporting document of one leave application. Only the employee who filed it, HR, the
     * Office of the Campus Director, an Administrator, or someone in that application's approval chain
     * can open it: it can be a medical certificate. Always a download, type from our allowlist.
     */
    public function document(LeaveApplication $leaveApplication)
    {
        $user = Auth::user();
        abort_unless($this->canOpenDocument($leaveApplication, $user), 403, 'You are not allowed to open this document.');

        $key = $leaveApplication->supporting_document;
        abort_unless($key, 404, 'This application has no supporting document.');

        // Documents filed before this moved to S3 sit on the app server's local disk, if they survived.
        $disk = Storage::disk('s3')->exists($key) ? Storage::disk('s3') : (Storage::disk('local')->exists($key) ? Storage::disk('local') : null);
        abort_unless($disk, 404, 'The document is no longer available. Please ask the employee to attach it again.');

        $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stream = $disk->readStream($key);

        return new StreamedResponse(fn () => fpassthru($stream), 200, [
            'Content-Type'           => LeaveDocumentStore::TYPES[$extension] ?? 'application/octet-stream',
            'Content-Disposition'    => 'attachment; filename="Leave-'.$leaveApplication->id.'-document.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }

    /**
     * Who may open one application. hr.leave.view is held by all staff, so it is not enough on its own.
     * A delegate covering an approver sees what that approver sees.
     */
    private function canViewApplication(LeaveApplication $application, \App\Models\User $user): bool
    {
        if ($this->canViewAsSelf($application, $user)) {
            return true;
        }

        // Never through the applicant: covering someone's approvals does not give sight of their own leave.
        $covering = array_diff(
            array_map('intval', app(\App\Services\Delegation\ApprovalAuthority::class)->actingForIds($user)),
            [(int) $application->user_id],
        );

        return \App\Models\User::findMany($covering)->contains(fn ($delegator) => $this->canViewAsSelf($application, $delegator));
    }

    private function canViewAsSelf(LeaveApplication $application, \App\Models\User $user): bool
    {
        // Owner, approvers, HR, OCD, the division chief and earlier stage signers may already open the attachment.
        if ($this->canOpenDocument($application, $user)
            || (int) $application->approved_by === (int) $user->id
            || $user->hasAnyPermission(['hr.leave.monitor.view', 'hr.leave.credits.manage', 'hr.leave.credits.reports'])
            || $application->recalls()->where('recommended_by', $user->id)->exists()) {
            return true;
        }

        // The Academic Unit Head (or CID Chief) who recommends it is identified by post, not by permission.
        return $application->user
            && (int) app(\App\Services\PerformanceManagement\IPCRWorkflowService::class)->leaveRecommenderFor($application->user)?->id === (int) $user->id;
    }

    private function canOpenDocument(LeaveApplication $application, \App\Models\User $user): bool
    {
        if ($application->user_id === $user->id || $user->isSuperAdmin() || $user->hasRole('OCD')) {
            return true;
        }
        if ($user->hasAnyPermission(['hr.leave.approve', 'hr.employee.manage', 'hr.leave.cancel.force'])) {
            return true;
        }
        if (in_array($user->id, array_filter([$application->hr_officer_id, $application->auh_id, $application->division_chief_id]), true)) {
            return true;
        }

        $divisionId = $application->user?->division_id;

        return $divisionId
            && \App\Models\Division::where('id', $divisionId)->where('division_chief_id', $user->id)->exists();
    }

    public function printForm(LeaveApplication $leaveApplication)
    {
        $this->authorize('hr.leave.view');

        if ($leaveApplication->user_id !== Auth::id()
            && ! Auth::user()->hasAnyPermission(['hr.leave.approve', 'hr.employee.manage'])) {
            abort(403);
        }

        $application = $leaveApplication->load(['user.division.divisionchief', 'leaveType', 'hrOfficer', 'academicUnitHead', 'divisionChief', 'approvedBy', 'partialCancellations']);

        // Resolve monthly salary from salary schedule (salary_grade + salary_step on the user)
        $monthlySalary = null;
        $u = $application->user;
        if ($u && $u->salary_grade) {
            $row = SalarySchedule::where('is_current', true)
                ->where('salary_grade', $u->salary_grade)
                ->where('step', $u->salary_step ?? 1)
                ->first();
            if ($row) {
                $monthlySalary = number_format((float) $row->monthly_rate, 2);
            }
        }

        // Leave credits for the year of the application
        $year    = \Carbon\Carbon::parse($application->date_from)->year;
        $credits = LeaveCredit::where('user_id', $application->user_id)
            ->where('year', $year)
            ->with('leaveType')
            ->get();

        $creditsMap = [];
        foreach ($credits as $c) {
            $code = strtoupper($c->leaveType?->code ?? '');
            if (! $code) {
                continue;
            }
            $balance = $c->balance ?? max(0,
                (float) $c->earned + (float) $c->carried_over
                - (float) $c->used - (float) $c->forfeited - (float) $c->monetized
            );
            $creditsMap[$code] = [
                'earned'  => round((float) $c->earned + (float) $c->carried_over, 3),
                'used'    => round((float) $c->used, 3),
                'balance' => round((float) $balance, 3),
            ];
        }

        // Plantilla Teaching staff: CTO is tracked via approved Service Credit records (in days)
        if ($u && $this->credits->isServiceCreditEligible($u)) {
            $serviceDays = ServiceCreditRecord::active()
                ->where('user_id', $application->user_id)
                ->sum('days_equivalent');

            $creditsMap['SC'] = [
                'earned'  => round((float) $serviceDays, 3),
                'used'    => 0,
                'balance' => round((float) $serviceDays, 3),
            ];
        }

        // ── Resolve signatories (snapshot-first, live fallback) ──────────────

        // Certification of Leave Credits (7.A) must show whoever actually
        // performed the HR certification (hr_officer_id / the hr_officer
        // digital signature record) — HR staff other than the designated
        // Human Resource Designate, or a shared "Human Resource Unit"
        // account, may perform this step. Falls back to the official
        // Human Resource Designate title only when no signer is resolved
        // (should not occur once printing is gated on 'approved' status).
        $hrSigner = $application->hr_officer_id ? $application->hrOfficer : null;
        $certifyingOfficer = $hrSigner
            ? [
                'name'           => $hrSigner->name,
                'position'       => $hrSigner->position ?? 'Human Resource Designate',
                'division'       => null,
                'office'         => null,
                'signature_path' => null,
                'captured_at'    => $application->hr_officer_at,
            ]
            : [
                'name'           => 'Flora Mae O. Tormento',
                'position'       => 'Human Resource Designate',
                'division'       => null,
                'office'         => null,
                'signature_path' => null,
                'captured_at'    => null,
            ];

        // Fallback: live Academic Unit Head recommender (CID teaching faculty
        // only — AUH for regular faculty, CID Chief for an AUH's own leave).
        $requiresAuh = $application->user
            ? app(\App\Services\PerformanceManagement\IPCRWorkflowService::class)
                ->requiresLeaveAuhRecommendation($application->user)
            : false;
        $liveAuh = null;
        if ($requiresAuh) {
            $liveAuh = $application->auh_id
                ? $application->academicUnitHead
                : app(\App\Services\PerformanceManagement\IPCRWorkflowService::class)
                    ->leaveRecommenderFor($application->user);
        }

        // Fallback: live authorized officer (Division Chief of the applicant's division)
        // Division Chiefs have no DC above them — leave this signatory blank.
        $liveAuthorized = null;
        if (! $application->user?->hasRole('DivisionChief')) {
            $liveAuthorized = $application->user?->division?->divisionchief;
            if (! $liveAuthorized && $application->division_chief_id) {
                $liveAuthorized = $application->divisionChief;
            }
        }

        // Fallback: live authorized official (OCD / Campus Director)
        $liveOfficial = null;
        $ocdDiv = DB::table('divisions')
            ->where('division_name', 'like', '%Campus Director%')
            ->orWhere('acronym', 'OCD')
            ->first();
        if ($ocdDiv?->division_chief_id) {
            $liveOfficial = \App\Models\User::find($ocdDiv->division_chief_id);
        }
        if (! $liveOfficial && $application->approved_by) {
            $liveOfficial = $application->approvedBy;
        }

        // Capture signatories into snapshots (idempotent — safe to call every print)
        $signatoriesToCapture = [
            ['role_label' => ApprovalStep::SIG_AUTHORIZED_OFFICER,  'user' => $liveAuthorized],
            ['role_label' => ApprovalStep::SIG_AUTHORIZED_OFFICIAL, 'user' => $liveOfficial],
        ];
        if ($requiresAuh) {
            $signatoriesToCapture[] = ['role_label' => ApprovalStep::SIG_ACADEMIC_UNIT_HEAD, 'user' => $liveAuh];
        }
        $this->snapshots->captureSignatories($application, $signatoriesToCapture);

        // Resolve final display data from snapshots (with live fallback)
        $authorizedOfficer  = $this->snapshots->resolveSignatory(
            $application, ApprovalStep::SIG_AUTHORIZED_OFFICER, $liveAuthorized
        );
        $authorizedOfficial = $this->snapshots->resolveSignatory(
            $application, ApprovalStep::SIG_AUTHORIZED_OFFICIAL, $liveOfficial
        );
        $academicUnitHead   = $requiresAuh
            ? $this->snapshots->resolveSignatory($application, ApprovalStep::SIG_ACADEMIC_UNIT_HEAD, $liveAuh)
            : null;

        $sigs = $this->loadSigsForPrint(LeaveApplication::class, $leaveApplication->id);

        $verifyUrl = route('document.verify.doc', ['type' => 'leave', 'id' => $leaveApplication->id]);
        $qrSvg     = base64_encode(\SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(120)->margin(1)->generate($verifyUrl));

        return Inertia::render('HR/Leave/PrintForm', [
            'application'        => $application,
            'credits'            => $creditsMap,
            'certifyingOfficer'  => $certifyingOfficer,
            'academicUnitHead'   => $academicUnitHead,
            'authorizedOfficer'  => $authorizedOfficer,
            'authorizedOfficial' => $authorizedOfficial,
            'monthlySalary'      => $monthlySalary,
            'sigs'               => $sigs,
            'qrSvg'              => $qrSvg,
            'verifyUrl'          => $verifyUrl,
        ]);
    }

    private function computeWorkingDaysFromDates(array $dates): float
    {
        $days = 0;
        foreach ($dates as $d) {
            $carbon = \Carbon\Carbon::parse($d);
            if (! $carbon->isWeekend()) {
                $days++;
            }
        }
        return $days;
    }

    private function computeWorkingDays(string $from, string $to): float
    {
        $start = \Carbon\Carbon::parse($from);
        $end   = \Carbon\Carbon::parse($to);
        $days  = 0;

        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            $days++;
        }

        return $days;
    }
}
