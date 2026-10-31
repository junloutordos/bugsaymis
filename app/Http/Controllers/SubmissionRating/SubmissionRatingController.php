<?php

namespace App\Http\Controllers\SubmissionRating;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\Subject;
use App\Models\SubmissionRating\SubmissionRatingDocumentType;
use App\Models\SubmissionRating\SubmissionRatingEntry;
use App\Models\SubmissionRating\SubmissionRatingReport;
use App\Services\DigitalSignatureService;
use App\Services\SubmissionRating\SubmissionRatingPdfService;
use App\Services\SubmissionRating\SubmissionRatingReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * Submission Rating Report (SWR-2026-0009). One page serves three audiences:
 *   - unit members: log/upload their own documents and see their own ratings;
 *   - the unit head: log on behalf, rate Q/E/T, check completeness, sign and send;
 *   - ACIDAA / CID Chief / admins: browse every unit's sheets (they act from the Approvals Inbox).
 * Files travel as base64 data URIs in a JSON body (Cloudflare blocks multipart).
 */
class SubmissionRatingController extends Controller
{
    public function __construct(
        private readonly SubmissionRatingReportService $reports,
        private readonly SubmissionRatingPdfService $pdf,
        private readonly DigitalSignatureService $signatures,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $sy = $this->reports->currentSchoolYear();
        abort_unless($sy, 404, 'No current school year is set.');

        $types = SubmissionRatingDocumentType::active()->get();
        $quarter = (int) $request->query('quarter', 1);
        abort_unless(in_array($quarter, [1, 2, 3, 4], true), 422);
        $type = $types->firstWhere('id', (int) $request->query('type')) ?? $types->first();

        $headed = $this->reports->unitsHeadedBy($user);
        $isOverseer = $user->isSuperAdmin() || $user->hasRole('CID Chief') || $this->reports->holdsAcidaa($user, $sy->id);

        // Which unit's sheet is on screen: a head sees their own; overseers may pick any.
        $unit = null;
        if ($request->query('unit')) {
            $picked = AcademicUnit::where('school_year_id', $sy->id)->where('is_active', true)->find((int) $request->query('unit'));
            if ($picked && ($isOverseer || $headed->contains('id', $picked->id))) {
                $unit = $picked;
            }
        }
        $unit ??= $headed->first();
        $memberUnit = $headed->isEmpty() ? $this->reports->unitFor($user) : null;

        $report = ($unit && $type) ? $this->reports->find($sy->id, $unit->id, $type->id, $quarter) : null;
        $canRate = $unit && ($user->isSuperAdmin() || $this->reports->isHead($user, $unit));

        $props = [
            'schoolYear' => $sy->name,
            'quarter' => $quarter,
            'types' => $types->map->only('id', 'code', 'name', 'requires_subject', 'rubric_quality', 'rubric_efficiency', 'rubric_timeliness')->values(),
            'typeId' => $type?->id,
            'isHead' => $headed->isNotEmpty(),
            'isOverseer' => $isOverseer,
            'canAdmin' => $user->hasPermission('submission-rating.admin'),
            'hasPin' => ! empty($user->signature_pin),
            'signatureUri' => $this->signatures->getSignatureDataUri($user),
            'unit' => $unit ? ['id' => $unit->id, 'name' => $unit->name, 'code' => $unit->code] : null,
            'units' => ($isOverseer
                ? AcademicUnit::where('school_year_id', $sy->id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
                : $headed)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'memberUnit' => $memberUnit ? ['id' => $memberUnit->id, 'name' => $memberUnit->name] : null,
            'maxFileMb' => SubmissionRatingReportService::MAX_FILE_BYTES / 1024 / 1024,
        ];

        // ── The sheet (unit head / overseers) ────────────────────────────────
        $props['sheet'] = null;
        if ($unit && $type && ($canRate || $isOverseer)) {
            $entries = $report
                ? $report->entries()->with(['user:id,name,position', 'subject:id,code,name', 'tags'])->orderBy('submitted_at')->get()
                : collect();
            $completeness = $this->reports->completenessFor($unit, $entries);

            $props['sheet'] = [
                'report_id' => $report?->id,
                'status' => $report?->status ?? SubmissionRatingReport::STATUS_DRAFT,
                'status_label' => SubmissionRatingReportService::statusLabel($report?->status),
                'cycle' => $report?->cycle ?? 1,
                'can_rate' => $canRate && (! $report || $report->isEditable()),
                'can_log' => $canRate && (! $report || $report->isEditable()),
                'can_submit' => $canRate && (! $report || $report->isEditable()),
                'returned' => $report && $report->returned_reason && $report->status === SubmissionRatingReport::STATUS_DRAFT ? [
                    'by' => $report->returnedBy?->name, 'at' => $report->returned_at?->toISOString(), 'reason' => $report->returned_reason,
                ] : null,
                'completeness' => $completeness,
                'entries' => $entries->map(fn (SubmissionRatingEntry $e) => $this->entryRow($e))->values(),
                'members' => $this->reports->membersOf($unit)->map(fn ($m) => ['id' => $m->id, 'name' => $this->reports->displayName($m)])->values(),
                'subjects' => $this->subjectsFor($unit, $sy->id),
                'pdf_url' => $report ? route('submission-rating.pdf', $report) : null,
                'bundle_url' => route('submission-rating.bundle', ['unit' => $unit->id, 'quarter' => $quarter]),
                'signatures' => $report ? array_map(fn ($s) => ['name' => $s['name'], 'at' => $s['signed_at']], $this->reports->signaturesFor($report)) : [],
            ];
        }

        // ── Own submissions (every employee in a unit) ───────────────────────
        $props['mine'] = SubmissionRatingEntry::with(['report.documentType', 'subject:id,code,name', 'tags'])
            ->where('user_id', $user->id)
            ->whereHas('report', fn ($q) => $q->where('school_year_id', $sy->id)->where('quarter', $quarter))
            ->orderByDesc('submitted_at')
            ->get()
            ->map(fn (SubmissionRatingEntry $e) => $this->entryRow($e, true))
            ->values();
        $props['memberSubjects'] = $memberUnit ? $this->subjectsFor($memberUnit, $sy->id) : [];
        $props['targets'] = $this->reports->taggableTargets($user);

        // ── Overseer overview: every unit's status for this quarter ──────────
        $props['overview'] = [];
        if ($isOverseer && $type) {
            $byUnit = SubmissionRatingReport::where('school_year_id', $sy->id)->where('quarter', $quarter)->where('document_type_id', $type->id)->get()->keyBy('academic_unit_id');
            $props['overview'] = AcademicUnit::with('head:id,name')->where('school_year_id', $sy->id)->where('is_active', true)
                ->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn ($u) => [
                    'unit_id' => $u->id,
                    'unit' => $u->name,
                    'head' => $u->head?->name,
                    'status' => SubmissionRatingReportService::statusLabel($byUnit[$u->id]->status ?? null),
                    'report_id' => $byUnit[$u->id]->id ?? null,
                ])->values();
        }

        return Inertia::render('SubmissionRating/Index', $props);
    }

