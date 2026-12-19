<?php

namespace App\Http\Controllers;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\FacilityRequest;
use App\Models\HR\LeaveApplication;
use App\Models\Issuance;
use App\Models\ITJobRequest;
use App\Models\Division;
use App\Models\MessengerialRequest;
use App\Models\Office;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use App\Models\Administration\CoaCertificate;
use App\Services\CertificateOfAppearanceService;
use App\Services\DigitalSignatureService;
use App\Services\IssuanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class DocumentVerificationController extends Controller
{
    public function __construct(
        private DigitalSignatureService        $svc,
        private IssuanceService                $issuanceSvc,
        private CertificateOfAppearanceService $coaSvc,
    ) {}

    private const STAGE_LABELS = [
        'submission'  => 'Submission',
        'dc_approval' => 'Division Chief Approval',
        'ocd_approval'=> 'OCD Approval',
        'mis_acted'   => 'MIS Action',
        'completion'  => 'Completion',
        'employee_submitted' => 'Submitted by employee',
        'reviewer_approved'  => 'Committee approval',
        'roster_certified'   => 'Roster certification',
    ];

    /**
     * Document-level ITJR verification page — shows all signers for one ITJR.
     * Public, no authentication required.
     */
    public function showItjr(string $itjrNo)
    {
        $jobRequest = ITJobRequest::where('itjr_no', $itjrNo)
            ->with('user:id,name,position')
            ->firstOrFail();

        $signatures = DigitalSignature::where('signable_type', ITJobRequest::class)
            ->where('signable_id', $jobRequest->id)
            ->with('signer:id,name,position,badge_id,electronic_signature')
            ->orderBy('signed_at')
            ->get();

        $entries = $signatures->map(function (DigitalSignature $sig) {
            $valid  = $this->svc->verify($sig->verification_token) !== null;
            $stage  = $sig->metadata['stage'] ?? 'unknown';
            $sigUri = $sig->signer ? $this->svc->getSignatureDataUri($sig->signer) : null;

            return [
                'stage'              => self::STAGE_LABELS[$stage] ?? ucfirst($stage),
                'signer'             => $sig->signer?->name ?? '—',
                'position'           => $sig->signer?->position ?? '—',
                'badge_id'           => $sig->signer?->badge_id ?? null,
                'signed_at'          => DigitalSignatureService::formatSignedAt($sig->signed_at),
                'valid'              => $valid,
                'signature_uri'      => $sigUri,
                'verification_token' => $sig->verification_token,
                'metadata'           => $sig->metadata ?? [],
            ];
        });

        return view('it-job-requests.verify', [
            'jobRequest' => $jobRequest,
            'entries'    => $entries,
            'pdfRef'     => PdfCheckController::refFor(ITJobRequest::class, $jobRequest->id),
        ]);
    }

    /**
     * Employee Digital ID verification — public, no authentication.
     * Resolves the opaque QR token to LIVE employment status. Shows minimal
     * PII only: photo, name, position, unit, employee number, status.
     */
    public function showEmployee(string $token)
    {
        $user = User::where('id_verification_token', $token)->first();

        if (! $user) {
            return Inertia::render('Verify/Employee', [
                'valid'    => false,
                'employee' => null,
                'photoUri' => null,
            ]);
        }

        $division = $user->division_id ? Division::find($user->division_id) : null;
        $office   = $user->office_id ? Office::find($user->office_id) : null;

        return Inertia::render('Verify/Employee', [
            'valid'    => true,
            'employee' => [
                'name'        => $user->name,
                'position'    => $user->position,
                'employee_no' => $user->employee_idno_new,
                'division'    => $division?->division_name,
                'office'      => $office?->name,
                'is_active'   => $user->status === 'active',
            ],
            'photoUri'    => $this->photoDataUri($user->profile_picture),
            'verified_at' => now()->toIso8601String(),
        ]);
    }

    /** Inline a private-S3 profile photo as a data URI (verify page is public — no /media auth). */
    private function photoDataUri(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        try {
            if (Storage::disk('s3')->exists($path)) {
                $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $mime = match ($ext) {
                    'png'         => 'image/png',
                    'webp'        => 'image/webp',
                    'gif'         => 'image/gif',
                    default       => 'image/jpeg',
                };

                return "data:{$mime};base64," . base64_encode(Storage::disk('s3')->get($path));
            }
        } catch (\Exception) {
        }

        return null;
    }

    /**
     * Public verification page — no authentication required.
     */
    public function show(string $token)
    {
        $record = $this->svc->verify($token);

        if (! $record) {
            return Inertia::render('Verify/Show', [
                'valid'   => false,
                'record'  => null,
                'signerSignatureUri' => null,
            ]);
        }

        // A STUDENT's signature (ALP class list): student ids and user ids overlap, so ->signer (the employee relation)
        // must never be read here. Send the scanner to the class-list page instead.
        if ($record->isStudentSigned()) {
            $cycleId = (int) ($record->metadata['cycle_id'] ?? 0);
            $target = match ($record->signable_type) {
                AlpDocument::class => ['alp-document', (int) $record->signable_id],  // President/Treasurer signing a QMS form
                AlpReport::class => ['alp-report', (int) $record->signable_id],
                default => ['alp-class-list', $cycleId],
            };

            return $target[1]
                ? redirect(\Illuminate\Support\Facades\URL::signedRoute('document.verify.doc', ['type' => $target[0], 'id' => $target[1]]))
                : Inertia::render('Verify/Show', ['valid' => false, 'record' => null, 'signerSignatureUri' => null]);
        }

        if ($record->signable_type === \App\Models\Pds::class) {
            return $this->showPds($record);
        }

        if (in_array($record->signable_type, [\App\Models\IHeat\Assessment::class, \App\Models\IHeat\Cycle::class], true)) {
            return $this->showIHeat($record);
        }

        $signerSignatureUri = $this->svc->getSignatureDataUri($record->signer);

        // Every signature on the same document (the scanned one included), so one QR
        // shows the whole signing chain — same as the ITJR document-level page.
        $signatures = DigitalSignature::where('signable_type', $record->signable_type)
            ->where('signable_id', $record->signable_id)
            ->whereNotNull('signable_type')
            ->with('signer:id,name,position')
            ->orderBy('signed_at')
            ->get();

        if ($signatures->isEmpty()) {
            $signatures = collect([$record]);
        }

        $signatureList = $signatures->map(fn (DigitalSignature $sig) => [
            'stage'     => self::STAGE_LABELS[$sig->metadata['stage'] ?? ''] ?? null,
            'name'      => $sig->signer?->name,
            'position'  => $sig->signer?->position,
            'signed_at' => $sig->signed_at->toIso8601String(),
            'image'     => $sig->signer ? $this->svc->getSignatureDataUri($sig->signer) : null,
            'valid'     => $this->svc->verify($sig->verification_token) !== null,
            'scanned'   => $sig->id === $record->id,
        ])->values();

        return Inertia::render('Verify/Show', [
            'valid'  => true,
            'signatures' => $signatureList,
            'record' => [
                'document_title'     => $record->document_title,
                'verification_token' => $record->verification_token,
                'signed_at'          => $record->signed_at->toIso8601String(),
                'metadata'           => $record->metadata,
                'signer' => [
                    'name'     => $record->signer->name,
                    'position' => $record->signer->position,
                    'badge_id' => $record->signer->badge_id,
                ],
            ],
            'signerSignatureUri' => $signerSignatureUri,
            'pdfRef' => $record->signable_id ? PdfCheckController::refFor($record->signable_type, (int) $record->signable_id) : null,
        ]);
    }

    /**
     * Verification page for an iHEAT signature: only the scanned signer, and whether it still matches the document. It
     * never lists the other signers or shows an assessment's content (a hazard self-assessment is personal).
     */
    private function showIHeat(DigitalSignature $record)
    {
        $standing = app(\App\Services\IHeat\IHeatSigningService::class)->standing($record);
        $statusText = match ($standing) {
            'current'    => 'Matches the document the signer signed',
            'changed'    => 'The document changed after this was signed. This signature no longer matches it.',
            default      => 'Superseded. The signer signed a newer version, or the approval was reset.',
        };

        return Inertia::render('Verify/Show', [
            'valid' => true,
            'signatures' => [[
                'stage' => self::STAGE_LABELS[$record->metadata['stage'] ?? ''] ?? null,
                'name' => $record->signer?->name,
                'position' => $record->signer?->position,
                'signed_at' => $record->signed_at->toIso8601String(),
                'image' => null,
                'valid' => $standing === 'current',
                'scanned' => true,
            ]],
            'record' => [
                'document_title' => $record->document_title,
                'verification_token' => $record->verification_token,
                'signed_at' => $record->signed_at->toIso8601String(),
                'metadata' => ['Status' => $statusText],
                'signer' => ['name' => $record->signer?->name, 'position' => $record->signer?->position, 'badge_id' => null],
            ],
            'signerSignatureUri' => null,
            'pdfRef' => PdfCheckController::refFor($record->signable_type, (int) $record->signable_id),
        ]);
    }

    /**
     * Verification page for a signed PDS: who signed and whether it still matches — never the PDS content (it holds
     * government IDs and family data), the signer's badge number or signature image.
     */
    private function showPds(DigitalSignature $record)
    {
        $pds = \App\Models\Pds::find($record->signable_id);
        $status = $pds ? app(\App\Services\Pds\PdsSigningService::class)->status($pds) : ['state' => 'invalid', 'signature' => null];
        $isLatest = $status['signature']?->id === $record->id;
        $current = $isLatest && $status['state'] === 'valid';

        $statusText = match (true) {
            $current => 'Matches the document the employee signed',
            $isLatest && $status['state'] === 'changed' => 'Edited after signing — this signature no longer matches the current document',
            default => 'Superseded — the employee signed a newer version of this PDS',
        };

        return Inertia::render('Verify/Show', [
            'valid' => true,
            'signatures' => [[
                'stage' => 'Employee',
                'name' => $record->signer?->name,
                'position' => $record->signer?->position,
                'signed_at' => $record->signed_at->toIso8601String(),
                'image' => null,
                'valid' => $current,
                'scanned' => true,
            ]],
            'record' => [
                'document_title' => $record->document_title,
                'verification_token' => $record->verification_token,
                'signed_at' => $record->signed_at->toIso8601String(),
                'metadata' => ['Status' => $statusText],
                'signer' => ['name' => $record->signer?->name, 'position' => $record->signer?->position, 'badge_id' => null],
            ],
            'signerSignatureUri' => null,
            'pdfRef' => PdfCheckController::refFor(\App\Models\Pds::class, (int) $record->signable_id),
        ]);
    }

    /**
     * Public QR verification page for issuances — no authentication required.
     */
    public function showIssuance(string $token)
    {
        $issuance = Issuance::where('qr_token', $token)->with([
            'creator:id,name,position', 'signature.signer:id,name,position,electronic_signature',
            'parentIssuance:id,control_number,title,qr_token,status,archived_at',
            'supplements' => fn ($q) => $q->where('status', 'released')
                ->with('creator:id,name,position'),
        ])->first();

        if (! $issuance || $issuance->status !== 'released') {
            return view('issuances.verify', [
                'valid' => false, 'issuance' => null, 'tampered' => false,
                'reason' => null, 'sig' => null, 'sigUri' => null, 'documentUrl' => null,
                'supplements' => collect(), 'parentIssuance' => null,
            ]);
        }

        $sig    = $issuance->signature;
        $sigUri = $sig?->signer ? $this->svc->getSignatureDataUri($sig->signer) : null;

        if ($sig) {
            // Cryptographic check: recompute the content hash from the LIVE row and
            // compare it against the signed, immutable document_hash on the
            // digital_signatures record (frozen at release time). Forging a match
            // requires the KMS/HMAC signing key — not just write access to `issuances`.
            $liveHash        = $this->issuanceSvc->computeHash($issuance);
            $expectedDocHash = hash('sha256', $liveHash);
            $contentMatches  = hash_equals($expectedDocHash, $sig->document_hash);
            $signatureValid  = $this->svc->verify($sig->verification_token) !== null;

            if (! $signatureValid) {
                $tampered = true;
                $reason   = 'signature';
            } elseif (! $contentMatches) {
                $tampered = true;
                $reason   = 'content';
            } else {
                $tampered = false;
                $reason   = null;
            }
        } elseif ($issuance->content_hash) {
            // Legacy fallback for issuances released before signing was wired up:
            // self-referential hash check only.
            $computedHash = $this->issuanceSvc->computeHash($issuance);
            $tampered     = $computedHash !== $issuance->content_hash;
            $reason       = $tampered ? 'legacy' : 'legacy_ok';
        } else {
            $tampered = false;
            $reason   = 'no_signature';
        }

        return view('issuances.verify', [
            'valid'       => true,
            'tampered'    => $tampered,
            'reason'      => $reason,
            'issuance'    => $issuance,
            'sig'         => $sig,
            'sigUri'      => $sigUri,
            'documentUrl' => route('issuances.verify.document', $token),
            'pdfRef'      => PdfCheckController::refFor(Issuance::class, $issuance->id),
            'supplements' => $issuance->isSupplement() ? collect() : $issuance->supplements,
            'parentIssuance' => $issuance->parentIssuance,
        ]);
    }

    /**
     * Public PDF proxy for the system's canonical copy of a released issuance —
     * lets the person scanning the QR visually compare it against the printed
     * document in their hand. No authentication required.
     */
    public function issuanceDocument(string $token)
    {
        $issuance = Issuance::where('qr_token', $token)->first();

        abort_if(! $issuance || $issuance->status !== 'released', 404);

        $pdfPath = 'issuances/' . $issuance->control_number . '.pdf';
        if (! Storage::disk('s3')->exists($pdfPath)) {
            $pdfPath = $this->issuanceSvc->generatePdf($issuance);
        }

        $content = Storage::disk('s3')->get($pdfPath);

        return response($content, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $issuance->display_number . '.pdf"',
            'Cache-Control'       => 'private, max-age=300',
        ]);
    }

    /**
     * Public QR verification page for Certificates of Appearance — no auth required.
     */
    public function showCoa(string $token)
    {
        $certificate = CoaCertificate::where('qr_token', $token)
            ->with(['visit', 'signature.signer:id,name,position'])
            ->first();

        if (! $certificate || $certificate->visit?->status !== 'issued') {
            return view('coa.verify', [
                'valid' => false, 'certificate' => null, 'tampered' => false,
                'reason' => null, 'sig' => null, 'documentUrl' => null,
            ]);
        }

        $sig = $certificate->signature;

        if ($sig) {
            // Recompute the content hash from the LIVE row and compare against the
            // signed, immutable document_hash frozen at issue time (see showIssuance).
            $liveHash        = $this->coaSvc->computeHash($certificate);
            $expectedDocHash = hash('sha256', $liveHash);
            $contentMatches  = hash_equals($expectedDocHash, $sig->document_hash);
            $signatureValid  = $this->svc->verify($sig->verification_token) !== null;

            if (! $signatureValid) {
                $tampered = true;
                $reason   = 'signature';
            } elseif (! $contentMatches) {
                $tampered = true;
                $reason   = 'content';
            } else {
                $tampered = false;
                $reason   = null;
            }
        } else {
            // Every certificate is signed at issue time — a missing signature is itself suspect
            $tampered = true;
            $reason   = 'signature';
        }

        return view('coa.verify', [
            'valid'       => true,
            'tampered'    => $tampered,
            'reason'      => $reason,
            'certificate' => $certificate,
            'sig'         => $sig,
            'documentUrl' => route('coa.verify.document', $token),
            'pdfRef'      => PdfCheckController::refFor(\App\Models\Administration\CoaCertificate::class, $certificate->id),
        ]);
    }

    /**
     * Public PDF proxy for the system's canonical copy of an issued certificate.
     * No authentication required.
     */
    public function coaDocument(string $token)
    {
        $certificate = CoaCertificate::where('qr_token', $token)->with('visit')->first();

        abort_if(! $certificate || $certificate->visit?->status !== 'issued', 404);

        $pdfPath = $this->coaSvc->pdfPath($certificate);
        if (! Storage::disk('s3')->exists($pdfPath)) {
            $pdfPath = $this->coaSvc->generatePdf($certificate);
        }

        return response(Storage::disk('s3')->get($pdfPath), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $certificate->control_number . '.pdf"',
            'Cache-Control'       => 'private, max-age=300',
        ]);
    }

    /**
     * Generic document-level verification page for all non-ITJR modules.
     * Public, no authentication required.
     */
    public function showDocument(string $type, int $id)
    {
        if ($type === 'alp-class-list') {
            // Lists minors' names: the printed QR carries a signed URL, so the (sequential) id alone reads nothing.
            abort_unless(request()->hasValidSignature(), 403);

            return $this->showClassList($id);
        }

        $config = self::DOC_CONFIGS[$type] ?? null;
        abort_if(! $config, 404);

        // Resolve document info (title + requester name)
        $documentTitle  = $config['label'] . ' #' . $id;
        $documentMeta   = null;

        if ($type === 'gatepass') {
            $row = DB::table('gatepass')->where('id', $id)->first();
            abort_if(! $row, 404);
            $documentMeta = $row->purpose ?? null;
        } else {
            $model = $config['class'];
            $doc   = $model::find($id);
            abort_if(! $doc, 404);
            if ($config['title_field']) {
                $documentMeta = $doc->{$config['title_field']} ?? null;
            }
        }

        // Load all digital signatures for this document. A STUDENT's signature (ALP officer on a QMS form) is never read
        // through ->signer (the employee relation; student ids overlap user ids) and, because it names a minor, is only
        // shown on the signed URL the printed QR carries.
        $all = DigitalSignature::where('signable_type', $config['signable_type'])->where('signable_id', $id)->orderBy('signed_at')->get();
        $studentRows = $all->filter(fn (DigitalSignature $s) => $s->isStudentSigned());
        abort_if($studentRows->isNotEmpty() && ! request()->hasValidSignature(), 403);
        $signatures = $all->reject(fn (DigitalSignature $s) => $s->isStudentSigned())->load('signer:id,name,position,badge_id,electronic_signature');

        $entries = $signatures->map(function (DigitalSignature $sig) {
            $valid  = $this->svc->verify($sig->verification_token) !== null;
            $stage  = $sig->metadata['stage'] ?? 'unknown';
            $sigUri = $sig->signer ? $this->svc->getSignatureDataUri($sig->signer) : null;

            return [
                'stage'              => ucwords(str_replace('_', ' ', $stage)),
                'signer'             => $sig->signer?->name ?? '—',
                'position'           => $sig->signer?->position ?? '—',
                'badge_id'           => $sig->signer?->badge_id ?? null,
                'signed_at'          => DigitalSignatureService::formatSignedAt($sig->signed_at),
                'valid'              => $valid,
                'signature_uri'      => $sigUri,
                'verification_token' => $sig->verification_token,
                'metadata'           => $sig->metadata ?? [],
            ];
        });

        if ($studentRows->isNotEmpty() && isset($doc)) {
            $entries = $entries->concat($this->officerFormEntries($studentRows, $doc))->values();
        }

        // The accreditation cover QR also vouches for the officers' e-signatures on the cycle's forms. They are
        // students, so (unlike the employee chain) they appear only on the signed URL the printed QR carries.
        if ($type === 'alp-cycle' && request()->hasValidSignature()) {
            $entries = $entries->concat($this->cycleOfficerEntries($id))->values();
        }

        return view('documents.verify', [
            'documentLabel' => $config['label'],
            'documentTitle' => $documentTitle,
            'documentMeta'  => $documentMeta,
            'entries'       => $entries,
            'pdfRef'        => PdfCheckController::refFor($config['signable_type'], $id),
        ]);
    }

    /** Every ALP officer e-signature on the cycle's forms and reports, each labelled with its form ("DSA-24 · ALP President"). */
    private function cycleOfficerEntries(int $cycleId)
    {
        $forms = AlpDocument::where('alp_program_cycle_id', $cycleId)->get()->concat(AlpReport::where('alp_program_cycle_id', $cycleId)->get())
            ->sortBy('form_code');
        $rows = DigitalSignature::signedByStudents()
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('signable_type', AlpDocument::class)->whereIn('signable_id', $forms->filter(fn ($f) => $f instanceof AlpDocument)->pluck('id')))
                ->orWhere(fn ($w) => $w->where('signable_type', AlpReport::class)->whereIn('signable_id', $forms->filter(fn ($f) => $f instanceof AlpReport)->pluck('id'))))
            ->orderBy('signed_at')->get();

        return $forms->flatMap(function ($form) use ($rows) {
            $mine = $rows->filter(fn ($r) => $r->signable_type === $form::class && (int) $r->signable_id === (int) $form->id);
            $code = preg_replace('/^PSHS-00-F-/', '', (string) $form->form_code);

            return $mine->isEmpty() ? [] : $this->officerFormEntries($mine, $form)->map(function ($e) use ($code) {
                $e['stage'] = $code.' · '.$e['stage'];

                return $e;
            })->all();
        })->values();
    }

    /**
     * The ALP President's/Treasurer's e-signatures on a QMS form: the latest per slot. Valid only while the seal checks
     * out, the signer is still that cycle's officer, and the form is unchanged since. Name/date/validity only — no
     * image, grade/section or photo.
     */
    private function officerFormEntries($studentRows, AlpDocument|AlpReport $form)
    {
        $cycle = AlpProgramCycle::find($form->alp_program_cycle_id);
        $currentHash = app(\App\Services\StudentSignature\FormContentSnapshot::class)->hash($form);
        $resolver = app(\App\Services\ALP\AlpOfficerResolver::class);
        $students = \App\Models\Student::whereIn('id', $studentRows->pluck('signer_id'))->get()->keyBy('id');
        $labels = ['president' => $cycle?->headOfficerTitle() ?? 'ALP President', 'treasurer' => 'ALP Treasurer'];

        return $studentRows->sortByDesc('id')->unique(fn ($s) => $s->metadata['slot'] ?? $s->metadata['stage'] ?? '')->sortBy('signed_at')->map(function (DigitalSignature $sig) use ($cycle, $currentHash, $resolver, $students, $labels) {
            $slot = $sig->metadata['slot'] ?? null;
            $student = $students->get((int) $sig->signer_id);
            $membership = $cycle && in_array($slot, \App\Services\ALP\AlpOfficerResolver::SLOTS, true) ? $resolver->officerFor($cycle, $slot)?->membership : null;
            $isCurrent = $membership && $membership->status === 'active' && (int) $membership->student_id === (int) $sig->signer_id;
            $unchanged = hash_equals($currentHash, (string) $sig->document_hash);
            $sealOk = $this->svc->verify($sig->verification_token) !== null;
            $note = match (true) {
                ! $isCurrent => 'No longer the '.($labels[$slot] ?? 'ALP officer'),
                ! $unchanged => 'Content changed since signing',
                default => null,
            };

            return [
                'stage'              => $labels[$slot] ?? 'ALP Officer',
                'signer'             => \App\Services\ALP\AlpNameFormatter::format($student?->full_name) ?? '—',
                'position'           => trim(($sig->metadata['position'] ?? 'ALP officer').($note ? ' · '.$note : '')),
                'badge_id'           => null,
                'signed_at'          => DigitalSignatureService::formatSignedAt($sig->signed_at),
                'valid'              => $sealOk && $note === null,
                'signature_uri'      => null,
                'verification_token' => $sig->verification_token,
                'metadata'           => [],
            ];
        })->values();
    }

    /**
     * ALP Official Class List (DSA-29): one entry per member who e-signed. Student-signed rows are NEVER resolved
     * through ->signer (that is the employee relation and student ids overlap user ids); only the printed name,
     * date and validity are shown — no grade/section, photo or signature image.
     */
    private function showClassList(int $cycleId)
    {
        $cycle = AlpProgramCycle::with(['program', 'schoolYear'])->findOrFail($cycleId);
        $membershipIds = \App\Models\ALP\AlpMembership::where('alp_program_cycle_id', $cycle->id)->pluck('id');
        $signatures = DigitalSignature::signedByStudents()
            ->where('signable_type', \App\Models\ALP\AlpMembership::class)
            ->whereIn('signable_id', $membershipIds)
            ->where('metadata->stage', \App\Services\StudentSignature\ClassListSigningService::STAGE)
            ->orderBy('signed_at')->get()
            ->sortByDesc('id')->unique('signable_id')->sortBy('signed_at')->values(); // latest per member
        $members = \App\Models\ALP\AlpMembership::with('student')->whereIn('id', $signatures->pluck('signable_id'))->get()->keyBy('id');

        $entries = $signatures->map(function (DigitalSignature $sig) use ($members) {
            return [
                'stage'              => 'Class List Member',
                'signer'             => \App\Services\ALP\AlpNameFormatter::format($members->get((int) $sig->signable_id)?->student?->full_name) ?? '—',
                'position'           => 'ALP member',
                'badge_id'           => null,
                'signed_at'          => DigitalSignatureService::formatSignedAt($sig->signed_at),
                'valid'              => $this->svc->verify($sig->verification_token) !== null,
                'signature_uri'      => null,
                'verification_token' => $sig->verification_token,
                'metadata'           => [],
            ];
        });

        return view('documents.verify', [
            'documentLabel' => 'ALP Official Class List',
            'documentTitle' => 'Official Class List — '.($cycle->program?->name ?? 'ALP').' · S.Y. '.($cycle->schoolYear?->name ?? ''),
            'documentMeta'  => null,
            'entries'       => $entries,
            'pdfRef'        => PdfCheckController::refFor('alp-class-list', $cycleId),
        ]);
    }

    public const DOC_CONFIGS = [
        'facility'     => ['class' => FacilityRequest::class,    'signable_type' => FacilityRequest::class,    'label' => 'Facility Request',     'title_field' => 'purpose'],
        'vehicle'      => ['class' => VehicleRequest::class,     'signable_type' => VehicleRequest::class,     'label' => 'Vehicle Request',      'title_field' => 'purpose'],
        'work-request' => ['class' => WorkRequest::class,        'signable_type' => WorkRequest::class,        'label' => 'Work Request',         'title_field' => 'description'],
        'service'      => ['class' => ServiceRequest::class,     'signable_type' => ServiceRequest::class,     'label' => 'Service Request',      'title_field' => 'description'],
        'gatepass'     => ['class' => null,                      'signable_type' => 'App\Models\GatePass',     'label' => 'Gate Pass',            'title_field' => null],
        'leave'        => ['class' => LeaveApplication::class,   'signable_type' => LeaveApplication::class,   'label' => 'Leave Application',    'title_field' => null],
        'messengerial' => ['class' => MessengerialRequest::class, 'signable_type' => MessengerialRequest::class,'label' => 'Messengerial Request', 'title_field' => 'purpose'],
        'alp-cycle'    => ['class' => AlpProgramCycle::class,     'signable_type' => AlpProgramCycle::class,    'label' => 'ALP Accreditation',    'title_field' => null],
        'alp-officer'  => ['class' => AlpOfficer::class,          'signable_type' => AlpOfficer::class,         'label' => 'ALP Officer Certification', 'title_field' => 'position'],
        'alp-document' => ['class' => AlpDocument::class,         'signable_type' => AlpDocument::class,        'label' => 'ALP Form',             'title_field' => 'document_type'],
        'alp-report'   => ['class' => AlpReport::class,           'signable_type' => AlpReport::class,          'label' => 'ALP Report',           'title_field' => 'report_type'],
        'alp-activity' => ['class' => AlpActivity::class,         'signable_type' => AlpActivity::class,        'label' => 'ALP Activity',         'title_field' => 'title'],
        'class-record-quarter' => ['class' => \App\Models\ClassRecord\ClassRecordQuarterApproval::class, 'signable_type' => \App\Models\ClassRecord\ClassRecordQuarterApproval::class, 'label' => 'Class Record Quarter', 'title_field' => null],
        'class-record' => ['class' => \App\Models\ClassRecord\ClassRecord::class, 'signable_type' => \App\Models\ClassRecord\ClassRecord::class, 'label' => 'Class Record', 'title_field' => 'subject_name'],
    ];
}
