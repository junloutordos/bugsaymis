<?php

namespace App\Http\Controllers;

use App\Http\Traits\SignsDocuments;
use App\Jobs\NotifyAddedIssuanceRecipients;
use App\Jobs\ProcessIssuanceRelease;
use App\Jobs\ResendIssuanceEmails;
use App\Mail\IssuanceReleasedMail;
use App\Models\Division;
use App\Models\FacultyLoading\GradeLevel;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Issuance;
use App\Models\IssuanceRecipient;
use App\Models\IssuanceType;
use App\Models\Office;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;
use App\Services\Committee\CommitteeAccess;
use App\Services\DigitalSignatureService;
use App\Services\IssuanceService;
use App\Services\NotificationService;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class IssuanceController extends Controller
{
    use SignsDocuments;

    public function __construct(
        private IssuanceService        $svc,
        private DigitalSignatureService $sigService,
        private CommitteeAccess        $committeeAccess,
    ) {}

    // ── Index ─────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user    = $request->user();
        $isAdmin = $user->hasPermission('issuances.manage');
        $search  = trim($request->input('search', ''));

        $myCommitteeIds = $isAdmin ? [] : $this->committeeAccess->issuingCommitteeIds($user);

        $query = Issuance::whereNull('parent_issuance_id')
            ->with(['creator:id,name,position', 'issuerCommittee:id,name,issuance_code'])
            ->withCount([
                'recipients',
                'supplements',
                'recipients as acknowledged_count' => fn($q) => $q->whereNotNull('acknowledged_at'),
                'recipients as email_sent_count'    => fn($q) => $q->where('email_status', 'sent'),
                'recipients as email_failed_count'  => fn($q) => $q->where('email_status', 'failed'),
                'recipients as email_pending_count' => fn($q) => $q->where('email_status', 'pending'),
            ]);

        if (! $isAdmin) {
            // Staff: released issuances addressed to them, plus every issuance of the committees they draft for.
            $query->where(function ($q) use ($user, $myCommitteeIds) {
                $q->where(fn ($r) => $r->where('status', 'released')
                    ->whereHas('recipients', fn ($x) => $x->where('user_id', $user->id)));
                if ($myCommitteeIds) {
                    $q->orWhereIn('issuer_committee_id', $myCommitteeIds);
                }
            });
        } else {
            // OCD: committee drafts stay with the committee until submitted (returned ones are drafts again).
            $query->where(fn ($q) => $q->whereNull('issuer_committee_id')->orWhere('status', '<>', 'draft'));
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'LIKE', $like)
                  ->orWhere('control_number', 'LIKE', $like)
                  ->orWhereHas('creator', fn($c) => $c->where('name', 'LIKE', $like))
                  ->orWhere('content_text', 'LIKE', $like)
                  ->orWhereHas('supplements', fn ($s) => $s
                      ->where('title', 'LIKE', $like)
                      ->orWhere('reference_number', 'LIKE', $like)
                      ->orWhere('content_text', 'LIKE', $like));
            });
        }

        $issuances = $query->latest()->get()->map(fn($i) => [
            'id'               => $i->id,
            'type'             => $i->type,
            'type_label'       => $i->type_label,
            'control_number'   => $i->control_number,
            'title'            => $i->title,
            'status'           => $i->status,
            'archived_at'      => $i->archived_at?->toISOString(),
            'supplements_count'=> $i->supplements_count,
            'recipient_type'   => $i->recipient_type,
            'recipients_count' => $i->recipients_count,
            'acknowledged_count' => $i->acknowledged_count,
            'email_counts'     => $isAdmin ? [
                'sent'    => $i->email_sent_count,
                'failed'  => $i->email_failed_count,
                'pending' => $i->email_pending_count,
                'skipped' => $i->recipients_count - $i->email_sent_count - $i->email_failed_count - $i->email_pending_count,
            ] : null,
            'released_at'      => $i->released_at?->toISOString(),
            'created_at'       => $i->created_at?->toISOString(),
            'creator'          => $i->creator?->only('id', 'name', 'position'),
            'committee'        => $i->issuerCommittee ? ['id' => $i->issuerCommittee->id, 'name' => $i->issuerCommittee->name] : null,
            'return_reason'    => $i->return_reason,
            'my_acknowledged_at' => $isAdmin ? null : $i->recipients
                ->where('user_id', $user->id)->first()?->acknowledged_at?->toISOString(),
        ]);

        return Inertia::render('Issuances/Index', [
            'issuances'  => $issuances,
            'isAdmin'    => $isAdmin,
            'typeLabels' => Issuance::typeLabels(),
            'filters'    => ['search' => $search],
            'myCommittees' => $myCommitteeIds ? \App\Models\Committee::whereIn('id', $myCommitteeIds)->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    // ── Create ────────────────────────────────────────────────────────────────

    /** @return array{sections: \Illuminate\Support\Collection, gradeLevels: \Illuminate\Support\Collection, students: \Illuminate\Support\Collection} */
    private function recipientTargetingOptions(): array
    {
        return $this->svc->recipientTargetingOptions();
    }

    public function create()
    {
        return Inertia::render('Issuances/Create', array_merge([
            'typeLabels' => Issuance::typeLabels(),
            'offices'    => Office::orderBy('name')->get(['id', 'name']),
            'divisions'  => Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name', 'acronym']),
            'users'      => User::employees()->where('status', '<>', 'inactive')
                ->orderBy('name')->get(['id', 'name', 'office_id', 'position']),
            'hasPin'     => ! empty(auth()->user()->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri(auth()->user()),
        ], $this->recipientTargetingOptions()));
    }

    public function createSupplement(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if($issuance->isSupplement(), 422, 'Supplemental documents must be attached to a primary issuance.');
        abort_if(! $issuance->isReleased(), 422, 'Only released issuances can receive supplemental documents.');
        abort_if($issuance->isArchived(), 422, 'Unarchive the issuance before adding a supplemental document.');

        return Inertia::render('Issuances/CreateSupplement', [
            'parentIssuance' => [
                'id' => $issuance->id,
                'control_number' => $issuance->control_number,
                'title' => $issuance->title,
                'recipients_count' => $issuance->recipients()->count(),
            ],
            'kindLabels' => Issuance::supplementKindLabels(),
            'hasPin' => ! empty($request->user()->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($request->user()),
        ]);
    }

    public function storeSupplement(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if($issuance->isSupplement() || ! $issuance->isReleased() || $issuance->isArchived(), 422,
            'Supplemental documents can only be added to an active released issuance.');

        $validated = $request->validate([
            'document_kind' => ['required', Rule::in(array_keys(Issuance::supplementKindLabels()))],
            'title' => 'required|string|max:500',
            'content' => 'nullable|string',
            'scan_base64' => 'nullable|string',
            'scan_filename' => 'nullable|string|max:255',
            'scan_mime' => 'required_with:scan_base64|nullable|string|in:application/pdf,image/jpeg,image/png',
            'should_release' => 'nullable|boolean',
            'pin' => 'nullable|string',
        ]);
        abort_if(empty($validated['content']) && empty($validated['scan_base64']), 422,
            'Enter document content or upload a scanned document.');
        if ($validated['should_release'] ?? false) {
            $this->assertSigningPin($request, $validated);
        }

        $supplement = DB::transaction(function () use ($issuance, $validated, $request) {
            $parent = Issuance::whereKey($issuance->id)->lockForUpdate()->firstOrFail();
            $number = ((int) $parent->supplements()
                ->where('document_kind', $validated['document_kind'])->max('supplement_no')) + 1;
            $kindLabel = Issuance::supplementKindLabels()[$validated['document_kind']];
            $technicalNumber = 'SUP-' . substr(str_replace('-', '', (string) Str::uuid()), 0, 26);
            $referenceNumber = "{$kindLabel} No. {$number} to {$parent->control_number}";

            $attachmentPath = $attachmentFilename = $attachmentMime = null;
            if (! empty($validated['scan_base64'])) {
                $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $validated['scan_base64']), true);
                abort_if($raw === false, 422, 'The uploaded document is not valid base64 data.');
                abort_if(strlen($raw) > 20 * 1024 * 1024, 422, 'The uploaded document may not exceed 20 MB.');
                $ext = match ($validated['scan_mime'] ?? '') {
                    'application/pdf' => 'pdf', 'image/png' => 'png', default => 'jpg',
                };
                $attachmentPath = 'issuances/supplements/' . $technicalNumber . '.' . $ext;
                $attachmentFilename = $validated['scan_filename'] ?? ($technicalNumber . '.' . $ext);
                $attachmentMime = $validated['scan_mime'];
                Storage::disk('s3')->put($attachmentPath, $raw);
            }

            return Issuance::create([
                'parent_issuance_id' => $parent->id,
                'document_kind' => $validated['document_kind'],
                'supplement_no' => $number,
                'reference_number' => $referenceNumber,
                'type' => $parent->type,
                'control_number' => $technicalNumber,
                'series_no' => $parent->series_no,
                'year' => $parent->year,
                'month' => $parent->month,
                'title' => $validated['title'],
                'content' => $validated['content'] ?? null,
                'attachment_path' => $attachmentPath,
                'attachment_filename' => $attachmentFilename,
                'attachment_mime' => $attachmentMime,
                'recipient_type' => $parent->recipient_type,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);
        });

        AuditLogger::logModelEvent($supplement, 'created');

        if ($validated['should_release'] ?? false) {
            $this->doRelease($request, $supplement, $validated);
            return redirect()->route('issuances.show', $supplement)->with('success', "{$supplement->display_number} signed and released.");
        }

        return redirect()->route('issuances.show', $supplement)->with('success', "Draft {$supplement->display_number} saved.");
    }

    // ── Store (save draft) ────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $validated = $request->validate(array_merge([
            'type'               => ['required', Rule::in(array_keys(IssuanceType::activeLabels()))],
            'title'              => 'required|string|max:500',
            'content'            => 'nullable|string',
            'scan_base64'        => 'nullable|string',
            'scan_filename'      => 'nullable|string|max:255',
            'scan_mime'          => 'nullable|string',
            'should_release'     => 'nullable|boolean',
            'pin'                => 'nullable|string',
        ], $this->recipientTargetingRules()));

        $this->assertHasRecipientSelection($validated);

        if ($validated['should_release'] ?? false) {
            $this->assertSigningPin($request, $validated);
        }

        $year  = now()->year;
        $month = now()->month;

        $issuance = DB::transaction(function () use ($validated, $year, $month, $request) {
            [$controlNumber, $seriesNo] = $this->svc->nextControlNumber($validated['type'], $year, $month);

            $attachmentPath = null;
            $attachmentFilename = null;
            $attachmentMime = null;

            if (! empty($validated['scan_base64'])) {
                $raw  = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $validated['scan_base64']));
                $ext  = str_contains($validated['scan_mime'] ?? '', 'pdf') ? 'pdf' : 'jpg';
                $attachmentPath     = 'issuances/scans/' . $controlNumber . '.' . $ext;
                $attachmentFilename = $validated['scan_filename'] ?? ($controlNumber . '.' . $ext);
                $attachmentMime     = $validated['scan_mime'] ?? 'application/pdf';
                Storage::disk('s3')->put($attachmentPath, $raw);
            }

            return Issuance::create([
                'type'               => $validated['type'],
                'control_number'     => $controlNumber,
                'series_no'          => $seriesNo,
                'year'               => $year,
                'month'              => $month,
                'title'              => $validated['title'],
                'content'            => $validated['content'] ?? null,
                'attachment_path'    => $attachmentPath,
                'attachment_filename'=> $attachmentFilename,
                'attachment_mime'    => $attachmentMime,
                'recipient_type'     => $this->svc->summarizeSelectedTypes($validated),
                'status'             => 'draft',
                'created_by'         => $request->user()->id,
            ]);
        });

        // If Sign & Release was requested, do it in the same request
        if ($validated['should_release'] ?? false) {
            $this->doRelease($request, $issuance, $validated);
            return redirect()->route('issuances.show', $issuance->id)
                ->with('success', "{$issuance->control_number} signed and released.");
        }

        return redirect()->route('issuances.show', $issuance->id)
            ->with('success', "Draft {$issuance->control_number} saved.");
    }

    private function doRelease(Request $request, Issuance $issuance, array $data): void
    {
        $this->assertSigningPin($request, $data);

        $this->svc->publish($issuance, $data);

        AuditLogger::log([
            'action' => $issuance->isSupplement() ? 'issuance_supplement_released' : 'issuance_released',
            'auditable_type' => Issuance::class,
            'auditable_id' => $issuance->id,
            'new_values' => ['status' => 'released', 'released_at' => $issuance->released_at],
        ]);

        // Sign synchronously (fast — just a DB write)
        try {
            $this->performSign(
                $request,
                Issuance::class,
                $issuance->id,
                'release',
                ($issuance->isSupplement() ? $issuance->display_number : $issuance->type_label) . ": {$issuance->title}",
                $issuance->content_hash,
            );
        } catch (\Throwable $e) {
            logger()->error('Issuance sign failed', ['id' => $issuance->id, 'error' => $e->getMessage()]);
        }

        // Dispatch PDF generation + email/notifications to the queue worker
        // (avoids 504 timeout — queue worker has 600s timeout vs 60s web timeout).
        // Pass primitive ID only — passing the Eloquent model would route through
        // SerializesModels and previously caused "__PHP_Incomplete_Class" errors
        // when an older worker picked up a payload referencing a not-yet-loaded class.
        try {
            ProcessIssuanceRelease::dispatch($issuance->id);
            logger()->info('Issuance release job dispatched', [
                'issuance_id'    => $issuance->id,
                'control_number' => $issuance->control_number,
                'queue'          => config('queue.default'),
            ]);
        } catch (\Throwable $e) {
            logger()->error('Issuance release job dispatch FAILED', [
                'issuance_id' => $issuance->id,
                'error'       => $e->getMessage(),
                'trace'       => $e->getTraceAsString(),
            ]);
        }
    }

    private function assertSigningPin(Request $request, array $data): void
    {
        if (! empty($request->user()->signature_pin)) {
            if (empty($data['pin']) || ! $this->sigService->verifyPin($request->user(), $data['pin'])) {
                throw ValidationException::withMessages([
                    'pin' => 'The digital signature PIN is incorrect.',
                ]);
            }
        }
    }

    private function assertHasRecipientSelection(array $data): void
    {
        $this->svc->assertHasRecipientSelection($data);
    }

    private function recipientTargetingRules(): array
    {
        return $this->svc->recipientTargetingRules();
    }

    // ── Show ──────────────────────────────────────────────────────────────────

    public function show(Request $request, Issuance $issuance)
    {
        $user    = $request->user();
        $isAdmin = $user->hasPermission('issuances.manage');

        // Staff can only view released issuances addressed to them (or their own committee's issuances)
        $committee    = $issuance->issuer_committee_id ? \App\Models\Committee::find($issuance->issuer_committee_id) : null;
        $isIssuerSide = $committee && $this->committeeAccess->canDraftIssuance($user, $committee);
        if (! $isAdmin && ! $isIssuerSide) {
            $isRecipient = $issuance->recipients()->where('user_id', $user->id)->exists();
            abort_if(! $isRecipient || $issuance->status !== 'released', 403);
        }

        $issuance->load([
            'creator:id,name,position', 'submitter:id,name,position', 'signature.signer:id,name,position,electronic_signature',
            'parentIssuance:id,control_number,title,status,archived_at',
        ]);

        $supplements = $issuance->isSupplement() ? collect() : $issuance->supplements()
            ->when(! $isAdmin, fn ($q) => $q->where('status', 'released')
                ->whereHas('recipients', fn ($r) => $r->where('user_id', $user->id)))
            ->withCount(['recipients', 'recipients as acknowledged_count' => fn ($q) => $q->whereNotNull('acknowledged_at')])
            ->get()->map(fn ($s) => [
                'id' => $s->id,
                'kind' => $s->document_kind,
                'kind_label' => $s->document_kind_label,
                'reference_number' => $s->display_number,
                'title' => $s->title,
                'status' => $s->status,
                'archived_at' => $s->archived_at?->toISOString(),
                'released_at' => $s->released_at?->toISOString(),
                'recipients_count' => $s->recipients_count,
                'acknowledged_count' => $s->acknowledged_count,
            ]);

        $recipients = $issuance->recipients()
            ->with(['user:id,name,position,office_id', 'office:id,name', 'student:id,lastname,firstname,middlename'])
            ->get()
            ->map(fn($r) => [
                'id'              => $r->id,
                'user'            => $r->user?->only('id', 'name', 'position'),
                'student'         => $r->student ? ['id' => $r->student->id, 'full_name' => $r->student->full_name] : null,
                'office'          => $r->office?->only('id', 'name'),
                'acknowledged_at' => $r->acknowledged_at?->toISOString(),
                'notified_at'     => $r->notified_at?->toISOString(),
                'email_status'    => $r->email_status,
                'emailed_at'      => $r->emailed_at?->toISOString(),
                'email_error'     => $r->email_error,
                'is_me'           => $r->user_id === $user->id,
            ]);

        $sig         = $issuance->signature;
        $approvalSig = null;
        if ($committee) {
            // Committee issuance: the chair's signature is the issuer's; OCD's countersignature is the approval.
            $all         = \App\Models\DigitalSignature::where('signable_type', Issuance::class)->where('signable_id', $issuance->id)
                ->with('signer:id,name,position,electronic_signature')->orderBy('signed_at')->get();
            $stageOf     = fn ($x) => $x->metadata['stage'] ?? null;
            $sig         = $all->first(fn ($x) => in_array($stageOf($x), ['submit', 'release'], true)) ?? $sig;
            $approvalSig = $all->first(fn ($x) => $stageOf($x) === 'approve');
        }
        $sigUri = $sig?->signer ? $this->sigService->getSignatureDataUri($sig->signer) : null;
        $qrSvg  = $issuance->isReleased() ? $this->svc->generateQrSvg($issuance) : null;

        $myRecipient = $isAdmin ? null
            : $issuance->recipients()->where('user_id', $user->id)->first();

        $targetingOptions = $isAdmin ? $this->recipientTargetingOptions() : ['sections' => [], 'gradeLevels' => [], 'students' => []];

        return Inertia::render('Issuances/Show', [
            'divisions'  => $isAdmin ? Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name', 'acronym']) : [],
            'offices'    => $isAdmin ? Office::orderBy('name')->get(['id', 'name']) : [],
            'users'      => $isAdmin ? User::employees()->where('status', '<>', 'inactive')
                ->orderBy('name')->get(['id', 'name', 'office_id', 'position']) : [],
            'sections'    => $targetingOptions['sections'],
            'gradeLevels' => $targetingOptions['gradeLevels'],
            'students'    => $targetingOptions['students'],
            'issuance'   => [
                'id'               => $issuance->id,
                'type'             => $issuance->type,
                'type_label'       => $issuance->type_label,
                'control_number'   => $issuance->control_number,
                'display_number'   => $issuance->display_number,
                'document_kind'    => $issuance->document_kind,
                'document_kind_label' => $issuance->document_kind_label,
                'is_supplement'    => $issuance->isSupplement(),
                'parent_issuance'  => $issuance->parentIssuance ? [
                    'id' => $issuance->parentIssuance->id,
                    'control_number' => $issuance->parentIssuance->control_number,
                    'title' => $issuance->parentIssuance->title,
                ] : null,
                'title'            => $issuance->title,
                'content'          => $issuance->content,
                'attachment_path'  => $issuance->attachment_path,
                'has_attachment'   => (bool) $issuance->attachment_path,
                'attachment_filename' => $issuance->attachment_filename,
                'recipient_type'   => $issuance->recipient_type,
                'status'           => $issuance->status,
                'archived_at'      => $issuance->archived_at?->toISOString(),
                'archive_reason'   => $issuance->archive_reason,
                'content_hash'     => $issuance->content_hash,
                'qr_token'         => $issuance->qr_token,
                'qr_svg'           => $qrSvg,
                'released_at'      => $issuance->released_at?->toISOString(),
                'created_at'       => $issuance->created_at?->toISOString(),
                'creator'          => $issuance->creator?->only('id', 'name', 'position'),
                'signature'        => $sig ? [
                    'signer'    => $sig->signer?->only('id', 'name', 'position'),
                    'signed_at' => $sig->signed_at?->toISOString(),
                    'sig_uri'   => $sigUri,
                ] : null,
            ],
            'committeeIssuance' => $committee ? [
                'committee'     => ['id' => $committee->id, 'name' => $committee->name],
                'approval_mode' => $issuance->approval_mode,
                'submitted_by'  => $issuance->submitter?->only('id', 'name', 'position'),
                'submitted_at'  => $issuance->submitted_at?->toISOString(),
                'approved_by'   => $approvalSig?->signer?->only('id', 'name', 'position'),
                'approved_at'   => $approvalSig?->signed_at?->toISOString(),
                'return_reason' => $issuance->return_reason,
                'returned_at'   => $issuance->returned_at?->toISOString(),
                'pending_summary' => $issuance->isPendingApproval() || $issuance->isEditable()
                    ? $this->svc->summarizeSelectedTypes($issuance->pending_recipients ?? []) : null,
                'can_edit'      => $isIssuerSide && $issuance->isEditable(),
                'can_sign'      => $isIssuerSide && $issuance->isEditable() && $this->committeeAccess->canSignIssuance($user, $committee),
                'can_approve'   => $isAdmin && $issuance->isPendingApproval(),
            ] : null,
            'recipients'  => $recipients,
            'supplements' => $supplements,
            'isAdmin'     => $isAdmin,
            'hasPin'      => ! empty($user->signature_pin),
            'signatureUri'=> $isAdmin ? $this->sigService->getSignatureDataUri($user) : null,
            'myAcknowledgedAt' => $myRecipient?->acknowledged_at?->toISOString(),
            'verifyUrl'   => $issuance->isReleased()
                ? route('issuances.verify', $issuance->qr_token)
                : null,
        ]);
    }

    // ── Release (sign + publish) ──────────────────────────────────────────────

    public function release(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if(! $issuance->isEditable(), 422, 'Only draft issuances can be released.');
        abort_if($issuance->isArchived(), 422, 'Restore this draft from the archive before releasing it.');
        if ($issuance->isSupplement()) {
            abort_if(! $issuance->parentIssuance?->isReleased() || $issuance->parentIssuance?->isArchived(), 422,
                'The parent issuance must be active and released.');
        }

        $validated = $request->validate(array_merge([
            'pin' => 'nullable|string',
        ], $this->recipientTargetingRules()));

        if (! $issuance->isSupplement()) {
            $this->assertHasRecipientSelection($validated);
        }

        $this->doRelease($request, $issuance, $validated);

        return back()->with('success', "{$issuance->display_number} released to recipients.");
    }

    // ── Committee issuances awaiting OCD ──────────────────────────────────────

    /** OCD approves a committee issuance: countersigns, then releases it to the recipients the committee chose. */
    public function approve(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if(! $issuance->isCommitteeIssued() || ! $issuance->isPendingApproval(), 422, 'This issuance is not waiting for approval.');
        $request->validate(['pin' => 'nullable|string']);
        $this->assertSigningPin($request, $request->all());

        $targeting = $issuance->pending_recipients ?? [];
        $this->svc->assertHasRecipientSelection($targeting);

        $issuance->forceFill(['approved_at' => now(), 'approved_by' => $request->user()->id])->save();
        $this->svc->publish($issuance, $targeting);
        $issuance->update(['pending_recipients' => null]);

        AuditLogger::log([
            'action' => 'committee_issuance_approved', 'auditable_type' => Issuance::class, 'auditable_id' => $issuance->id,
            'new_values' => ['status' => 'released', 'committee_id' => $issuance->issuer_committee_id],
        ]);

        try {
            $this->performSign($request, Issuance::class, $issuance->id, 'approve', "{$issuance->type_label}: {$issuance->title}", $issuance->content_hash);
        } catch (\Throwable $e) {
            logger()->error('Issuance approval sign failed', ['id' => $issuance->id, 'error' => $e->getMessage()]);
        }

        try {
            ProcessIssuanceRelease::dispatch($issuance->id);
        } catch (\Throwable $e) {
            logger()->error('Issuance release job dispatch FAILED', ['issuance_id' => $issuance->id, 'error' => $e->getMessage()]);
        }

        $this->notifyIssuerSide($issuance, 'Approved by OCD and released');

        return back()->with('success', "{$issuance->display_number} approved and released.");
    }

    /** OCD returns a committee issuance with a reason; it becomes an editable draft again for the committee. */
    public function returnToCommittee(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if(! $issuance->isCommitteeIssued() || ! $issuance->isPendingApproval(), 422, 'This issuance is not waiting for approval.');
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        $issuance->update(['status' => 'draft', 'returned_at' => now(), 'return_reason' => $data['reason'], 'content_hash' => null]);

        AuditLogger::log([
            'action' => 'committee_issuance_returned', 'auditable_type' => Issuance::class, 'auditable_id' => $issuance->id,
            'new_values' => ['reason' => $data['reason']],
        ]);

        $this->notifyIssuerSide($issuance, 'Returned by OCD for revision', $data['reason']);

        return back()->with('success', "{$issuance->control_number} returned to the committee.");
    }

    private function notifyIssuerSide(Issuance $issuance, string $status, ?string $remarks = null): void
    {
        User::whereIn('id', array_filter([$issuance->submitted_by, $issuance->created_by]))->get()->unique('id')->each(function (User $u) use ($issuance, $status, $remarks) {
            try {
                NotificationService::notifyUser($u, 'Committee Issuance', $issuance->control_number, $status, route('issuances.show', $issuance->id), $remarks);
            } catch (\Throwable) {}
        });
    }

    public function archive(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if($issuance->isArchived(), 422, 'This record is already archived.');
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);
        $issuance->update([
            'archived_at' => now(),
            'archived_by' => $request->user()->id,
            'archive_reason' => $validated['reason'] ?? null,
        ]);
        AuditLogger::log([
            'action' => 'issuance_archived',
            'auditable_type' => Issuance::class,
            'auditable_id' => $issuance->id,
            'new_values' => ['archived_at' => $issuance->archived_at, 'archive_reason' => $issuance->archive_reason],
        ]);

        return back()->with('success', "{$issuance->display_number} archived.");
    }

    public function unarchive(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if(! $issuance->isArchived(), 422, 'This record is not archived.');
        $issuance->update(['archived_at' => null, 'archived_by' => null, 'archive_reason' => null]);
        AuditLogger::log([
            'action' => 'issuance_unarchived',
            'auditable_type' => Issuance::class,
            'auditable_id' => $issuance->id,
            'old_values' => ['archived' => true],
            'new_values' => ['archived' => false],
        ]);

        return back()->with('success', "{$issuance->display_number} restored from the archive.");
    }

    public function destroy(Request $request, Issuance $issuance)
    {
        abort_if(! $request->user()->hasPermission('issuances.manage'), 403);
        abort_if(! $issuance->isEditable(), 422, 'Released issuances and supplemental documents cannot be deleted. Archive them instead.');
        abort_if($issuance->supplements()->exists(), 422, 'Delete the draft supplemental documents before deleting this issuance.');

        $attachmentPath = $issuance->attachment_path;
        $pdfPath = 'issuances/' . $issuance->control_number . '.pdf';
        AuditLogger::logModelEvent($issuance, 'deleted');
        $issuance->delete();
        if ($attachmentPath) Storage::disk('s3')->delete($attachmentPath);
        Storage::disk('s3')->delete($pdfPath);

        return redirect()->route('issuances.index')->with('success', 'Draft deleted permanently.');
    }

    // ── Acknowledge ───────────────────────────────────────────────────────────

    public function acknowledge(Request $request, Issuance $issuance)
    {
        $uid       = $request->user()->id;
        $recipient = $issuance->recipients()->where('user_id', $uid)->firstOrFail();

        abort_if($recipient->acknowledged_at, 422, 'Already acknowledged.');

        $recipient->update(['acknowledged_at' => now()]);

        // Notify OCD that someone acknowledged
        $creator = $issuance->creator;
        if ($creator) {
            try {
                NotificationService::notifyUser(
                    $creator, 'Issuance', $issuance->control_number,
                    "Acknowledged by {$request->user()->name}",
                    route('issuances.show', $issuance->id),
                );
            } catch (\Throwable) {}
        }

        return back()->with('success', 'Receipt acknowledged.');
    }

    // ── Download PDF ──────────────────────────────────────────────────────────

    public function downloadPdf(Request $request, Issuance $issuance)
    {
        $user    = $request->user();
        $isAdmin = $user->hasPermission('issuances.manage');

        if (! $isAdmin) {
            $isRecipient = $issuance->recipients()->where('user_id', $user->id)->exists();
            abort_if(! $isRecipient || $issuance->status !== 'released', 403);
        }
        abort_if($issuance->isCommitteeIssued() && ! $issuance->isReleased() && ! $isAdmin, 404);

        // Regenerate on demand if not on S3 yet
        $pdfPath = 'issuances/' . $issuance->control_number . '.pdf';
        if (! Storage::disk('s3')->exists($pdfPath)) {
            $pdfPath = $this->svc->generatePdf($issuance);
        }

        $url = Storage::disk('s3')->temporaryUrl($pdfPath, now()->addMinutes(5));
        return redirect($url);
    }

    // ── View scan (S3 proxy) ──────────────────────────────────────────────────

    public function viewScan(Request $request, Issuance $issuance)
    {
        $user    = $request->user();
        $isAdmin = $user->hasPermission('issuances.manage');

        if (! $isAdmin) {
            $committee    = $issuance->issuer_committee_id ? \App\Models\Committee::find($issuance->issuer_committee_id) : null;
            $isIssuerSide = $committee && $this->committeeAccess->canDraftIssuance($user, $committee);
            $isRecipient  = $issuance->recipients()->where('user_id', $user->id)->exists();
            abort_if(! $isIssuerSide && (! $isRecipient || $issuance->status !== 'released'), 403);
        }

        abort_if(! $issuance->attachment_path, 404);

        $content = Storage::disk('s3')->get($issuance->attachment_path);
        return response($content, 200, [
            'Content-Type'        => $issuance->attachment_mime ?? 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $issuance->attachment_filename . '"',
            'Cache-Control'       => 'private, max-age=300',
        ]);
    }

    // ── Add recipients (post-release) ───────────────────────────────────────

    /** Add more recipients to an already-released issuance; new recipients are emailed + bell-notified. */
    public function addRecipients(Request $request, Issuance $issuance)
    {
        abort_if(! $issuance->isReleased(), 422, 'Only released issuances can receive additional recipients.');
        abort_if($issuance->isArchived(), 422, 'Restore this issuance from the archive before adding recipients.');

        $validated = $request->validate($this->recipientTargetingRules());
        $this->assertHasRecipientSelection($validated);

        $newRecipientIds = $this->svc->addRecipients($issuance, $validated);

        if (empty($newRecipientIds)) {
            return back()->with('success', 'No new recipients — everyone selected already has this issuance.');
        }

        AuditLogger::log([
            'action'         => 'issuance_recipients_added',
            'auditable_type' => Issuance::class,
            'auditable_id'   => $issuance->id,
            'new_values'     => ['added_count' => count($newRecipientIds)],
        ]);

        NotifyAddedIssuanceRecipients::dispatch($issuance->id, $newRecipientIds);

        return back()->with('success', count($newRecipientIds) . ' new recipient(s) added and notified.');
    }

    // ── Resend recipient email ───────────────────────────────────────────────

    /** Re-send one recipient's issuance email (e.g. after fixing their email on file). */
    public function resendRecipientEmail(Issuance $issuance, IssuanceRecipient $recipient)
    {
        abort_if($recipient->issuance_id !== $issuance->id, 404);
        abort_if(! $issuance->isReleased(), 422, 'Issuance has not been released yet.');

        $u = $recipient->user;
        if (! $u || empty($u->email)) {
            $recipient->update([
                'email_status' => 'skipped',
                'email_error'  => 'No email on file for this recipient.',
            ]);

            return back()->withErrors(['email' => 'This recipient has no email on file.']);
        }

        try {
            Mail::to($u->email)->send(new IssuanceReleasedMail($issuance, $u->name));
            $recipient->update(['email_status' => 'sent', 'emailed_at' => now(), 'email_error' => null]);

            return back()->with('success', "Issuance re-sent to {$u->email}.");
        } catch (\Throwable $e) {
            $recipient->update(['email_status' => 'failed', 'email_error' => $e->getMessage()]);
            logger()->warning('Issuance resend failed', [
                'issuance_id'  => $issuance->id,
                'recipient_id' => $recipient->id,
                'error'        => $e->getMessage(),
            ]);

            return back()->withErrors(['email' => 'Sending failed: ' . $e->getMessage()]);
        }
    }

    /** Re-send the issuance email to multiple recipients at once (queued — can be the full recipient list). */
    public function resendBulkEmails(Request $request, Issuance $issuance)
    {
        abort_if(! $issuance->isReleased(), 422, 'Issuance has not been released yet.');

        $request->validate([
            'recipient_ids'   => 'required|array|min:1',
            'recipient_ids.*' => 'integer',
            'only_unsent'     => 'sometimes|boolean',
        ]);

        // only_unsent = catch-up for recipients who never got it; skips anyone already emailed.
        $onlyUnsent = $request->boolean('only_unsent');
        $query = $issuance->recipients()->whereIn('id', $request->recipient_ids);
        if ($onlyUnsent) {
            $query->whereIn('email_status', ['pending', 'failed']);
        }
        $ids = $query->pluck('id')->all();
        abort_if(empty($ids), 422, $onlyUnsent ? 'Everyone has already been emailed.' : 'No valid recipients selected.');

        ResendIssuanceEmails::dispatch($issuance->id, $ids, ! $onlyUnsent);

        return back()->with('success', 'Resending to ' . count($ids) . ' recipient(s) — statuses will update shortly.');
    }
}