    /** Log a submission: a member for themselves, or the unit head for a member. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'document_type_id' => 'required|integer|exists:submission_rating_document_types,id',
            'quarter' => 'required|integer|between:1,4',
            'user_id' => 'nullable|integer|exists:users,id',
            'subject_id' => 'nullable|integer|exists:subjects,id',
            'subject_label' => 'nullable|string|max:120',
            'submitted_at' => 'nullable|date',
            'document_name' => 'nullable|string|max:200',
            'document_link' => 'nullable|url|max:500',
            'document_base64' => 'nullable|string',
        ]);
        $data['user_id'] = $data['user_id'] ?? $request->user()->id;

        $this->reports->logEntry($request->user(), $data);

        return back()->with('success', 'Submission recorded.');
    }

    public function rate(Request $request, SubmissionRatingEntry $entry)
    {
        $data = $request->validate([
            'quality' => 'nullable|integer|between:1,5',
            'efficiency' => 'nullable|integer|between:1,5',
            'timeliness' => 'nullable|integer|between:1,5',
            'remarks' => 'nullable|string|max:500',
            'submitted_at' => 'nullable|date',
            'subject_label' => 'nullable|string|max:120',
        ]);

        $this->reports->rate($request->user(), $entry, $data);

        return back()->with('success', 'Rating saved.');
    }

    public function destroy(Request $request, SubmissionRatingEntry $entry)
    {
        $this->reports->deleteEntry($request->user(), $entry);

        return back()->with('success', 'Submission removed.');
    }

    /** Stream the attached file, or send the user to the pasted link. */
    public function document(Request $request, SubmissionRatingEntry $entry)
    {
        abort_unless($this->reports->canOpenDocument($request->user(), $entry), 403);

        if ($entry->document_s3_key) {
            abort_unless(Storage::disk('s3')->exists($entry->document_s3_key), 404);
            $bytes = Storage::disk('s3')->get($entry->document_s3_key);
            $ext = strtolower(pathinfo($entry->document_s3_key, PATHINFO_EXTENSION));
            $mime = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'txt' => 'text/plain', 'csv' => 'text/csv'][$ext] ?? 'application/octet-stream';

            return response($bytes, 200, [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="'.addslashes($entry->document_name ?: 'document.'.$ext).'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort_unless($entry->document_link, 404);

        return redirect()->away($entry->document_link);
    }

    /** Replace the IPCR V2 targets this submission is evidence for. */
    public function tags(Request $request, SubmissionRatingEntry $entry)
    {
        $data = $request->validate([
            'items' => 'array|max:20',
            'items.*.type' => 'required|in:core,support',
            'items.*.id' => 'required|integer',
        ]);

        $this->reports->syncTags($request->user(), $entry, $data['items'] ?? []);

        return back()->with('success', 'IPCR tags saved.');
    }

    /** Create the sheet if needed, then sign and send it up. */
    public function submit(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|integer',
            'document_type_id' => 'required|integer|exists:submission_rating_document_types,id',
            'quarter' => 'required|integer|between:1,4',
            'acknowledge_missing' => 'nullable|boolean',
            'pin' => 'nullable|string|max:20',
        ]);
        $sy = $this->reports->currentSchoolYear();
        abort_unless($sy, 404);
        $unit = AcademicUnit::where('school_year_id', $sy->id)->findOrFail((int) $data['unit_id']);

        $report = $this->reports->ensure($sy->id, $unit->id, (int) $data['document_type_id'], (int) $data['quarter']);
        $this->reports->submit($report, $request->user(), $data['pin'] ?? null, (bool) ($data['acknowledge_missing'] ?? false));

        $to = $report->status === SubmissionRatingReport::STATUS_AWAITING_ACIDAA ? 'the ACIDAA' : 'the CID Chief';

        return back()->with('success', "Report signed and sent to {$to}.");
    }

