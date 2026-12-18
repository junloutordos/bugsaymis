<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\Section;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Jobs\HomeroomAttendance\CloseAdmissionSlipItems;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipClosure;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\AdmissionSlipSigningService;
use App\Services\HomeroomAttendance\QuarterService;
use App\Services\HomeroomAttendance\RosterService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\Rule;

class AdmissionSlipController extends Controller
{
    /** Extension → Content-Type allowlist for supporting documents — no SVG/HTML, ever. */
    private const DOCUMENT_TYPES = AdmissionSlipDocumentStore::TYPES;

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipPdfService $pdf,
        private RosterService $roster,
        private AdmissionSlipRequestService $requestService,
        private AdmissionSlipSigningService $signing,
        private QuarterService $quarters,
    ) {
    }

    // ── GET /homeroom-attendance/admission-slips ───────────────────────────────

    public function index(Request $request)
    {
        $sy = $this->roster->currentSchoolYear();
        $sections = $this->homeroomSections($sy->id);
        $sectionIds = $sections->pluck('id')->map(fn ($id) => (int) $id)->all();

        $requested = $request->query('section') ? (int) $request->query('section') : null;
        $sectionId = $requested && in_array($requested, $sectionIds, true) ? $requested : null;
        $inScope = fn (int $id) => $sectionId === null || $id === $sectionId;

        // Every pending item of every homeroom section, bucketed into quarters by date (the Quarter Calendar).
        $ranges = $this->quarters->ranges($sy->id);
        $pendingAll = $this->slips->pendingForSections($sectionIds)
            ->map(fn (array $item) => $item + ['quarter' => $this->quarters->bucket($ranges, $item['date'])]);

        // Lightweight issued/closed rows: enough to count and bucket; full rows are loaded for the active quarter only.
        $issuedLite = AdmissionSlip::whereIn('section_id', $sectionIds)->get(['id', 'section_id', 'infraction_date'])
            ->map(fn ($s) => ['id' => $s->id, 'section_id' => (int) $s->section_id, 'quarter' => $this->quarters->bucket($ranges, $s->infraction_date->toDateString())]);
        $closedLite = AdmissionSlipClosure::active()->whereIn('section_id', $sectionIds)->get(['id', 'section_id', 'infraction_date'])
            ->map(fn ($c) => ['id' => $c->id, 'section_id' => (int) $c->section_id, 'quarter' => $this->quarters->bucket($ranges, $c->infraction_date->toDateString())]);

        $dataBuckets = $pendingAll->pluck('quarter')->merge($issuedLite->pluck('quarter'))->merge($closedLite->pluck('quarter'))->unique()->values()->all();
        $quarter = $this->quarters->requested($request->query('quarter'), $ranges, $dataBuckets);
        $todayQuarter = $this->quarters->bucket($ranges, now()->toDateString());

        $countIn = fn (Collection $rows, int $q) => $rows->where('quarter', $q)->filter(fn ($r) => $inScope((int) $r['section_id']))->count();
        $tabs = collect($this->quarters->tabs($ranges, $dataBuckets))->map(fn (array $tab) => $tab + [
            'is_current' => $tab['quarter'] !== QuarterService::UNASSIGNED && $tab['quarter'] === $todayQuarter,
            'pending' => $countIn($pendingAll, $tab['quarter']),
            'issued' => $countIn($issuedLite, $tab['quarter']),
            'closed' => $countIn($closedLite, $tab['quarter']),
        ])->values();

        $pending = $pendingAll->where('quarter', $quarter)->filter(fn ($i) => $inScope((int) $i['section_id']))->values();
        $issuedIds = $issuedLite->where('quarter', $quarter)->filter(fn ($r) => $inScope($r['section_id']))->pluck('id');
        $closedIds = $closedLite->where('quarter', $quarter)->filter(fn ($r) => $inScope($r['section_id']))->pluck('id');

        $issued = AdmissionSlip::whereIn('id', $issuedIds)->with(['student', 'correctedBy:id,name'])->latest('issued_at')->get();
        $closed = AdmissionSlipClosure::whereIn('id', $closedIds)->with(['student', 'closedBy:id,name'])->latest('closed_at')->get();

        // Per-section pending count for the active quarter (the section chips).
        $pendingBySection = $pendingAll->where('quarter', $quarter)->countBy('section_id');

        // Registrar signature state per issued slip: 'signed' | 'awaiting' | 'legacy' (issued before digital signing — no signers on file).
        $me = Auth::user();
        $registrarSigned = DigitalSignature::where('signable_type', AdmissionSlip::class)
            ->whereIn('signable_id', $issued->pluck('id'))
            ->get(['signable_id', 'signer_id'])
            ->groupBy('signable_id')
            ->map(fn ($rows) => $rows->pluck('signer_id')->all());
        $registrarOf = fn (AdmissionSlip $s) => collect($s->signers ?? [])->first(fn ($e) => in_array('registrar', $e['roles'] ?? [], true))['user_id'] ?? null;
        $registrarHeadId = $this->signing->officeHeadId('registrar');
        $registrarHead = $registrarHeadId ? User::find($registrarHeadId, ['id', 'name']) : null;

        $sectionLabels = $sections->mapWithKeys(fn ($s) => [(int) $s->id => "{$s->levelid} - {$s->sectionname}"]);

        $requests = AdmissionSlipRequest::pending()
            ->whereIn('section_id', $sectionId ? [$sectionId] : $sectionIds)
            ->with('student')->oldest()->get()
            ->map(fn (AdmissionSlipRequest $r) => [
                'id' => $r->id,
                'section_label' => $sectionLabels->get((int) $r->section_id),
                'student_name' => $r->student ? trim("{$r->student->lastname}, {$r->student->firstname}") : 'Unknown Student',
                'reason' => $r->reason,
                'attachment_type' => $r->attachment_type,
                'attachment_type_label' => AdmissionSlip::ATTACHMENT_TYPE_LABELS[$r->attachment_type] ?? null,
                'document_url' => $r->supporting_document_path ? route('homeroom-attendance.admission-slip-requests.document', $r) : null,
                'created_at' => $r->created_at?->toDateString(),
                'items' => collect($r->items)->map(fn ($i) => [
                    'date' => $i['date'],
                    'label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                ])->values(),
                'runs' => $this->requestService->reviewRuns($r, AdmissionSlip::INFRACTION_TYPE_LABELS),
            ])->values();

        return Inertia::render('HomeroomAttendance/AdmissionSlips/Index', [
            'sections'  => $sections->map(fn ($s) => [
                'id' => (int) $s->id,
                'levelid' => (int) $s->levelid,
                'sectionname' => $s->sectionname,
                'pending' => (int) $pendingBySection->get((int) $s->id, 0),
            ])->values(),
            'quarters'  => $tabs,
            'quarter'   => $quarter,
            'requests'  => $requests,
            'sectionId' => $sectionId,
            'pending'   => $pending->map(fn ($item) => [
                ...$item,
                'section_label' => $sectionLabels->get((int) $item['section_id']),
                'infraction_type_label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$item['infraction_type']] ?? ucfirst($item['infraction_type']),
                'offense_unit_label' => AdmissionSlip::OFFENSE_UNIT_LABELS[$item['infraction_type']] ?? '',
            ])->values(),
            'issued'    => $issued->map(fn (AdmissionSlip $slip) => [
                'id'                     => $slip->id,
                'section_id'             => (int) $slip->section_id,
                'section_label'          => $sectionLabels->get((int) $slip->section_id),
                'student_name'           => trim("{$slip->student->lastname}, {$slip->student->firstname} {$slip->student->middlename}"),
                'infraction_date'        => $slip->infraction_date->toDateString(),
                'infraction_type'        => $slip->infraction_type,
                'infraction_type_label'  => $slip->infraction_type_label,
                'excused_status'         => $slip->excused_status,
                'unexcused_reason_label' => $slip->unexcused_reason_label,
                'attachment_type_label'  => $slip->attachment_type_label,
                'issued_at'              => $slip->issued_at?->toIso8601String(),
                'registrar_signature'    => match (true) {
                    ! $slip->signer_ids => 'legacy',
                    $registrarOf($slip) && in_array($registrarOf($slip), $registrarSigned->get($slip->id, []), true) => 'signed',
                    default => 'awaiting',
                },
                'signer_count'           => count($slip->signer_ids ?? []),
                'signed_count'           => count(array_intersect($slip->signer_ids ?? [], $registrarSigned->get($slip->id, []))),
                'can_sign'               => $registrarOf($slip) === $me->id
                    && ! in_array($me->id, $registrarSigned->get($slip->id, []), true),
                // Everything the correction form pre-fills with.
                'unexcused_reason'       => $slip->unexcused_reason,
                'unexcused_reason_other' => $slip->unexcused_reason_other,
                'reason'                 => $slip->reason,
                'offense_count'          => $slip->offense_count,
                'offense_unit_label'     => $slip->offense_unit_label,
                'inclusive_start_date'   => ($slip->inclusive_start_date ?? $slip->infraction_date)->toDateString(),
                'inclusive_end_date'     => ($slip->inclusive_end_date ?? $slip->inclusive_start_date ?? $slip->infraction_date)->toDateString(),
                'attachment_type'        => $slip->attachment_type,
                'corrected_at'           => $slip->corrected_at?->toIso8601String(),
                'corrected_by'           => $slip->correctedBy?->name,
                'print_url'              => route('homeroom-attendance.admission-slips.print', $slip),
                'document_url'           => $slip->supporting_document_path
                    ? route('homeroom-attendance.admission-slips.document', $slip)
                    : null,
            ])->values(),
            'closed'    => $closed->map(fn (AdmissionSlipClosure $c) => [
                'id'                    => $c->id,
                'section_label'         => $sectionLabels->get((int) $c->section_id),
                'student_name'          => $c->student ? trim("{$c->student->lastname}, {$c->student->firstname} {$c->student->middlename}") : 'Unknown Student',
                'infraction_date'       => $c->infraction_date->toDateString(),
                'infraction_type_label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$c->infraction_type] ?? ucfirst($c->infraction_type),
                'excused_status'        => $c->excused_status,
                'reason_label'          => $c->reason_label,
                'remarks'               => $c->remarks,
                'closed_by'             => $c->closedBy?->name,
                'closed_at'             => $c->closed_at?->toIso8601String(),
            ])->values(),
            'closeReasons' => AdmissionSlipClosure::REASON_LABELS,
            // Who signs as Registrar, and whether the current user can do it at issue time.
            'registrarSigner' => [
                'name'              => $registrarHead?->name,
                'isMe'              => $registrarHeadId === $me->id,
                'hasPin'            => ! empty($me->signature_pin),
                'hasSignatureImage' => ! empty($me->electronic_signature),
            ],
        ]);
    }

    /** Active homeroom sections of the school year (Science Core / Elective synthetic sections excluded). */
    private function homeroomSections(int $schoolYearId)
    {
        return Section::where('school_year_id', $schoolYearId)
            ->where('is_active', true)
            ->where('sectionname', 'not like', 'SCI-%')
            ->where('sectionname', 'not like', 'ELEC-%')
            ->orderBy('levelid')->orderBy('sectionname')
            ->get(['id', 'sectionname', 'levelid']);
    }

    // ── POST /homeroom-attendance/admission-slips/close ────────────────────────

    /** Close the selected pending items without issuing slips (e.g. already issued manually on paper). */
    public function close(Request $request)
    {
        $data = $request->validate([
            'items'                    => ['required', 'array', 'min:1', 'max:200'],
            'items.*.student_id'       => ['required', 'integer'],
            'items.*.section_id'       => ['required', 'integer'],
            'items.*.infraction_date'  => ['required', 'date_format:Y-m-d'],
            'items.*.infraction_type'  => ['required', 'in:'.self::CLOSABLE_TYPES],
            'items.*.excused_status'   => ['nullable', 'in:excused,unexcused'],
            ...$this->closeRules(),
        ]);

        $result = $this->slips->closeMany(
            $data['items'],
            $this->closeDefaults($data),
            Auth::id(),
            (string) Str::uuid(),
        );

        if ($result['closed'] === 0) {
            return back()->with('error', 'Nothing was closed: the selected item(s) were already resolved. Refresh the page.');
        }

        $message = $result['closed'].' item(s) closed without a slip.';
        if ($result['skipped']) {
            $message .= ' '.$result['skipped'].' already resolved and skipped.';
        }

        return back()->with('success', $message);
    }

    // ── POST /homeroom-attendance/admission-slips/close-quarter ────────────────

    /** Close EVERY still-pending item of a quarter (one section, or the whole campus) in the background. */
    public function closeQuarter(Request $request)
    {
        $data = $request->validate([
            'quarter'    => ['required', 'integer', 'between:0,4'],
            'section_id' => ['nullable', 'integer'],
            ...$this->closeRules(),
        ]);

        $sy = $this->roster->currentSchoolYear();
        $sectionIds = $this->homeroomSections($sy->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (! empty($data['section_id'])) {
            abort_unless(in_array((int) $data['section_id'], $sectionIds, true), 422, 'Unknown section.');
            $sectionIds = [(int) $data['section_id']];
        }

        CloseAdmissionSlipItems::dispatch(
            $sectionIds,
            $sy->id,
            (int) $data['quarter'],
            $this->closeDefaults($data),
            Auth::id(),
            (string) Str::uuid(),
        );

        return back()->with('success', 'Closing the remaining items in the background. You will get a notification when it is done.');
    }

    // ── POST /homeroom-attendance/admission-slip-closures/{closure}/reopen ─────

    public function reopen(AdmissionSlipClosure $admissionSlipClosure)
    {
        $this->slips->reopen($admissionSlipClosure, Auth::id());

        return back()->with('success', 'Reopened. The item is back in the pending list.');
    }

    private const CLOSABLE_TYPES = 'absence,tardy,cut_class,cutting_suspected,subject_absence,subject_tardy,flag_ceremony_absence,flag_ceremony_tardy,flag_retreat_absence,flag_retreat_tardy,activity_absence';

    private function closeRules(): array
    {
        return [
            'excused_status' => ['required', 'in:excused,unexcused'],
            'reason_code'    => ['required', 'in:'.implode(',', array_keys(AdmissionSlipClosure::REASON_LABELS))],
            'reason_other'   => ['required_if:reason_code,others', 'nullable', 'string', 'max:255'],
            'remarks'        => ['nullable', 'string', 'max:255'],
        ];
    }

    private function closeDefaults(array $data): array
    {
        return [
            'excused_status' => $data['excused_status'],
            'reason_code'    => $data['reason_code'],
            'reason_other'   => $data['reason_other'] ?? null,
            'remarks'        => $data['remarks'] ?? null,
        ];
    }

    // ── POST /homeroom-attendance/admission-slips ──────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id'            => ['required', 'integer'],
            'section_id'            => ['required', 'integer'],
            'infraction_date'       => ['required', 'date'],
            'infraction_type'       => ['required', 'in:absence,tardy,cut_class,cutting_suspected,subject_absence,subject_tardy,flag_ceremony_absence,flag_ceremony_tardy,flag_retreat_absence,flag_retreat_tardy,activity_absence'],
            'excused_status'        => ['required', 'in:excused,unexcused'],
            'unexcused_reason'      => ['required_if:excused_status,unexcused', 'nullable', 'in:late_filing,no_attachment,personal_reason,others'],
            'unexcused_reason_other' => ['required_if:unexcused_reason,others', 'nullable', 'string', 'max:255'],
            'reason'                => ['nullable', 'string', 'max:255'],
            'offense_count'         => ['nullable', 'integer', 'min:1'],
            'inclusive_start_date'  => ['nullable', 'date'],
            'inclusive_end_date'    => ['nullable', 'date', 'after_or_equal:inclusive_start_date'],
            'attachment_type'       => ['nullable', Rule::in(AdmissionSlip::ATTACHMENT_TYPES)],
            'document_base64'       => ['nullable', 'string'],
            'sign_now'              => ['nullable', 'boolean'],
            'pin'                   => ['nullable', 'string', 'max:12'],
        ]);

        // Registrar signs the slip as it is issued; refuse a bad PIN before anything is stored or issued.
        $signNow = (bool) ($data['sign_now'] ?? false);
        $pin = $data['pin'] ?? null;
        unset($data['sign_now'], $data['pin']);
        if ($signNow) {
            $this->signing->assertCanSignAtIssue(Auth::user(), $pin);
        }

        if (! empty($data['document_base64'])) {
            $data['supporting_document_path'] = $this->storeDocument($data['document_base64'], $data['student_id']);
        }
        unset($data['document_base64']);

        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $slip = $this->slips->issue($data, Auth::id(), $term->id);

        if ($signNow) {
            $this->signing->signIssued(Auth::user(), [$slip], $pin);
        }

        return redirect()
            ->route('homeroom-attendance.admission-slips.index', ['section' => $data['section_id']])
            ->with('success', $signNow ? 'Class Admission Slip issued and signed.' : 'Class Admission Slip issued.')
            ->with('slip_id', $slip->id);
    }

    // ── PATCH /homeroom-attendance/admission-slips/{slip} ──────────────────────

    /**
     * Registrar correction of an issued slip. Student, section, date and type are not editable (void the slip to
     * redo those). A material change invalidates every signature and re-queues the signers; the Registrar head
     * can re-sign immediately with sign_now.
     */
    public function update(Request $request, AdmissionSlip $slip)
    {
        $data = $request->validate([
            'excused_status'         => ['required', 'in:excused,unexcused'],
            'unexcused_reason'       => ['required_if:excused_status,unexcused', 'nullable', 'in:late_filing,no_attachment,personal_reason,others'],
            'unexcused_reason_other' => ['required_if:unexcused_reason,others', 'nullable', 'string', 'max:255'],
            'reason'                 => ['nullable', 'string', 'max:255'],
            'offense_count'          => ['nullable', 'integer', 'min:1'],
            'inclusive_start_date'   => ['nullable', 'date'],
            'inclusive_end_date'     => ['nullable', 'date', 'after_or_equal:inclusive_start_date'],
            'attachment_type'        => ['nullable', Rule::in(AdmissionSlip::ATTACHMENT_TYPES)],
            'document_base64'        => ['nullable', 'string'],
            'remove_document'        => ['nullable', 'boolean'],
            'correction_reason'      => ['required', 'string', 'min:10', 'max:500'],
            'sign_now'               => ['nullable', 'boolean'],
            'pin'                    => ['nullable', 'string', 'max:12'],
        ]);

        $signNow = (bool) ($data['sign_now'] ?? false);
        $pin = $data['pin'] ?? null;
        if ($signNow) {
            $this->signing->assertCanSignAtIssue(Auth::user(), $pin);
        }

        $reason = $data['correction_reason'];
        $removeDocument = (bool) ($data['remove_document'] ?? false);
        $documentBase64 = $data['document_base64'] ?? null;
        unset($data['correction_reason'], $data['sign_now'], $data['pin'], $data['document_base64'], $data['remove_document']);

        if (! empty($documentBase64)) {
            $data['supporting_document_path'] = $this->storeDocument($documentBase64, (int) $slip->student_id);
        } elseif ($removeDocument) {
            $data['supporting_document_path'] = null;
        }

        $result = $this->slips->correct($slip, $data, Auth::id(), $reason);

        $signed = false;
        if ($signNow && $result['material']) {
            $signed = $this->signing->signIssued(Auth::user(), [$result['slip']->fresh()], $pin) !== [];
        }

        $message = 'Slip corrected.';
        if ($result['material']) {
            $message .= $signed
                ? ' Signatures were reset; you signed it again, the other signers were asked to sign.'
                : ' Signatures were reset and every signer was asked to sign again.';
        }

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'material' => $result['material'], 'signed' => $signed])
            : back()->with('success', $message);
    }

    // ── POST /homeroom-attendance/admission-slips/{slip}/void ──────────────────

    /** Void an issued slip: its attendance rows return to Pending so a correct slip can be issued. */
    public function void(Request $request, AdmissionSlip $slip)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        $this->slips->void($slip, Auth::id(), $data['reason']);

        $message = 'Slip voided. Its items are back in Pending.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    // ── GET /homeroom-attendance/admission-slips/{slip}/print ──────────────────

    public function print(AdmissionSlip $slip): StreamedResponse
    {
        $this->assertCanView($slip);

        return $this->pdf->render($slip);
    }

    // ── GET /homeroom-attendance/admission-slips/{slip}/document ────────────────

    /**
     * Streams the document attached to THIS slip only — the S3 key always
     * comes from the slip's own DB column, never from client input, so there
     * is no way to walk this endpoint into an arbitrary S3 path.
     *
     * Content-Type is looked up from our own extension allowlist, never from
     * S3/client-supplied metadata, and the response always forces a download
     * (Content-Disposition: attachment) — otherwise a browser could sniff an
     * uploaded file as HTML/SVG and execute it in this app's origin (stored XSS).
     */
    public function document(AdmissionSlip $slip): StreamedResponse
    {
        $this->assertCanView($slip);

        $s3Key = $slip->supporting_document_path;
        abort_unless($s3Key && Storage::disk('s3')->exists($s3Key), 404);

        $extension = strtolower(pathinfo($s3Key, PATHINFO_EXTENSION));
        $contentType = self::DOCUMENT_TYPES[$extension] ?? 'application/octet-stream';

        $stream = Storage::disk('s3')->readStream($s3Key);

        return new StreamedResponse(function () use ($stream) {
            fpassthru($stream);
        }, 200, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => 'attachment; filename="Admission-Slip-Document-'.$slip->id.'.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Print/document are viewable by whoever may issue slips (Registrar) or
     * has oversight (Administrator/CID Chief via homeroom-attendance.admin),
     * OR by a user named in THIS slip's own notified_user_ids — the
     * homeroom adviser and subject teacher(s) it concerns. That per-record
     * check can't be expressed as route middleware, hence it lives here;
     * see routes/homeroom-attendance.php for the corresponding route change.
     */
    private function assertCanView(AdmissionSlip $slip): void
    {
        $user = Auth::user();
        abort_unless(
            $user->hasAnyPermission(['homeroom-attendance.admission-slip.issue', 'homeroom-attendance.admin'])
                || in_array($user->id, $slip->notified_user_ids ?? [], true),
            403
        );
    }

    private function storeDocument(string $dataUri, int $studentId): string
    {
        return app(AdmissionSlipDocumentStore::class)->store($dataUri, $studentId);
    }
}
