<?php

namespace App\Http\Controllers;

use App\Mail\DocumentCompletedMail;
use App\Mail\DocumentCreatedMail;
use App\Mail\DocumentDispatchedMail;
use App\Mail\DocumentReceivedMail;
use App\Mail\DocumentReturnedMail;
use App\Mail\DocumentRoutedMail;
use App\Models\Document;
use App\Models\DocumentOfficeDispatch;
use App\Models\Office;
use App\Models\DocumentAttachment;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarProposal;
use App\Services\DocumentTracking\ApprovalFlowService;
use App\Services\DocumentTracking\ApprovalRoutingService;
use App\Services\DocumentNumberService;
use App\Services\GoogleDriveService;
use App\Services\DocumentTracking\DocumentDriveAccess;
use App\Jobs\GrantDocumentDriveAccess;
use App\Services\Planning\CalendarProposalService;
use App\Services\DocumentTracking\RoutingSlipService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DocumentTrackingController extends Controller
{
    public function __construct(private GoogleDriveService $drive, private RoutingSlipService $slips, private CalendarProposalService $calendar, private ApprovalRoutingService $approval, private ApprovalFlowService $flow, private DocumentDriveAccess $driveAccess, private \App\Services\DocumentTracking\DocumentMailer $mailer) {}

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function formatDoc(Document $doc): array
    {
        $canSeeEmail = $this->canManageDispatchEmail(Auth::user());
        $doc->loadMissing([
            'documentType:id,name,code,lead_time_hours,routing_type',
            'creator:id,name',
            'coProponents:id,name',
            'currentHolder:id,name',
            'attachments',
            'routings' => fn($q) => $q->orderBy('sequence'),
            'routings.sender:id,name',
            'routings.receiver:id,name',
        ]);

        return [
            'id'               => $doc->id,
            'tracking_no'      => $doc->tracking_no,
            'subject'          => $doc->subject,
            'description'      => $doc->description,
            'origin_type'      => $doc->origin_type,
            'source_office'    => $doc->source_office,
            'sender_name'      => $doc->sender_name,
            'date_of_document' => $doc->date_of_document?->toDateString(),
            'date_received'    => $doc->date_received?->toDateString(),
            'document_number'  => $doc->document_number,
            'priority'         => $doc->priority,
            'urgency'          => $doc->urgency,
            'is_confidential'  => $doc->is_confidential,
            'is_personal'      => (bool) $doc->is_personal,
            'personal_recipient' => $doc->is_personal ? User::find($doc->personal_recipient_id)?->only('id', 'name') : null,
            'overall_status'   => $doc->overall_status,
            'deadline_at'      => $doc->deadline_at?->toISOString(),
            'completed_at'     => $doc->completed_at?->toISOString(),
            'created_at'       => $doc->created_at?->toISOString(),
            'document_type'    => $doc->documentType?->only('id', 'name', 'code', 'lead_time_hours', 'routing_type'),
            'creator'          => $doc->creator?->only('id', 'name'),
            'co_proponents'    => $doc->coProponents->map->only('id', 'name')->values(),
            'current_holder'   => $doc->currentHolder?->only('id', 'name'),
            'attachments'      => $this->visibleAttachments($doc, Auth::user())->map(fn($a) => [
                'id'            => $a->id,
                'kind'          => $a->kind ?? 'scan',
                'file_name'     => $a->file_name,
                'mime_type'     => $a->mime_type,
                'file_size'     => $a->file_size,
                'gdrive_file_id'=> $a->gdrive_file_id,
                'gdrive_link'   => $a->gdrive_link,
                'has_preview'   => (bool) $a->gdrive_file_id,
            ]),
            'routings'         => $doc->routings->map(fn($r) => [
                'id'              => $r->id,
                'sequence'        => $r->sequence,
                'sender'          => $r->sender?->only('id', 'name'),
                'receiver'        => $r->receiver?->only('id', 'name'),
                'status'          => $r->status,
                'instructions'    => $r->instructions,
                'action_taken'    => $r->action_taken,
                'remarks'         => $r->remarks,
                'return_reason'   => $r->return_reason,
                'is_terminal'     => $r->is_terminal,
                'stage'           => $r->stage,
                'step_kind'       => $r->step_kind,
                'step_label'      => $r->step_label,
                'decision'        => $r->decision,
                'received_at'     => $r->received_at?->toISOString(),
                'action_taken_at' => $r->action_taken_at?->toISOString(),
                'reviewed_at'     => $r->reviewed_at?->toISOString(),
                'forwarded_at'    => $r->forwarded_at?->toISOString(),
                'returned_at'     => $r->returned_at?->toISOString(),
                'due_at'          => $r->due_at?->toISOString(),
                'is_overdue'      => $r->is_overdue,
                'created_at'      => $r->created_at?->toISOString(),
            ] + ($canSeeEmail ? [
                'email_status'    => $r->email_status,
                'emailed_at'      => $r->emailed_at?->toISOString(),
                'email_error'     => $r->email_error,
            ] : [])),
        ];
    }

    private function resolveStepReceivers(\App\Models\DocumentTypeRoutingStep $step): \Illuminate\Support\Collection
    {
        // Preferred: specific assigned user
        if ($step->assigned_user_id) {
            $u = User::find($step->assigned_user_id);
            return $u ? collect([$u]) : collect();
        }
        // Fallback: all users of a role (legacy)
        if ($step->role_name) {
            return User::havingRole($step->role_name)->get();
        }
        return collect();
    }

    private function sendMail(callable $fn): void
    {
        try { $fn(); } catch (\Throwable $e) {
            logger()->warning('DTS mail failed: ' . $e->getMessage());
            report($e);
        }
    }

    private function notify(User $user, string $subject, string $refNo, string $status, string $url): void
    {
        try { NotificationService::notifyUser($user, $subject, $refNo, $status, $url); } catch (\Throwable) {}
    }

    /** The filer (main proponent) or one of the document's co-proponents. */
    private function isFilerOrCo(Document $doc, int $uid): bool
    {
        return $this->driveAccess->isFilerOrCo($doc, $uid);
    }

    /** Queues the Drive reader grant for a routed user (external documents only; internal ones have no Drive files). */
    private function grantDriveAccess(Document $doc, ?int $userId): void
    {
        if ($userId && $doc->origin_type === 'external') {
            try { GrantDocumentDriveAccess::dispatch($doc->id, $userId); } catch (\Throwable $e) { report($e); }
        }
    }

    private function canCompleteAndFile(Document $document, User $user): bool
    {
        // Finished, rejected and withdrawn documents are closed for good — "complete" must not reopen their outcome.
        if (in_array($document->overall_status, ['Completed', 'Rejected', 'Cancelled'], true)) {
            return false;
        }
        // Unfinished approval steps are closed by their approvers, not by "Mark Complete & File".
        if ($this->flow->hasOpenApproval($document)) {
            return false;
        }

        if ($user->hasAnyPermission(['documents.approve', 'documents.update'])) {
            return true;
        }

        if ($document->created_by === $user->id) {
            return true;
        }

        // Staged external flow: recipients finish their own step via Review & Process; the
        // document completes when the last one is done (so no document-level close here).
        if ($document->routings()->whereNotNull('stage')->exists()) {
            return false;
        }

        return $document->routings()
            ->where('receiver_id', $user->id)
            ->whereIn('status', ['Pending', 'Received', 'Action Taken'])
            ->exists();
    }

    private function restrictedToPacket(Document $doc, ?User $user): bool
    {
        return $this->driveAccess->restrictedToPacket($doc, $user);
    }

    private function visibleAttachments(Document $doc, ?User $user)
    {
        return $this->driveAccess->visibleAttachments($doc, $user);
    }

    private function dtsFolder(): ?string
    {
        return $this->drive->ensureDatedFolder(config('services.google_drive.dts_folder_id'));
    }

    // ── Index ─────────────────────────────────────────────────────────────────

    private const INDEX_PER_PAGE = 15;

    /** Documents the user may see in the list (before scope / tab / search filters). */
    private function visibleDocumentsQuery(User $user)
    {
        $query = Document::query();

        if ($user->hasPermission('documents.approve')) {
            return $query;
        }

        $uid     = $user->id;
        $inRoute = fn($q) => $q->where('created_by', $uid)
            ->orWhere('personal_recipient_id', $uid)
            ->orWhereHas('coProponents', fn($c) => $c->where('users.id', $uid))
            ->orWhereHas('routings', fn($r) =>
                $r->where('sender_id', $uid)->orWhere('receiver_id', $uid)
            );

        if ($user->hasRole('Records')) {
            // Records sees all docs they are involved in (including external)
            // …and the imported legacy DTRAK archive, which belongs to the Records office as a whole
            return $query->where(fn ($q) => $q->where($inRoute)->orWhereNotNull('legacy_route_id'));
        }

        // Everyone else: only documents they are part of. That includes external documents that were
        // dispatched to them (or sent to OCD for review), never the rest of the external register.
        return $query->where($inRoute);
    }

    private function awaitingMyActionScope($query, int $uid)
    {
        return $query->whereHas('routings', fn($r) =>
            $r->where('receiver_id', $uid)->whereIn('status', ['Pending', 'Received'])
        );
    }

    private const CLOSED_STATUSES = ['Rejected', 'Cancelled'];

    /** Where an external document currently sits, for the stage chips. */
    private const EXTERNAL_STAGES = ['ocd' => 'ocd_review', 'dispatch' => 'records_dispatch', 'recipient' => 'recipient'];

    private function inStage($query, string $stage)
    {
        return $query->whereHas('routings', fn($r) =>
            $r->where('stage', $stage)->whereIn('status', ['Pending', 'Received'])
        );
    }

    /** Old links used tab=all|mine|external|internal|completed; map them onto scope + tab. */
    private function resolveIndexView(Request $request, bool $canSeeExternal, string $defaultScope): array
    {
        $scope = (string) $request->query('scope', '');
        $tab   = (string) $request->query('tab', '');

        if ($scope === '') {
            $scope = match ($tab) {
                'external' => 'external',
                'internal' => 'internal',
                default    => $defaultScope,
            };
        }
        if ($scope !== 'external' && $scope !== 'internal') {
            $scope = $defaultScope;
        }
        if ($scope === 'external' && ! $canSeeExternal) {
            $scope = 'internal';
        }

        $allowed = $scope === 'external' ? ['mine', 'open', 'completed'] : ['mine', 'open', 'completed', 'closed'];
        if (! in_array($tab, $allowed, true)) {
            $tab = 'open';
        }

        return [$scope, $tab];
    }

    public function index(Request $request)
    {
        $user      = Auth::user();
        $uid       = $user->id;
        $isAdmin   = $user->hasPermission('documents.approve');
        $isRecords = $user->hasRole('Records');

        $visible = $this->visibleDocumentsQuery($user);

        $canSeeExternal = $isAdmin || $isRecords
            || (clone $visible)->where('origin_type', 'external')->exists();
        $defaultScope = ($isRecords || $user->hasRole('OCD')) && $canSeeExternal ? 'external' : 'internal';

        [$scope, $tab] = $this->resolveIndexView($request, $canSeeExternal, $defaultScope);

        $search   = trim((string) $request->query('search', ''));
        $typeId   = $request->query('type_id');
        $priority = (string) $request->query('priority', '');
        $stage    = (string) $request->query('stage', '');
        $from     = $this->dateParam($request->query('from'));
        $to       = $this->dateParam($request->query('to'));
        $isExternal = $scope === 'external';

        // Everything below is one origin only: internal and external documents never share a list.
        $scoped = (clone $visible)->where('origin_type', $scope);

        // Counts are taken before the tab / filters so the badges stay stable while filtering.
        $counts = (array) (clone $scoped)->toBase()->selectRaw(
            "COALESCE(SUM(overall_status NOT IN ('Completed','Rejected','Cancelled')), 0) as open,
             COALESCE(SUM(overall_status = 'Completed'), 0) as completed,
             COALESCE(SUM(overall_status IN ('Rejected','Cancelled')), 0) as closed"
        )->first();
        $counts = array_map('intval', $counts);
        $counts['mine'] = $this->awaitingMyActionScope(clone $scoped, $uid)->count();

        $otherScope = $isExternal ? 'internal' : 'external';
        $otherMine  = $this->awaitingMyActionScope((clone $visible)->where('origin_type', $otherScope), $uid)->count();
        $switchMine = $isExternal
            ? ['external' => $counts['mine'], 'internal' => $otherMine]
            : ['internal' => $counts['mine'], 'external' => $otherMine];

        $stageCounts = null;
        if ($isExternal) {
            $openBase    = (clone $scoped)->whereNotIn('overall_status', ['Completed', ...self::CLOSED_STATUSES]);
            $stageCounts = [];
            foreach (self::EXTERNAL_STAGES as $key => $stageName) {
                $stageCounts[$key] = $this->inStage(clone $openBase, $stageName)->count();
            }
        }

        $query = clone $scoped;
        match ($tab) {
            'mine'      => $this->awaitingMyActionScope($query, $uid),
            'completed' => $query->where('overall_status', 'Completed'),
            'closed'    => $query->whereIn('overall_status', self::CLOSED_STATUSES),
            default     => $query->whereNotIn('overall_status', ['Completed', ...self::CLOSED_STATUSES]),
        };

        if ($isExternal && $tab === 'open' && isset(self::EXTERNAL_STAGES[$stage])) {
            $this->inStage($query, self::EXTERNAL_STAGES[$stage]);
        } else {
            $stage = '';
        }
        if ($typeId !== null && $typeId !== '') {
            $query->where('document_type_id', (int) $typeId);
        }
        if (in_array($priority, ['Normal', 'Urgent', 'Rush'], true)) {
            $query->where('priority', $priority);
        }
        if ($isExternal) {
            $from && $query->whereDate('date_received', '>=', $from);
            $to && $query->whereDate('date_received', '<=', $to);
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $query->where(fn($q) => $q->where('tracking_no', 'like', $like)
                ->orWhere('subject', 'like', $like)
                ->orWhere('source_office', 'like', $like)
                ->orWhere('sender_name', 'like', $like)
                ->orWhere('document_number', 'like', $like)
                ->orWhereHas('documentType', fn($t) => $t->where('name', 'like', $like)));
        }

        // Newest first by default (SWR-2026-0050); the list's toggle can flip it to oldest first.
        $sortDir = $request->query('sort') === 'oldest' ? 'asc' : 'desc';
        $isExternal
            ? $query->orderBy('date_received', $sortDir)->orderBy('id', $sortDir)
            : $query->orderBy('created_at', $sortDir)->orderBy('id', $sortDir);

        $page = $query->with([
            'documentType:id,name,code',
            'currentHolder:id,name',
            'routings:id,document_id,status,due_at,stage',
        ])->paginate(\App\Support\PerPage::resolve(self::INDEX_PER_PAGE))->withQueryString();

        $today = now()->startOfDay();

        // Only the visible page is serialised; the full routing/attachment trees live on Show.
        $page->through(function (Document $d) use ($today) {
            $active    = $d->routings->whereIn('status', ['Pending', 'Received']);
            $recipient = $d->routings->where('stage', 'recipient');
            $stageKey  = $d->origin_type !== 'external' ? null : match (true) {
                $active->contains('stage', 'ocd_review')       => 'ocd',
                $active->contains('stage', 'records_dispatch') => 'dispatch',
                $active->contains('stage', 'recipient')        => 'recipient',
                default                                        => null,
            };
            $open = ! in_array($d->overall_status, ['Completed', ...self::CLOSED_STATUSES], true);

            return [
                'id'              => $d->id,
                'tracking_no'     => $d->tracking_no,
                'subject'         => $d->subject,
                'origin_type'     => $d->origin_type,
                'source_office'   => $d->source_office,
                'sender_name'     => $d->sender_name,
                'document_number' => $d->document_number,
                'priority'        => $d->priority,
                'is_confidential' => $d->is_confidential,
                'is_personal'     => (bool) $d->is_personal,
                'overall_status'  => $d->overall_status,
                'date_received'   => $d->date_received?->toDateString(),
                'created_at'      => $d->created_at?->toISOString(),
                'completed_at'    => $d->completed_at?->toISOString(),
                'document_type'   => $d->documentType?->only('id', 'name'),
                'current_holder'  => $d->currentHolder?->only('id', 'name'),
                'has_overdue'     => $d->routings->contains(fn($r) => $r->is_overdue),
                'has_pending'     => $d->routings->contains(fn($r) => $r->status === 'Pending'),
                'stage'           => $stageKey,
                'recipients_total' => $recipient->count(),
                'recipients_done'  => $recipient->where('status', 'Action Taken')->count(),
                'age_days'        => $open && $d->date_received ? (int) $d->date_received->copy()->startOfDay()->diffInDays($today, true) : null,
            ];
        });

        return Inertia::render('DocumentTracking/Index', [
            'documents'       => $page,
            'filters'         => ['scope' => $scope, 'tab' => $tab, 'stage' => $stage, 'sort' => $sortDir === 'asc' ? 'oldest' : 'newest', 'search' => $search, 'type_id' => $typeId ?? '', 'priority' => $priority, 'from' => $from ?? '', 'to' => $to ?? ''],
            'counts'          => $counts,
            'switchMine'      => $switchMine,
            'stageCounts'     => $stageCounts,
            'documentTypes'   => fn() => DocumentType::where('is_active', true)->whereNotIn('code', \App\Services\HR\DtrDocumentTypes::CODES)->orderBy('name')
                                    ->with(['routingSteps.office', 'routingSteps.assignedUser'])
                                    ->get(['id', 'name', 'code', 'routing_type', 'applicable_to', 'lead_time_hours', 'requires_calendar']),
            'users'           => fn() => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'email', 'office_id']),
            'canLogExternal'  => $isAdmin || $isRecords,
            'canLogPersonal'  => $isRecords,
            'canSeeExternal'  => $canSeeExternal,
            'isAdmin'         => $isAdmin,
        ]);
    }

    private function dateParam(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        return $value;
    }

    // ── Store ─────────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        if ($request->boolean('is_personal')) {
            return $this->storePersonal($request);
        }

        $isExternal = $request->input('origin_type') === 'external';

        $data = $request->validate([
            'origin_type'      => 'required|in:internal,external',
            'document_type_id' => 'required|exists:document_types,id',
            'subject'          => 'required|string|max:500',
            'description'      => 'nullable|string|max:5000',
            'priority'         => 'required|in:Normal,Urgent,Rush',
            'urgency'          => 'required|in:Normal,Urgent,Very Urgent',
            'is_confidential'  => 'nullable|boolean',
            'deadline_at'      => 'nullable|date',
            // External-only
            'source_office'    => $isExternal ? 'required|string|max:255' : 'nullable|string|max:255',
            'sender_name'      => 'nullable|string|max:255',
            'date_of_document' => 'nullable|date',
            'date_received'    => 'nullable|date',
            'document_number'  => 'nullable|string|max:100',
            // Scan upload (base64, Cloudflare-safe)
            'scan_base64'      => 'nullable|string',
            'scan_filename'    => 'nullable|string|max:255',
            'scan_mime'        => 'nullable|string|max:100',
            // Manual first receiver override (used when routing_type = manual)
            'receiver_id'      => 'nullable|exists:users,id',
            'instructions'     => 'nullable|string|max:2000',
            // Calendar of Activities: the settled proposal this document files (required for calendar types)
            'calendar_proposal_id' => 'nullable|integer',
            // Co-proponents prepare an activity proposal together with the filer (the main proponent)
            'co_proponent_ids'   => 'nullable|array|max:10',
            'co_proponent_ids.*' => 'integer|exists:users,id',
        ]);

        $docType = DocumentType::with('routingSteps')->findOrFail($data['document_type_id']);
        $user    = Auth::user();

        // Origin is chosen by the filer, so it must not be a way around a type's own rules: types that carry an
        // approval chain or need the calendar are internal only, and a type must allow the origin it is filed under.
        if ($isExternal && ($docType->requires_calendar || $this->approval->hasApprovalSteps($docType) || $docType->applicable_to === 'internal')) {
            throw ValidationException::withMessages(['document_type_id' => 'This document type cannot be logged as an external document.']);
        }
        if (! $isExternal && $docType->applicable_to === 'external') {
            throw ValidationException::withMessages(['document_type_id' => 'This document type can only be logged as an external document.']);
        }

        $coIds = collect($data['co_proponent_ids'] ?? [])->map(fn ($i) => (int) $i)->reject(fn ($i) => $i === $user->id)->unique()->values();
        if ($coIds->isNotEmpty()) {
            if ($isExternal || ! ($docType->requires_calendar || $this->approval->hasApprovalSteps($docType))) {
                throw ValidationException::withMessages(['co_proponent_ids' => 'Co-proponents can only be added to activity proposals.']);
            }
            if (User::employees()->where('status', '<>', 'inactive')->whereIn('id', $coIds)->count() !== $coIds->count()) {
                throw ValidationException::withMessages(['co_proponent_ids' => 'Co-proponents must be active employees.']);
            }
        }

        // An approval chain must resolve completely (Division Chief of the filer, role holders…) before anything is filed.
        if (! $isExternal) {
            $this->approval->assertFileable($docType, $user);
        }

        // Activity proposals must be settled on the Calendar of Activities first (internal documents only).
        $calendarProposal = null;
        if ($docType->requires_calendar && ! $isExternal) {
            $calendarProposal = CalendarProposal::where('id', $data['calendar_proposal_id'] ?? 0)
                ->where('proponent_id', $user->id)->where('status', 'settled')->first();
            if (! $calendarProposal) {
                throw ValidationException::withMessages(['calendar_proposal_id' => 'Plan this activity on the Calendar of Activities and settle its dates before logging the proposal.']);
            }
        }

        $document = $this->withCalendarGuard($calendarProposal, fn () => DB::transaction(function () use ($data, $docType, $user, $isExternal, $calendarProposal, $coIds) {
            $doc = Document::create([
                'tracking_no'      => $isExternal ? app(DocumentNumberService::class)->nextExternal() : 'TEMP',
                'document_type_id' => $data['document_type_id'],
                'subject'          => $data['subject'],
                'description'      => $data['description'] ?? null,
                'priority'         => $data['priority'],
                'urgency'          => $data['urgency'],
                'is_confidential'  => $data['is_confidential'] ?? false,
                'origin_type'      => $data['origin_type'],
                'source_office'    => $data['source_office'] ?? null,
                'sender_name'      => $data['sender_name'] ?? null,
                'date_of_document' => $data['date_of_document'] ?? null,
                'date_received'    => $data['date_received'] ?? now()->toDateString(),
                'document_number'  => $data['document_number'] ?? null,
                'deadline_at'      => $data['deadline_at'] ?? null,
                'created_by'       => $user->id,
                'overall_status'   => 'In-Transit',
            ]);

            $coIds->isNotEmpty() && $doc->coProponents()->sync($coIds->all());

            // ── Calendar of Activities: write the settled proposal onto the calendar with the document ──
            if ($calendarProposal) {
                $this->calendar->apply($calendarProposal, $doc->id);
                $doc->update([
                    'calendar_proposal_id' => $calendarProposal->id,
                    'calendar_activity_id' => CalendarActivity::where('document_id', $doc->id)->value('id'),
                ]);
            }

            // ── External documents: auto-route to all OCD users for review ────────
            // Flow: Records logs → OCD reviews/comments → OCD forwards back to Records
            //       → Records forwards to target employee (terminal step).
            if ($isExternal) {
                $ocdUsers = User::havingRole('OCD')->where('status', '<>', 'inactive')->get();

                if ($ocdUsers->isNotEmpty()) {
                    foreach ($ocdUsers as $ocd) {
                        DocumentRouting::create([
                            'document_id'  => $doc->id,
                            'sequence'     => 1,
                            'sender_id'    => $user->id,
                            'receiver_id'  => $ocd->id,
                            'status'       => 'Pending',
                            'instructions' => 'Please write your action/instructions on the printed Routing Slip (PSHS-00-F-RMU-01), then scan and upload the signed slip here and return to Records. Records will encode the annotations.',
                            'due_at'       => now()->addHours($docType->lead_time_hours),
                            'is_terminal'  => false,
                            'stage'        => 'ocd_review',
                        ]);
                    }
                    $doc->update(['current_holder_id' => $ocdUsers->first()->id]);
                } else {
                    // Fallback: no OCD users found — Records holds the document
                    logger()->warning("DTS: No active OCD users found for external document {$doc->tracking_no}. Records retains the document.");
                    DocumentRouting::create([
                        'document_id'  => $doc->id,
                        'sequence'     => 1,
                        'sender_id'    => $user->id,
                        'receiver_id'  => $user->id,
                        'status'       => 'Received',
                        'instructions' => 'No OCD user found. Please route manually.',
                        'received_at'  => now(),
                        'is_terminal'  => false,
                        'stage'        => 'records_dispatch',
                    ]);
                    $doc->update(['current_holder_id' => $user->id]);
                }

                return $doc;
            }

            // ── Internal documents: route from type template ───────────────────
            $steps = $docType->routingSteps;
            if ($this->approval->hasApprovalSteps($docType)) {
                $this->approval->createRoutings($doc, $docType, $user);
            } elseif ($docType->routing_type === 'manual' || $steps->isEmpty()) {
                $receiverId = $data['receiver_id'] ?? null;
                if ($receiverId) {
                    DocumentRouting::create([
                        'document_id'  => $doc->id,
                        'sequence'     => 1,
                        'sender_id'    => $user->id,
                        'receiver_id'  => $receiverId,
                        'status'       => 'Pending',
                        'instructions' => $data['instructions'] ?? null,
                        'due_at'       => now()->addHours($docType->lead_time_hours),
                        'is_terminal'  => false,
                    ]);
                    $doc->update(['current_holder_id' => $receiverId]);
                }
            } elseif ($docType->routing_type === 'parallel') {
                foreach ($steps as $step) {
                    $receivers = $this->resolveStepReceivers($step);
                    foreach ($receivers as $recv) {
                        DocumentRouting::create([
                            'document_id'  => $doc->id,
                            'sequence'     => 1,
                            'sender_id'    => $user->id,
                            'receiver_id'  => $recv->id,
                            'status'       => 'Pending',
                            'instructions' => $step->action_required,
                            'due_at'       => now()->addHours($step->lead_time_hours),
                            'is_terminal'  => false,
                        ]);
                    }
                }
            } else {
                // Sequential: activate first step, queue the rest
                foreach ($steps as $i => $step) {
                    $isFirst   = $i === 0;
                    $receivers = $this->resolveStepReceivers($step);
                    foreach ($receivers as $recv) {
                        DocumentRouting::create([
                            'document_id'  => $doc->id,
                            'sequence'     => $step->step_order,
                            'sender_id'    => $user->id,
                            'receiver_id'  => $recv->id,
                            'status'       => $isFirst ? 'Pending' : 'Queued',
                            'instructions' => $step->action_required,
                            'due_at'       => $isFirst ? now()->addHours($step->lead_time_hours) : null,
                            'is_terminal'  => ($i === $steps->count() - 1),
                        ]);
                        if ($isFirst) $doc->update(['current_holder_id' => $recv->id]);
                    }
                }
            }

            return $doc;
        }));

        // Upload scan to Google Drive
        if (! empty($data['scan_base64'])) {
            try {
                $raw      = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $data['scan_base64']));
                if (\App\Support\SafeFile::isDangerous($raw)) {
                    throw new \RuntimeException('Scan rejected: active content (html/svg/script) is not allowed.');
                }
                $fileName = ($data['scan_filename'] ?? $document->tracking_no) . '_scan';
                $mime     = \App\Support\SafeFile::sniff($raw);
                $result   = $this->drive->uploadRaw($raw, $fileName, $mime, $this->dtsFolder(), public: false);

                DocumentAttachment::create([
                    'document_id'   => $document->id,
                    'file_name'     => $data['scan_filename'] ?? $document->tracking_no . '.pdf',
                    'mime_type'     => $mime,
                    'kind'          => 'scan',
                    'file_size'     => strlen($raw),
                    'gdrive_file_id'=> $result['file_id'],
                    'gdrive_link'   => $result['link'],
                    'uploaded_by'   => Auth::id(),
                ]);
            } catch (\Throwable $e) {
                logger()->error('DTS scan upload failed', ['error' => $e->getMessage()]);
            }
        }

        $url = route('document-tracking.show', $document->id);

        if ($document->origin_type === 'external') {
            // External: notify OCD users who were auto-routed to
            $pendingRoutings = $document->routings()->with(['receiver', 'document.documentType'])
                ->where('status', 'Pending')->get();
            foreach ($pendingRoutings as $routing) {
                $recv = $routing->receiver;
                if (! $recv) continue;
                $this->mailer->toRouting($routing, new DocumentCreatedMail($document, $recv->name));
                $this->notify($recv, 'Document Tracking', $document->tracking_no, 'External document routed to you for review', $url);
            }
        } else {
            // Internal: notify first active (Pending) receivers
            $firstRoutings = $document->routings()->with(['sender', 'receiver', 'document.documentType'])
                ->where('status', 'Pending')->get();
            foreach ($firstRoutings as $routing) {
                $recv = $routing->receiver;
                if (! $recv) continue;
                $this->mailer->toRouting($routing, new DocumentCreatedMail($document, $recv->name));
                $this->notify($recv, 'Document Tracking', $document->tracking_no, 'New document requires your review', $url);
            }
        }

        // Co-proponents are told they were added (they can open, edit and follow the proposal).
        foreach ($document->coProponents as $co) {
            $this->notify($co, 'Document Tracking', $document->tracking_no, "{$user->name} added you as a co-proponent", $url);
        }

        return redirect()->route('document-tracking.show', $document->id)
            ->with('success', "Document {$document->tracking_no} logged successfully.");
    }

    /**
     * Personal (non-official) item received for an employee: Records logs it and hands it over.
     * No scan, no OCD review, no routing and no official tracking number; the record is closed as soon as it is logged.
     */
    private function storePersonal(Request $request)
    {
        $user = Auth::user();
        abort_unless($user->hasRole('Records'), 403, 'Only Records can log a personal item.');

        $data = $request->validate([
            'personal_recipient_id' => 'required|integer|exists:users,id',
            'subject'               => 'required|string|max:255',
            'date_received'         => 'nullable|date',
        ]);

        $recipient = User::employees()->where('status', '<>', 'inactive')->find($data['personal_recipient_id']);
        if (! $recipient) {
            throw ValidationException::withMessages(['personal_recipient_id' => 'Select an active employee.']);
        }

        // documents.document_type_id is required; personal items share one hidden type that no one can pick.
        $type = DocumentType::firstOrCreate(
            ['code' => 'PERSONAL'],
            ['name' => 'Personal Item', 'lead_time_hours' => 24, 'is_active' => false, 'routing_type' => 'manual', 'applicable_to' => 'external'],
        );

        $doc = Document::create([
            'tracking_no'           => 'PERS-' . Str::uuid(),   // unique placeholder, replaced below; never shown
            'document_type_id'      => $type->id,
            'subject'               => $data['subject'],
            'priority'              => 'Normal',
            'urgency'               => 'Normal',
            'origin_type'           => 'external',
            'is_personal'           => true,
            'personal_recipient_id' => $recipient->id,
            'date_received'         => $data['date_received'] ?? now()->toDateString(),
            'created_by'            => $user->id,
            'overall_status'        => 'Completed',
            'completed_at'          => now(),
        ]);
        $doc->tracking_no = 'PERS-' . $doc->id;
        $doc->saveQuietly();

        $url = route('document-tracking.show', $doc->id);
        $this->sendMail(fn () => Mail::to($recipient->email)->queue(new \App\Mail\PersonalItemMail($doc, $recipient->name, $user->name)));
        $this->notify($recipient, 'Document Tracking', 'Personal item', 'Records has a personal item for you. Please pick it up.', $url);

        return redirect()->route('document-tracking.index', ['scope' => 'external', 'tab' => 'completed'])
            ->with('success', "Personal item logged. {$recipient->name} has been notified.");
    }

    /**
     * Files a document and, if it carries a calendar proposal that the calendar can no longer honour
     * (a date was taken meanwhile), rolls the filing back and sends the proposal back to planning.
     */
    private function withCalendarGuard(?CalendarProposal $proposal, callable $file): Document
    {
        try {
            return $file();
        } catch (ValidationException $e) {
            $proposal && $this->calendar->returnToDraft($proposal);
            throw $e;
        }
    }

    /**
     * The document was completed: its calendar entry stops being "pending approval" — but only when
     * someone other than the filer completed it, so a proponent cannot approve their own proposal.
     */
    private function finalizeCalendar(Document $doc, User $actor): void
    {
        if ($actor->id === $doc->created_by) {
            return;
        }
        if ($doc->calendar_proposal_id && ($p = CalendarProposal::find($doc->calendar_proposal_id))) {
            $this->calendar->finalize($p);
        }
    }

    /**
     * Withdraw a calendar-linked proposal document (filer or admin): the document is cancelled and the
     * calendar goes back to how it was before the proposal was logged.
     */
    public function withdraw(Request $request, Document $document)
    {
        $user = Auth::user();
        abort_unless($document->created_by === $user->id || $user->hasPermission('documents.approve'), 403);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        if (! $document->calendar_proposal_id || in_array($document->overall_status, ['Completed', 'Cancelled', 'Rejected'], true)) {
            throw ValidationException::withMessages(['reason' => 'Only an unfinished activity proposal can be withdrawn.']);
        }

        $force = $user->hasPermission('planning.calendar.override');

        DB::transaction(function () use ($document, $data, $force) {
            $document->update(['overall_status' => 'Cancelled', 'current_holder_id' => null]);
            $document->routings()->whereIn('status', ['Pending', 'Received', 'Queued'])->update([
                'status' => 'Cancelled', 'action_taken' => 'Withdrawn by the filer: '.$data['reason'], 'action_taken_at' => now(),
            ]);
            $this->calendar->revert(CalendarProposal::findOrFail($document->calendar_proposal_id), $force);
        });

        return $request->wantsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Proposal withdrawn and the calendar restored.');
    }

    /** Finished, rejected and withdrawn documents accept no further routing actions. */
    private function refuseWhenClosed(DocumentRouting $routing): void
    {
        if (in_array($routing->document()->value('overall_status'), ['Completed', 'Rejected', 'Cancelled'], true)) {
            throw ValidationException::withMessages(['routing' => 'This document is closed.']);
        }
    }

    /** An approval step is closed by Approve or Reject only — never by recording an action or forwarding past it. */
    private function refuseOnApprovalStep(DocumentRouting $routing): void
    {
        if ($routing->step_kind === 'approval') {
            throw ValidationException::withMessages(['routing' => 'Use Approve, Return for revision or Reject on this step.']);
        }
    }

    /** Approve or Reject on an approval step. Rejection must be confirmed and carry a reason. */
    public function decide(Request $request, DocumentRouting $routing)
    {
        abort_if(Auth::id() !== $routing->receiver_id, 403);
        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'remarks'  => 'nullable|string|max:2000',
            'confirm'  => 'nullable|boolean',
        ]);

        $doc = $this->flow->decide($routing, Auth::user(), $data['decision'], $data['remarks'] ?? null, (bool) ($data['confirm'] ?? false));
        $message = $data['decision'] === 'approve' ? 'Approved.' : 'Rejected. The filer has been told why.';

        return $request->wantsJson() ? response()->json(['ok' => true, 'status' => $doc->overall_status]) : back()->with('success', $message);
    }

    /** After "Return for revision": the filer (or a co-proponent) sends the revised proposal back to the approver who returned it. */
    public function resubmit(Request $request, Document $document)
    {
        $user = Auth::user();
        abort_unless($this->isFilerOrCo($document, $user->id) || $user->hasPermission('documents.approve'), 403);

        $this->flow->resubmit($document, $user);

        return $request->wantsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Resubmitted. The approver has been asked to decide again.');
    }

    /** The approval chain a filer would be routed through, resolved by name (shown on the filing form). */
    public function chainPreview(Request $request)
    {
        $type = DocumentType::with('routingSteps')->findOrFail($request->integer('document_type_id'));
        $chain = $this->approval->hasApprovalSteps($type) ? $this->approval->preview($type, Auth::user()) : [];

        return response()->json([
            'chain'    => $chain,
            'fileable' => collect($chain)->every(fn ($s) => $s['problem'] === null),
        ]);
    }

    // ── Show ──────────────────────────────────────────────────────────────────

    public function show(Document $document)
    {
        $user    = Auth::user();
        $isAdmin = $user->hasPermission('documents.approve');

        if (! $isAdmin) {
            $uid       = $user->id;
            $hasAccess = $this->isFilerOrCo($document, $uid)
                || (int) $document->personal_recipient_id === $uid
                || ($document->legacy_route_id && $user->hasRole('Records'))
                || $document->routings()->where(fn ($r) => $r->where('sender_id', $uid)->orWhere('receiver_id', $uid))->exists();
            abort_if(! $hasAccess, 403);
        }

        $document->loadMissing('documentType:id,name,code,lead_time_hours,routing_type');

        // Current user's active routing step
        $myRouting = $document->routings()
            ->where('receiver_id', $user->id)
            ->whereIn('status', ['Pending', 'Received'])
            ->orderBy('sequence')
            ->first();

        // All other steps (for return target picker)
        $routingChain = $myRouting
            ? $document->routings()
                ->where('id', '<>', $myRouting->id)
                ->with('receiver:id,name', 'sender:id,name')
                ->orderBy('sequence')
                ->get()
                ->map(fn($r) => [
                    'id'             => $r->id,
                    'sequence'       => $r->sequence,
                    'receiver'       => $r->receiver?->only('id', 'name'),
                    'sender'         => $r->sender?->only('id', 'name'),
                    'status'         => $r->status,
                    'action_taken_at'=> $r->action_taken_at?->toISOString(),
                ])
            : [];

        // Original sender = first step's sender or document creator
        $firstStep      = $document->routings()->orderBy('sequence')->first();
        $originalSender = User::find($firstStep?->sender_id ?? $document->created_by)?->only('id', 'name');

        // Latest action taker = highest-sequence "Action Taken" step's receiver (excluding current)
        $latestActed      = $myRouting
            ? $document->routings()
                ->where('id', '<>', $myRouting->id)
                ->where('status', 'Action Taken')
                ->orderByDesc('sequence')
                ->first()
            : null;
        $latestActionTaker = $latestActed
            ? User::find($latestActed->receiver_id)?->only('id', 'name')
            : null;

        // Receiver can complete if they are the terminal step or routing is manual
        $canCompleteAsReceiver = $myRouting && (
            $myRouting->is_terminal ||
            $document->documentType?->routing_type === 'manual'
        );

        $slip = $this->slips->latestSlip($document);

        return Inertia::render('DocumentTracking/Show', [
            'slipActions'           => RoutingSlipService::ACTIONS,
            'routingSlip'           => $slip ? [
                'id'           => $slip->id,
                'actions'      => $slip->actions ?? [],
                'instructions' => $slip->instructions,
                'due_date'     => $slip->due_date?->toDateString(),
                'recorded_by'  => $slip->recorder?->name,
                'recorded_at'  => $slip->created_at?->toISOString(),
                'encoded_by'   => $slip->encoder?->name,
                'encoded_at'   => $slip->encoded_at?->toISOString(),
                'has_annotations' => $slip->hasAnnotations(),
                'scan_count'   => $slip->attachments()->count(),
            ] : null,
            'officeDispatches'      => $document->officeDispatches()->with('sender:id,name')->get()->map(fn ($o) => [
                'id'          => $o->id,
                'office_name' => $o->office_name,
                'email'       => $o->email,
                'sent_by'     => $o->sender?->name,
                'sent_at'     => $o->sent_at?->toISOString(),
                'email_status' => $o->email_status,
                'emailed_at'  => $o->emailed_at?->toISOString(),
                'email_error' => $o->email_error,
            ]),
            'offices'               => Office::orderBy('name')->get(['id', 'name', 'email']),
            'canReplaceSlipScan'    => $this->canCorrectSlipScan($document, $user),
            'canResendOffice'       => $isAdmin || $user->hasRole('Records'),
            'canResendEmail'        => $this->canManageDispatchEmail($user),
            'canPrintSlip'          => $document->origin_type === 'external' && ! $document->is_personal && (
                $isAdmin || $document->created_by === $user->id || $user->hasAnyRole(['OCD', 'Records']) || (bool) $this->activeSlipRouting($document, $user)
            ),
            'document'              => $this->formatDoc($document),
            'users'                 => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'email', 'office_id']),
            'offices'               => \App\Models\Office::orderBy('name')->get(['id', 'name']),
            'documentTypes'         => DocumentType::where('is_active', true)->whereNotIn('code', \App\Services\HR\DtrDocumentTypes::CODES)->orderBy('name')->get(['id', 'name', 'code', 'applicable_to', 'requires_calendar']),
            'isAdmin'               => $isAdmin,
            'currentUserId'         => $user->id,
            'routingChain'          => $routingChain,
            'originalSender'        => $originalSender,
            'latestActionTaker'     => $latestActionTaker,
            'canCompleteAsReceiver' => $canCompleteAsReceiver,
            'canCompleteAndFile'    => $this->canCompleteAndFile($document, $user),
            'calendar'              => $this->calendarSummary($document, $user),
        ]);
    }

    /** The activity this proposal document put on the Calendar of Activities (null for other documents). */
    private function calendarSummary(Document $document, User $user): ?array
    {
        if (! $document->calendar_proposal_id) {
            return null;
        }
        $activity = $document->calendar_activity_id ? CalendarActivity::with('dates')->find($document->calendar_activity_id) : null;

        return [
            'proposal_status' => CalendarProposal::whereKey($document->calendar_proposal_id)->value('status'),
            'title'           => $activity?->title,
            'dates'           => $activity?->dates->pluck('date')->map->format('Y-m-d')->all() ?? [],
            'can_withdraw'    => ! in_array($document->overall_status, ['Completed', 'Cancelled', 'Rejected'], true)
                && ($document->created_by === $user->id || $user->hasPermission('documents.approve')),
        ];
    }

    // ── Update ────────────────────────────────────────────────────────────────

    public function update(Request $request, Document $document)
    {
        $user    = Auth::user();
        $isAdmin = $user->hasPermission('documents.approve');

        abort_if(
            ! $isAdmin && ! $this->isFilerOrCo($document, $user->id),
            403,
            'You can only edit documents you created or co-prepared.'
        );
        abort_if(
            in_array($document->overall_status, ['Completed', 'Rejected', 'Cancelled'], true),
            422,
            'This document is closed and can no longer be edited.'
        );

        $isExternal = $document->origin_type === 'external';

        $data = $request->validate([
            'document_type_id' => 'required|exists:document_types,id',
            'subject'          => 'required|string|max:500',
            'description'      => 'nullable|string|max:5000',
            'priority'         => 'required|in:Normal,Urgent,Rush',
            'urgency'          => 'required|in:Normal,Urgent,Very Urgent',
            'is_confidential'  => 'nullable|boolean',
            'deadline_at'      => 'nullable|date',
            // External-only
            'source_office'    => $isExternal ? 'required|string|max:255' : 'nullable|string|max:255',
            'sender_name'      => 'nullable|string|max:255',
            'date_of_document' => 'nullable|date',
            'date_received'    => 'nullable|date',
            'document_number'  => 'nullable|string|max:100',
        ]);

        // An activity proposal stays one, and nothing becomes one without settling on the calendar.
        if ((int) $data['document_type_id'] !== (int) $document->document_type_id
            && ($document->calendar_proposal_id || DocumentType::whereKey($data['document_type_id'])->value('requires_calendar'))) {
            throw ValidationException::withMessages(['document_type_id' => 'The type of an activity proposal cannot be changed, and a document cannot become one after it is filed.']);
        }

        $document->update($data);

        return back()->with('success', 'Document details updated.');
    }

    // ── Review (unified: return / forward / complete) ──────────────────────────

    public function review(Request $request, DocumentRouting $routing)
    {
        $user = Auth::user();
        abort_if($user->id !== $routing->receiver_id, 403);
        abort_if(! in_array($routing->status, ['Pending', 'Received']), 422, 'Cannot review this step.');
        abort_if($routing->reviewed_at !== null, 422, 'Already reviewed.');
        $this->refuseWhenClosed($routing);
        // Approval steps are decided with Approve / Return for revision / Reject only (decide() and returnDoc()) —
        // the generic review form would forward, complete or send the document back past them.
        $this->refuseOnApprovalStep($routing);

        $stage      = $routing->stage;
        $slipStage  = in_array($stage, ['ocd_review', 'records_dispatch'], true);

        $data = $request->validate([
            'decision'                 => 'required|in:return,forward,complete',
            'action_taken'             => 'nullable|string|max:2000',
            'remarks'                  => 'nullable|string|max:2000',
            'return_target'            => 'required_if:decision,return|nullable|in:original,latest_action_taker,step',
            'return_target_routing_id' => 'required_if:return_target,step|nullable|exists:document_routings,id',
            'return_reason'            => 'required_if:decision,return|nullable|string|max:2000',
            'forward_to'               => ($slipStage ? 'nullable' : 'required_if:decision,forward|nullable') . '|exists:users,id',
            'forward_to_ids'           => 'nullable|array|max:50',
            'forward_to_ids.*'         => 'integer|exists:users,id',
            'forward_to_office_ids'    => 'nullable|array|max:50',
            'forward_to_office_ids.*'  => 'integer|exists:offices,id',
            // Dispatch form: the routing slip annotations may be typed in the same step
            'slip_actions'             => 'nullable|array',
            'slip_actions.*'           => 'string|max:60',
            'slip_instructions'        => 'nullable|string|max:2000',
            'slip_due_date'            => 'nullable|date',
            'instructions'             => 'nullable|string|max:2000',
            'completion_notes'         => 'nullable|string|max:2000',
        ]);

        $doc = $routing->document()->with('documentType')->first();

        // Nothing may complete the document while an approval step is still undecided.
        if ($data['decision'] === 'complete' && $this->flow->hasOpenApproval($doc)) {
            throw ValidationException::withMessages(['routing' => 'This document is waiting on its approval steps.']);
        }

        if ($data['decision'] === 'complete') {
            abort_if($slipStage, 422, 'Forward this document instead of completing it.');
            $canComplete = $routing->is_terminal || $doc->documentType?->routing_type === 'manual';
            abort_if(! $canComplete, 403, 'You are not the final step in this routing chain.');
        }

        $packet = null;
        if ($data['decision'] === 'forward' && $slipStage) {
            if (! $this->slips->latestSlipHasScan($doc)) {
                throw ValidationException::withMessages(['forward_to' => 'Upload the signed Routing Slip scan before forwarding.']);
            }
            if ($stage === 'records_dispatch') {
                // Annotations typed on the dispatch form are saved onto the slip first.
                if (! empty($data['slip_actions']) || filled($data['slip_instructions'] ?? null)) {
                    $this->slips->encode($doc, $user, [
                        'actions'      => $data['slip_actions'] ?? [],
                        'instructions' => $data['slip_instructions'] ?? null,
                        'due_date'     => $data['slip_due_date'] ?? null,
                    ]);
                }
                if (! $this->slips->latestSlipHasAnnotations($doc)) {
                    throw ValidationException::withMessages(['forward_to' => 'Tick the actions or write the instructions from the Routing Slip before dispatching.']);
                }
                if (empty($data['forward_to_ids']) && empty($data['forward_to_office_ids'])) {
                    throw ValidationException::withMessages(['forward_to_ids' => 'Select at least one recipient.']);
                }
                foreach (Office::whereIn('id', $data['forward_to_office_ids'] ?? [])->get() as $office) {
                    if (! filled($office->email)) {
                        throw ValidationException::withMessages(['forward_to_office_ids' => "{$office->name} has no email set. An administrator can add it under Data Management → Offices."]);
                    }
                }
                $packet = $this->slips->buildPacket($doc, $user);
            }
        }

        DB::transaction(function () use ($data, $routing, $doc, $user, $stage) {
            match ($data['decision']) {
                'return'   => $this->execReturn($data, $routing, $doc, $user),
                'forward'  => match ($stage) {
                    'ocd_review'       => $this->execReturnToRecords($data, $routing, $doc, $user),
                    'records_dispatch' => $this->execDispatch($data, $routing, $doc, $user),
                    default            => $this->execForward($data, $routing, $doc, $user),
                },
                'complete' => $this->execComplete($data, $routing, $doc, $user),
            };
        });

        $response = back()->with('success', match ($data['decision']) {
            'return'   => 'Document returned.',
            'forward'  => match ($stage) {
                'ocd_review'       => 'Routing slip recorded. Document returned to Records for dispatch.',
                'records_dispatch' => $this->dispatchSummary($data),
                default            => 'Document forwarded.',
            },
            'complete' => 'Document completed and filed.',
        });
        if ($packet && ! $packet['ok']) {
            $response->with('warning', 'Dispatched, but the merged Routing Packet could not be built (' . $packet['error'] . '). Recipients will see the separate files instead.');
        }
        return $response;
    }

    private function execReturn(array $data, DocumentRouting $routing, Document $doc, User $user): void
    {
        $targetId = match ($data['return_target']) {
            'original'            => $this->resolveOriginalSenderId($doc),
            'latest_action_taker' => $this->resolveLatestActionTakerId($doc, $routing->id),
            'step'                => DocumentRouting::findOrFail($data['return_target_routing_id'])->receiver_id,
        };
        abort_if(! $targetId, 422, 'Could not resolve return target.');

        $routing->update([
            'status'        => 'Returned',
            'returned_at'   => now(),
            'reviewed_at'   => now(),
            'return_reason' => $data['return_reason'],
            'action_taken'  => $data['action_taken'] ?? null,
            'remarks'       => $data['remarks'] ?? null,
            'received_at'   => $routing->received_at ?? now(),
        ]);

        $newRouting = DocumentRouting::create([
            'document_id'  => $routing->document_id,
            'sequence'     => $routing->sequence + 1,
            'sender_id'    => $user->id,
            'receiver_id'  => $targetId,
            'status'       => 'Pending',
            'instructions' => 'Returned: ' . $data['return_reason'],
            'due_at'       => now()->addHours($doc->documentType?->lead_time_hours ?? 24),
            'is_terminal'  => false,
        ]);

        $doc->update([
            'current_holder_id' => $targetId,
            'overall_status'    => 'Returned',
        ]);

        $this->grantDriveAccess($doc, (int) $targetId);
        $newRouting->load(['sender', 'receiver', 'document']);
        $target = User::find($targetId);
        if ($target) {
            $this->mailer->toRouting($newRouting, new DocumentReturnedMail($newRouting));
            $this->notify($target, 'Document Tracking', $doc->tracking_no, "Document returned to you by {$user->name}", route('document-tracking.show', $doc->id));
        }
    }

    private function execForward(array $data, DocumentRouting $routing, Document $doc, User $user): void
    {
        $routing->update([
            'status'       => 'Forwarded',
            'forwarded_at' => now(),
            'reviewed_at'  => now(),
            'action_taken' => $data['action_taken'] ?? null,
            'remarks'      => $data['remarks'] ?? null,
            'received_at'  => $routing->received_at ?? now(),
        ]);

        // For external docs, Records forwarding to an employee is the terminal step
        $isTerminal = $doc->origin_type === 'external' && $user->hasRole('Records');

        $newRouting = DocumentRouting::create([
            'document_id'  => $routing->document_id,
            'sequence'     => $routing->sequence + 1,
            'sender_id'    => $user->id,
            'receiver_id'  => $data['forward_to'],
            'status'       => 'Pending',
            'instructions' => $data['instructions'] ?? null,
            'due_at'       => now()->addHours($doc->documentType?->lead_time_hours ?? 24),
            'is_terminal'  => $isTerminal,
        ]);

        $doc->update(['current_holder_id' => $data['forward_to']]);
        $this->grantDriveAccess($doc, (int) $data['forward_to']);

        $newRouting->load(['document.documentType', 'sender', 'receiver']);
        if ($newRouting->receiver) {
            $this->mailer->toRouting($newRouting, new DocumentRoutedMail($newRouting, 'forwarded'));
            $this->notify($newRouting->receiver, 'Document Tracking', $doc->tracking_no, 'Document forwarded to you', route('document-tracking.show', $doc->id));
        }
    }

    /** OCD → Records: the only allowed forward target for an OCD review step. */
    private function execReturnToRecords(array $data, DocumentRouting $routing, Document $doc, User $user): void
    {
        $recordsId = $routing->sender_id;

        $routing->update([
            'status'       => 'Forwarded',
            'forwarded_at' => now(),
            'reviewed_at'  => now(),
            'action_taken' => $data['action_taken'] ?? $this->slips->instructionText($doc),
            'remarks'      => $data['remarks'] ?? null,
            'received_at'  => $routing->received_at ?? now(),
        ]);

        // The first OCD user to act closes the other OCD users' parallel review steps.
        $doc->routings()
            ->where('id', '<>', $routing->id)
            ->where('stage', 'ocd_review')
            ->whereIn('status', ['Pending', 'Received'])
            ->update([
                'status'          => 'Action Taken',
                'action_taken'    => "Reviewed by {$user->name}.",
                'action_taken_at' => now(),
                'reviewed_at'     => now(),
                'received_at'     => now(),
            ]);

        $new = DocumentRouting::create([
            'document_id'  => $doc->id,
            'sequence'     => $routing->sequence + 1,
            'sender_id'    => $user->id,
            'receiver_id'  => $recordsId,
            'status'       => 'Pending',
            'instructions' => $this->slips->instructionText($doc) ?: 'OCD review recorded. Please dispatch to the concerned employees.',
            'due_at'       => now()->addHours($doc->documentType?->lead_time_hours ?? 24),
            'is_terminal'  => false,
            'stage'        => 'records_dispatch',
        ]);

        $doc->update(['current_holder_id' => $recordsId]);

        $new->load(['document.documentType', 'sender', 'receiver']);
        if ($new->receiver) {
            $this->mailer->toRouting($new, new DocumentRoutedMail($new, 'forwarded'));
            $this->notify($new->receiver, 'Document Tracking', $doc->tracking_no, 'OCD reviewed — ready for your dispatch', route('document-tracking.show', $doc->id));
        }
    }

    /** Records → employees (parallel steps, each completes their own) and/or office mailboxes (email only). */
    private function execDispatch(array $data, DocumentRouting $routing, Document $doc, User $user): void
    {
        $recipients = User::whereIn('id', array_unique($data['forward_to_ids'] ?? []))
            ->where('status', '<>', 'inactive')->get();
        $offices    = Office::whereIn('id', array_unique($data['forward_to_office_ids'] ?? []))->get();
        if ($recipients->isEmpty() && $offices->isEmpty()) {
            throw ValidationException::withMessages(['forward_to_ids' => 'Select at least one active recipient or an office.']);
        }

        $officeOnly = $recipients->isEmpty();

        $routing->update([
            'status'       => 'Forwarded',
            'forwarded_at' => now(),
            'reviewed_at'  => now(),
            'action_taken' => $officeOnly
                ? 'Dispatched by email to ' . $offices->pluck('name')->implode(', ') . '.'
                : ($data['action_taken'] ?? null),
            'remarks'      => $data['remarks'] ?? null,
            'received_at'  => $routing->received_at ?? now(),
        ]);

        $slip         = $this->slips->latestSlip($doc);
        $instructions = filled($data['instructions'] ?? null) ? $data['instructions'] : $this->slips->instructionText($doc);
        $dueAt        = $slip?->due_date ? $slip->due_date->copy()->endOfDay() : now()->addHours($doc->documentType?->lead_time_hours ?? 24);

        $created = [];
        foreach ($recipients as $r) {
            $created[] = DocumentRouting::create([
                'document_id'  => $doc->id,
                'sequence'     => $routing->sequence + 1,
                'sender_id'    => $user->id,
                'receiver_id'  => $r->id,
                'status'       => 'Pending',
                'instructions' => $instructions,
                'due_at'       => $dueAt,
                'is_terminal'  => true,
                'stage'        => 'recipient',
            ]);
        }

        if ($officeOnly) {
            // Offices have no login, so nobody in the system can act on it: the dispatch itself closes the document.
            $doc->update(['overall_status' => 'Completed', 'completed_at' => now(), 'current_holder_id' => null]);
        } else {
            $doc->update(['current_holder_id' => $recipients->first()->id, 'overall_status' => 'In-Transit']);
        }

        foreach ($created as $new) {
            $this->grantDriveAccess($doc, $new->receiver_id);
            $new->load(['sender', 'receiver']);
            if ($new->receiver) {
                $this->mailer->toRouting($new, new DocumentDispatchedMail($doc, $new->receiver->name, $user->name, recipientId: $new->receiver_id));
                $this->notify($new->receiver, 'Document Tracking', $doc->tracking_no, 'Document forwarded to you', route('document-tracking.show', $doc->id));
            }
        }

        foreach ($offices as $office) {
            $this->emailOffice($doc, $office->id, $office->name, $office->email, $user);
        }

        // FYI to each receiver's unit head (office head, else division chief): the document is now with their unit.
        $this->notifyUnitHeads($doc, $recipients, $user);
    }

    /** In-app FYI to the unit head of every dispatched employee (once each; never the dispatcher or the receiver). */
    private function notifyUnitHeads(Document $doc, \Illuminate\Support\Collection $recipients, User $dispatcher): void
    {
        $recipientIds = $recipients->pluck('id')->all();
        $perHead = [];

        // users.office is also a legacy string column that shadows the relation, so look the office up by id.
        $offices = Office::with('unitHeadUser')->whereIn('id', $recipients->pluck('office_id')->filter()->unique())->get()->keyBy('id');

        foreach ($recipients->load('division.divisionchief') as $r) {
            $head = ($r->office_id ? $offices->get($r->office_id)?->unitHeadUser : null) ?? $r->division?->divisionchief;
            if (! $head || $head->status === 'inactive' || $head->id === $dispatcher->id || in_array($head->id, $recipientIds, true)) {
                continue;
            }
            $perHead[$head->id]['user'] = $head;
            $perHead[$head->id]['names'][] = $r->name;
        }

        foreach ($perHead as $entry) {
            $this->notify($entry['user'], 'Document Tracking', $doc->tracking_no,
                'Document dispatched to your unit: ' . implode(', ', $entry['names']), route('document-tracking.show', $doc->id));
        }
    }

    /** Logs the email to an office mailbox and queues it (the Routing Packet travels as an attachment). */
    private function emailOffice(Document $doc, ?int $officeId, string $officeName, string $email, User $user): void
    {
        $this->mailer->toOffice($doc, $officeId, $officeName, $email, $user->id,
            new DocumentDispatchedMail($doc, $officeName, $user->name, $officeName, attachPacket: true));
    }

    /** "Dispatched to 3 recipients and 1 office; emails queued. 1 has no email on file." */
    private function dispatchSummary(array $data): string
    {
        $users   = User::whereIn('id', array_unique($data['forward_to_ids'] ?? []))->where('status', '<>', 'inactive')->get();
        $offices = count(array_unique($data['forward_to_office_ids'] ?? []));
        $noEmail = $users->filter(fn ($u) => ! filled($u->email))->count();

        $parts = [];
        if ($users->isNotEmpty()) {
            $parts[] = $users->count() . ' recipient' . ($users->count() === 1 ? '' : 's');
        }
        if ($offices) {
            $parts[] = $offices . ' office' . ($offices === 1 ? '' : 's');
        }

        return 'Dispatched to ' . implode(' and ', $parts) . '; emails queued.'
            . ($noEmail ? " {$noEmail} " . ($noEmail === 1 ? 'has' : 'have') . ' no email on file.' : '')
            . ' Check the Email status on this page to confirm delivery.';
    }

    /** Records re-sends the dispatch email to an office (bounced or corrected address). */
    public function resendOfficeDispatch(Document $document, DocumentOfficeDispatch $dispatch)
    {
        $user = Auth::user();
        abort_if($dispatch->document_id !== $document->id, 404);
        abort_if(! $this->canManageDispatchEmail($user), 403);

        // The office's current address is used when it has been corrected since.
        $this->mailer->resendOffice($dispatch, $user->id);

        return back()->with('success', "Dispatch email queued again for {$dispatch->office_name}.");
    }

    /** Records / document admins see delivery status and may resend. */
    private function canManageDispatchEmail(?User $user): bool
    {
        return $user && ($user->hasPermission('documents.approve') || $user->hasRole('Records'));
    }

    /** Re-queue the routed / dispatched email for one recipient's step. */
    public function resendRoutingEmail(DocumentRouting $routing)
    {
        abort_if(! $this->canManageDispatchEmail(Auth::user()), 403);
        abort_if($routing->status === 'Queued', 422, 'This step has not been reached yet, so nothing was sent.');

        $this->mailer->resendRouting($routing);

        return back()->with('success', 'Email queued again for ' . ($routing->receiver?->name ?? 'the recipient') . '.');
    }

    /** Re-queue every email on this document that never went out. */
    public function resendUnsentEmails(Document $document)
    {
        $user = Auth::user();
        abort_if(! $this->canManageDispatchEmail($user), 403);

        $n = $this->mailer->resendUnsent($document, $user->id);
        $total = $n['routings'] + $n['offices'];

        return back()->with($total ? 'success' : 'info', $total ? "Queued {$total} email(s) again." : 'Every email on this document has already been sent.');
    }

    private function execComplete(array $data, DocumentRouting $routing, Document $doc, User $user): void
    {
        // Recipient step of an external dispatch: close only this step; the document completes
        // when the last recipient is done.
        if ($routing->stage === 'recipient') {
            $routing->update([
                'status'          => 'Action Taken',
                'action_taken_at' => now(),
                'reviewed_at'     => now(),
                'received_at'     => $routing->received_at ?? now(),
                'action_taken'    => $data['completion_notes'] ?? 'Document reviewed and process completed.',
            ]);

            $remaining = $doc->routings()
                ->where('stage', 'recipient')
                ->whereIn('status', ['Pending', 'Received'])
                ->orderBy('id')->get();

            if ($remaining->isNotEmpty()) {
                $doc->update(['current_holder_id' => $remaining->first()->receiver_id]);
                return;
            }
        } else {
            $routing->update([
                'status'          => 'Action Taken',
                'action_taken_at' => now(),
                'reviewed_at'     => now(),
                'received_at'     => $routing->received_at ?? now(),
                'action_taken'    => $data['completion_notes'] ?? 'Document reviewed and process completed.',
            ]);
        }

        $doc->update([
            'overall_status'    => 'Completed',
            'completed_at'      => now(),
            'current_holder_id' => null,
        ]);
        $this->finalizeCalendar($doc, $user);

        $doc->routings()
            ->where('id', '<>', $routing->id)
            ->whereIn('status', ['Pending', 'Received', 'Queued'])
            ->update([
                'status'          => 'Action Taken',
                'action_taken'    => 'Document completed.',
                'action_taken_at' => now(),
                'received_at'     => now(),
            ]);

        $url     = route('document-tracking.show', $doc->id);
        $creator = $doc->creator;
        if ($creator && $creator->id !== $user->id) {
            $this->sendMail(fn() => Mail::to($creator->email)->queue(new DocumentCompletedMail($doc, $creator->name, $user->name)));
            $this->notify($creator, 'Document Tracking', $doc->tracking_no, 'Document completed and filed', $url);
        }
        foreach (User::havingRole('OCD')->where('id', '<>', $user->id)->get() as $ocd) {
            $this->sendMail(fn() => Mail::to($ocd->email)->queue(new DocumentCompletedMail($doc, $ocd->name, $user->name)));
            $this->notify($ocd, 'Document Tracking', $doc->tracking_no, 'Document completed and filed', $url);
        }
    }

    private function resolveOriginalSenderId(Document $doc): ?int
    {
        $first = $doc->routings()->orderBy('sequence')->first();
        return $first?->sender_id ?? $doc->created_by;
    }

    private function resolveLatestActionTakerId(Document $doc, int $excludeRoutingId): ?int
    {
        return $doc->routings()
            ->where('id', '<>', $excludeRoutingId)
            ->where('status', 'Action Taken')
            ->orderByDesc('sequence')
            ->value('receiver_id');
    }

    // ── Receive ───────────────────────────────────────────────────────────────

    public function receive(DocumentRouting $routing)
    {
        abort_if(Auth::id() !== $routing->receiver_id, 403);
        abort_if($routing->status !== 'Pending', 422, 'Already acknowledged.');
        $this->refuseWhenClosed($routing);

        $routing->update(['status' => 'Received', 'received_at' => now()]);

        $routing->load(['document', 'sender', 'receiver']);
        if ($routing->sender) {
            $this->sendMail(fn() => Mail::to($routing->sender->email)->queue(new DocumentReceivedMail($routing)));
            $this->notify($routing->sender, 'Document Tracking', $routing->document->tracking_no, "Acknowledged by {$routing->receiver->name}", route('document-tracking.show', $routing->document_id));
        }

        return back()->with('success', 'Document acknowledged.');
    }

    // ── Annotate ──────────────────────────────────────────────────────────────

    public function annotate(Request $request, Document $document)
    {
        $uid = Auth::id();
        $canAnnotate = $this->isFilerOrCo($document, $uid)
            || $document->routings()->where('receiver_id', $uid)->exists()
            || Auth::user()->hasAnyPermission(['documents.approve', 'documents.update']);
        abort_if(! $canAnnotate, 403);

        $data = $request->validate(['remarks' => 'required|string|max:2000']);

        // Update the latest active routing for this user, or the latest overall
        $routing = $document->routings()
            ->where('receiver_id', $uid)
            ->whereIn('status', ['Pending', 'Received'])
            ->latest()
            ->first()
            ?? $document->routings()->latest()->first();

        if ($routing) {
            $routing->update(['remarks' => $data['remarks']]);
        }

        return back()->with('success', 'Note added.');
    }

    // ── Routing Slip (PSHS-00-F-RMU-01) ───────────────────────────────────────

    private function activeSlipRouting(Document $document, User $user): ?DocumentRouting
    {
        return $document->routings()
            ->where('receiver_id', $user->id)
            ->whereIn('stage', ['ocd_review', 'records_dispatch'])
            ->whereIn('status', ['Pending', 'Received'])
            ->orderBy('sequence')
            ->first();
    }

    /**
     * An OCD reviewer may correct their uploaded scan after returning the document to Records,
     * for as long as Records has not dispatched it yet.
     */
    private function canCorrectSlipScan(Document $document, User $user): bool
    {
        return $document->origin_type === 'external'
            && $document->routings()->where('stage', 'records_dispatch')->whereIn('status', ['Pending', 'Received'])->exists()
            && $document->routings()->where('stage', 'ocd_review')->where('receiver_id', $user->id)->exists()
            && $this->slips->latestSlipHasScan($document);
    }

    /** Printable blank routing slip form, pre-filled with date + subject. */
    public function routingSlipPdf(Document $document)
    {
        $user = Auth::user();
        abort_if($document->origin_type !== 'external', 404);

        $allowed = $document->created_by === $user->id
            || $user->hasPermission('documents.approve')
            || $user->hasAnyRole(['OCD', 'Records'])
            || $document->routings()->whereIn('stage', ['ocd_review', 'records_dispatch'])
                ->where(fn($q) => $q->where('receiver_id', $user->id)->orWhere('sender_id', $user->id))->exists();
        abort_if(! $allowed, 403);

        return response($this->slips->renderFormPdf($document), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Routing-Slip-' . $document->tracking_no . '.pdf"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    /** OCD (review step) or Records (dispatch step) uploads the signed slip scan (base64 JSON, Cloudflare-safe). */
    public function recordSlip(Request $request, Document $document)
    {
        $user = Auth::user();
        abort_if(! $this->activeSlipRouting($document, $user) && ! $this->canCorrectSlipScan($document, $user), 403);

        $data = $request->validate([
            'replace'          => 'nullable|boolean',
            'scans'            => 'required|array|min:1|max:' . RoutingSlipService::MAX_SCANS,
            'scans.*.base64'   => 'required|string',
            'scans.*.filename' => 'nullable|string|max:255',
        ]);

        $this->slips->record($document, $user, $data);

        return back()->with('success', 'Routing slip scan uploaded.');
    }

    /** Records types the actions / instructions the OCD wrote on the scanned slip. Locked once dispatched. */
    public function encodeSlip(Request $request, Document $document)
    {
        $user = Auth::user();
        $step = $this->activeSlipRouting($document, $user);
        abort_if(! $step || $step->stage !== 'records_dispatch', 403);

        $data = $request->validate([
            'actions'      => 'nullable|array',
            'actions.*'    => 'string|max:60',
            'instructions' => 'nullable|string|max:2000',
            'due_date'     => 'nullable|date',
        ]);

        $this->slips->encode($document, $user, $data);

        return back()->with('success', 'Routing slip annotations saved.');
    }

    // ── Act ───────────────────────────────────────────────────────────────────

    public function act(Request $request, DocumentRouting $routing)
    {
        abort_if(Auth::id() !== $routing->receiver_id, 403);
        $this->refuseOnApprovalStep($routing);
        $this->refuseWhenClosed($routing);
        abort_if(! in_array($routing->status, ['Pending', 'Received']), 422, 'Cannot act on this step.');

        $data = $request->validate([
            'action_taken' => 'required|string|max:2000',
            'remarks'      => 'nullable|string|max:2000',
        ]);

        $routing->update([
            'status'          => 'Action Taken',
            'action_taken'    => $data['action_taken'],
            'action_taken_at' => now(),
            'remarks'         => $data['remarks'] ?? $routing->remarks,
            'received_at'     => $routing->received_at ?? now(),
        ]);

        // In sequential routing, activate the next Queued step
        $doc = $routing->document;
        if ($doc->documentType?->routing_type === 'sequential') {
            $nextRoutings = $doc->routings()
                ->where('sequence', $routing->sequence + 1)
                ->where('status', 'Queued')
                ->get();
            foreach ($nextRoutings as $next) {
                $next->update([
                    'status' => 'Pending',
                    'due_at' => now()->addHours($next->documentType?->lead_time_hours ?? 24),
                ]);
                $doc->update(['current_holder_id' => $next->receiver_id]);
                if ($next->receiver) {
                    $this->mailer->toRouting($next, new DocumentRoutedMail($next, 'forwarded'));
                    $this->notify($next->receiver, 'Document Tracking', $doc->tracking_no, 'Document routed to you for action', route('document-tracking.show', $doc->id));
                }
            }
        }

        // Notify creator + OCD
        $routing->load(['document.creator', 'receiver']);
        $creator = $routing->document->creator;
        if ($creator && $creator->id !== $routing->receiver_id) {
            $this->sendMail(fn() => Mail::to($creator->email)->queue(
                new \App\Mail\DocumentCompletedMail($routing->document, $creator->name, $routing->receiver->name ?? 'Staff')
            ));
            $this->notify($creator, 'Document Tracking', $routing->document->tracking_no, "Action recorded by {$routing->receiver->name}", route('document-tracking.show', $routing->document_id));
        }

        $ocdUsers = User::havingRole('OCD')->where('id', '<>', $routing->receiver_id)->get();
        foreach ($ocdUsers as $ocd) {
            $this->notify($ocd, 'Document Tracking', $routing->document->tracking_no, "Action recorded on document", route('document-tracking.show', $routing->document_id));
        }

        return back()->with('success', 'Action recorded.');
    }

    // ── Forward ───────────────────────────────────────────────────────────────

    public function forward(Request $request, DocumentRouting $routing)
    {
        abort_if(Auth::id() !== $routing->receiver_id, 403);
        $this->refuseOnApprovalStep($routing);
        abort_if(! in_array($routing->status, ['Pending', 'Received', 'Action Taken'], true), 422, 'This step can no longer be forwarded.');
        $this->refuseWhenClosed($routing);

        $data = $request->validate([
            'receiver_id'  => 'required|exists:users,id',
            'instructions' => 'nullable|string|max:2000',
            'remarks'      => 'nullable|string|max:2000',
        ]);

        $routing->update([
            'status'       => 'Forwarded',
            'forwarded_at' => now(),
            'received_at'  => $routing->received_at ?? now(),
            'remarks'      => $data['remarks'] ?? $routing->remarks,
        ]);

        $doc = $routing->document()->with('documentType')->first();

        $newRouting = DocumentRouting::create([
            'document_id'  => $routing->document_id,
            'sequence'     => $routing->sequence + 1,
            'sender_id'    => Auth::id(),
            'receiver_id'  => $data['receiver_id'],
            'status'       => 'Pending',
            'instructions' => $data['instructions'] ?? null,
            'due_at'       => now()->addHours($doc->documentType?->lead_time_hours ?? 24),
            'is_terminal'  => false,
        ]);

        $doc->update(['current_holder_id' => $data['receiver_id']]);
        $this->grantDriveAccess($doc, (int) $data['receiver_id']);

        $newRouting->load(['document.documentType', 'sender', 'receiver']);
        if ($newRouting->receiver) {
            $this->mailer->toRouting($newRouting, new DocumentRoutedMail($newRouting, 'forwarded'));
            $this->notify($newRouting->receiver, 'Document Tracking', $doc->tracking_no, 'Document forwarded to you', route('document-tracking.show', $doc->id));
        }

        return back()->with('success', 'Document forwarded.');
    }

    // ── Return ────────────────────────────────────────────────────────────────

    public function returnDoc(Request $request, DocumentRouting $routing)
    {
        abort_if(Auth::id() !== $routing->receiver_id, 403);
        abort_if(! in_array($routing->status, ['Pending', 'Received']), 422, 'Cannot return at this stage.');
        $this->refuseWhenClosed($routing);

        $data = $request->validate(['return_reason' => 'required|string|max:2000']);

        $routing->update([
            'status'      => 'Returned',
            'returned_at' => now(),
            'return_reason'=> $data['return_reason'],
            'received_at' => $routing->received_at ?? now(),
        ]);

        $doc = $routing->document;
        $doc->update([
            'current_holder_id' => $routing->sender_id,
            'overall_status'    => 'Returned',
        ]);

        $routing->load(['sender', 'receiver', 'document']);
        if ($routing->sender) {
            $this->sendMail(fn() => Mail::to($routing->sender->email)->queue(new DocumentReturnedMail($routing)));
            $this->notify($routing->sender, 'Document Tracking', $doc->tracking_no, "Document returned by {$routing->receiver->name}", route('document-tracking.show', $doc->id));
        }

        return back()->with('success', 'Document returned to sender.');
    }

    // ── Complete ──────────────────────────────────────────────────────────────

    public function complete(Request $request, Document $document)
    {
        $user      = Auth::user();
        abort_if(! $this->canCompleteAndFile($document, $user), 403);

        $data = $request->validate(['action_taken' => 'nullable|string|max:2000']);

        $document->update([
            'overall_status' => 'Completed',
            'completed_at'   => now(),
            'current_holder_id' => null,
        ]);
        $this->finalizeCalendar($document, $user);

        // Mark all active routings as completed
        $document->routings()->whereIn('status', ['Pending', 'Received', 'Queued'])->update([
            'status'          => 'Action Taken',
            'action_taken'    => $data['action_taken'] ?? 'Document filed and completed.',
            'action_taken_at' => now(),
            'received_at'     => now(),
        ]);

        $completedBy = $user->name;
        $url         = route('document-tracking.show', $document->id);

        $creator = $document->creator;
        if ($creator && $creator->id !== $user->id) {
            $this->sendMail(fn() => Mail::to($creator->email)->queue(new DocumentCompletedMail($document, $creator->name, $completedBy)));
            $this->notify($creator, 'Document Tracking', $document->tracking_no, 'Document completed and filed', $url);
        }

        $ocdUsers = User::havingRole('OCD')->where('id', '<>', $user->id)->get();
        foreach ($ocdUsers as $ocd) {
            $this->sendMail(fn() => Mail::to($ocd->email)->queue(new DocumentCompletedMail($document, $ocd->name, $completedBy)));
            $this->notify($ocd, 'Document Tracking', $document->tracking_no, 'Document completed and filed', $url);
        }

        return back()->with('success', 'Document marked as completed and filed.');
    }

    // ── View Scan (Google Drive proxy) ────────────────────────────────────────

    public function viewScan(Document $document, DocumentAttachment $attachment)
    {
        $user    = Auth::user();
        $isAdmin = $user->hasPermission('documents.approve');

        if (! $isAdmin) {
            $uid       = $user->id;
            $hasAccess = $this->isFilerOrCo($document, $uid)
                || $document->routings()->where(fn ($r) => $r->where('sender_id', $uid)->orWhere('receiver_id', $uid))->exists();
            abort_if(! $hasAccess, 403);
        }

        abort_if($attachment->document_id !== $document->id, 404);
        abort_if(! $attachment->gdrive_file_id, 404, 'No scan available.');
        abort_if($this->restrictedToPacket($document, $user) && $attachment->kind !== 'packet', 403);

        try {
            $file = $this->drive->download($attachment->gdrive_file_id);
            return response($file['content'], 200, \App\Support\SafeFile::headers($file['content'], (string) $attachment->file_name) + [
                'Cache-Control'       => 'private, max-age=300',
            ]);
        } catch (\Throwable $e) {
            logger()->error('DTS scan download failed', ['error' => $e->getMessage()]);
            abort(502, 'Could not retrieve scan from Google Drive.');
        }
    }
}