    public function pdf(Request $request, SubmissionRatingReport $report)
    {
        abort_unless($this->reports->canViewReport($request->user(), $report), 403);

        $report->loadMissing(['academicUnit', 'documentType', 'preparedBy', 'acidaaBy', 'cidBy']);

        return $this->pdf->stream(collect([$report]), 'Submission_Rating_'.($report->documentType?->code ?? 'Report')."_{$report->academicUnit?->code}_Q{$report->quarter}");
    }

    /** All of a unit's sheets for a quarter in one PDF. */
    public function bundle(Request $request)
    {
        $sy = $this->reports->currentSchoolYear();
        abort_unless($sy, 404);
        $data = $request->validate(['unit' => 'required|integer', 'quarter' => 'required|integer|between:1,4']);
        $unit = AcademicUnit::where('school_year_id', $sy->id)->findOrFail((int) $data['unit']);

        $reports = SubmissionRatingReport::with(['academicUnit', 'documentType', 'preparedBy', 'acidaaBy', 'cidBy'])
            ->where('school_year_id', $sy->id)->where('academic_unit_id', $unit->id)->where('quarter', (int) $data['quarter'])
            ->get()
            ->filter(fn ($r) => $this->reports->canViewReport($request->user(), $r))
            ->sortBy(fn ($r) => $r->documentType?->sort_order)
            ->values();
        abort_if($reports->isEmpty(), 404, 'No sheets to print for this quarter yet.');

        return $this->pdf->stream($reports, "Submission_Rating_{$unit->code}_Q{$data['quarter']}");
    }

    // ── Document types and rubric text ───────────────────────────────────────

    public function types(Request $request)
    {
        abort_unless($request->user()->hasPermission('submission-rating.admin'), 403);

        return Inertia::render('SubmissionRating/DocumentTypes', [
            'types' => SubmissionRatingDocumentType::orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function storeType(Request $request)
    {
        abort_unless($request->user()->hasPermission('submission-rating.admin'), 403);
        $data = $this->validateType($request);
        $data['code'] = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $request->validate(['code' => 'required|string|max:40|unique:submission_rating_document_types,code'])['code']));
        SubmissionRatingDocumentType::create($data);

        return back()->with('success', 'Document type added.');
    }

    public function updateType(Request $request, SubmissionRatingDocumentType $type)
    {
        abort_unless($request->user()->hasPermission('submission-rating.admin'), 403);
        $type->update($this->validateType($request));

        return back()->with('success', 'Document type saved.');
    }

    private function validateType(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:160',
            'requires_subject' => 'boolean',
            'rubric_quality' => 'nullable|string|max:4000',
            'rubric_efficiency' => 'nullable|string|max:4000',
            'rubric_timeliness' => 'nullable|string|max:4000',
            'sort_order' => 'nullable|integer|min:0|max:999',
            'is_active' => 'boolean',
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function subjectsFor(AcademicUnit $unit, int $schoolYearId): array
    {
        return Subject::where('academic_unit_id', $unit->id)->where('school_year_id', $schoolYearId)
            ->orderBy('code')->get(['id', 'code', 'name'])
            ->map(fn ($s) => ['id' => $s->id, 'label' => trim($s->code.' '.$s->name)])->values()->all();
    }

    private function entryRow(SubmissionRatingEntry $e, bool $withReport = false): array
    {
        $when = $e->submittedLabel();

        return [
            'id' => $e->id,
            'user_id' => $e->user_id,
            'name' => $e->user ? $this->reports->displayName($e->user) : null,
            'position' => $e->position_snapshot,
            'subject' => $e->subject_label ?: ($e->subject?->code ?? null),
            'submitted_at' => $e->submitted_at?->timezone('Asia/Manila')->format('Y-m-d\TH:i'),
            'date' => $when['date'],
            'time' => $when['time'],
            'via' => $e->submitted_via,
            'document_name' => $e->document_name,
            'has_file' => (bool) $e->document_s3_key,
            'document_link' => $e->document_link,
            'document_url' => ($e->document_s3_key || $e->document_link) ? route('submission-rating.document', $e) : null,
            'quality' => $e->quality,
            'efficiency' => $e->efficiency,
            'timeliness' => $e->timeliness,
            'remarks' => $e->remarks,
            'tags' => $e->tags->map(fn ($t) => ['type' => $t->item_type, 'id' => $t->item_id])->values(),
            'report' => $withReport ? [
                'document' => $e->report?->documentType?->name,
                'status_label' => SubmissionRatingReportService::statusLabel($e->report?->status),
                'editable' => $e->report?->isEditable() ?? false,
            ] : null,
        ];
    }
}
