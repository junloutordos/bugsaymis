<?php

namespace App\Services\SubmissionRating;

use App\Models\DigitalSignature;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\SubmissionRating\SubmissionRatingDocumentType;
use App\Models\SubmissionRating\SubmissionRatingEntry;
use App\Models\SubmissionRating\SubmissionRatingIpcrTag;
use App\Models\SubmissionRating\SubmissionRatingReport;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordSignoffService;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Submission Rating Report (SWR-2026-0009).
 *
 *   Unit members submit documents (or the unit head logs them) → the unit head rates each one
 *   Quality / Efficiency / Timeliness (1-5) → the unit head signs the report → ACIDAA → CID Chief.
 *
 * One report = one sheet: academic unit + school year + quarter + document type. The numbers are
 * frozen into `snapshot` when the unit head signs, so the approvers acknowledge exactly what the
 * head signed. Stage authority is by identity (academic_units.head_user_id, ACIDAA designation,
 * CID Chief role) like IlaComplianceSummaryService; the PIN is verified before any state change and
 * state moves by an atomic compare-and-set. Ratings are evidence only: nothing here writes to IPCR.
 */
class SubmissionRatingReportService
{
    public const ACIDAA = 'acidaa';
    public const CID = 'cid';

    /** Max decoded upload size (bytes) and accepted extensions. */
    public const MAX_FILE_BYTES = 8 * 1024 * 1024;
    public const FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'jpg', 'jpeg', 'png', 'zip'];

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $signoff,
        private readonly IPCRWorkflowService $chain,
        private readonly PersonNameFormatter $names,
    ) {}

    // ── Who is who ────────────────────────────────────────────────────────────

    public function currentSchoolYear(): ?SchoolYear
    {
        return SchoolYear::where('is_current', true)->first();
    }

    /** Active current-school-year units this user heads. */
    public function unitsHeadedBy(User $user): Collection
    {
        return AcademicUnit::where('head_user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))
            ->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    /**
     * The current-school-year unit a member belongs to: explicit users.academic_unit_id (matched by
     * code when it points at a previous year's unit), else the unit of their resolved Academic Unit
     * Head (same resolver IPCR uses).
     */
    public function unitFor(User $member): ?AcademicUnit
    {
        $sy = $this->currentSchoolYear();
        if (! $sy) {
            return null;
        }
        $units = AcademicUnit::where('school_year_id', $sy->id)->where('is_active', true)->get();

        if ($member->academic_unit_id) {
            $explicit = AcademicUnit::find($member->academic_unit_id);
            if ($explicit) {
                $match = $units->firstWhere('id', $explicit->id) ?? $units->firstWhere('code', $explicit->code);
                if ($match) {
                    return $match;
                }
            }
        }

        $head = $this->chain->academicUnitHeadFor($member);

        return $head ? $units->firstWhere('head_user_id', $head->id) : null;
    }

    /** Active members of a unit, the head excluded (the head reports upward, not on themselves). */
    public function membersOf(AcademicUnit $unit): Collection
    {
        $unitIds = AcademicUnit::where('code', $unit->code)->pluck('id')->push($unit->id)->unique();

        return User::whereIn('academic_unit_id', $unitIds)
            ->where('status', '<>', 'inactive')
            ->where('id', '<>', $unit->head_user_id)
            ->orderBy('name')
            ->get();
    }

    public function isHead(User $user, AcademicUnit $unit): bool
    {
        return (int) $unit->head_user_id === (int) $user->id;
    }

    public function holdsAcidaa(User $user, ?int $schoolYearId = null): bool
    {
        $schoolYearId ??= $this->currentSchoolYear()?->id;
        if (! $schoolYearId) {
            return false;
        }
        $designationIds = Designation::whereIn('code', ['ACIDAA', 'SUP-ACIDAA'])
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('user_id', $user->id)
            ->where('school_year_id', $schoolYearId)
            ->exists();
    }

    public function acidaaFor(int $schoolYearId): ?User
    {
        return $this->signoff->acidaaForSchoolYear($schoolYearId);
    }

    public function cidChiefFor(int $schoolYearId): ?User
    {
        return $this->signoff->cidChiefForSchoolYear($schoolYearId)
            ?? User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))->where('status', '<>', 'inactive')->first();
    }

    public function canRate(User $user, SubmissionRatingReport $report): bool
    {
        $report->loadMissing('academicUnit');

        return $user->isSuperAdmin() || ($report->academicUnit && $this->isHead($user, $report->academicUnit));
    }

    /** The whole sheet (every member): the unit head, the two signers, and Administrators. */
    public function canViewReport(User $user, SubmissionRatingReport $report): bool
    {
        return $this->canRate($user, $report)
            || $this->holdsAcidaa($user, $report->school_year_id)
            || $user->hasRole('CID Chief')
            || $user->isSuperAdmin();
    }

    /** The stage $user may act on for this report right now, or null. */
    public function actingStage(SubmissionRatingReport $r, User $user): ?string
    {
        $stage = match ($r->status) {
            SubmissionRatingReport::STATUS_AWAITING_ACIDAA => self::ACIDAA,
            SubmissionRatingReport::STATUS_AWAITING_CID => self::CID,
            default => null,
        };
        if ($stage === null) {
            return null;
        }
        if ($user->isSuperAdmin()) {
            return $stage;
        }
        // never two signatures from one person in one cycle
        if (in_array((int) $user->id, array_filter([(int) $r->prepared_by_id, (int) $r->acidaa_by_id]), true)) {
            return null;
        }

        return match ($stage) {
            self::ACIDAA => $this->holdsAcidaa($user, $r->school_year_id) ? $stage : null,
            self::CID => $user->hasRole('CID Chief') ? $stage : null,
        };
    }

    // ── Reports and entries ───────────────────────────────────────────────────

    public function find(int $schoolYearId, int $unitId, int $documentTypeId, int $quarter): ?SubmissionRatingReport
    {
        return SubmissionRatingReport::where([
            'school_year_id' => $schoolYearId, 'academic_unit_id' => $unitId,
            'document_type_id' => $documentTypeId, 'quarter' => $quarter,
        ])->first();
    }

    public function ensure(int $schoolYearId, int $unitId, int $documentTypeId, int $quarter): SubmissionRatingReport
    {
        $keys = [
            'school_year_id' => $schoolYearId, 'academic_unit_id' => $unitId,
            'document_type_id' => $documentTypeId, 'quarter' => $quarter,
        ];
        try {
            return SubmissionRatingReport::firstOrCreate($keys, ['status' => SubmissionRatingReport::STATUS_DRAFT, 'cycle' => 1]);
        } catch (UniqueConstraintViolationException) {
            return SubmissionRatingReport::where($keys)->firstOrFail();
        }
    }

    /**
     * Record a submission. A member logs their own (timestamp = now, cannot be backdated); the unit
     * head logs on behalf of a member and may give the real received date/time.
     *
     * @param array{document_type_id:int,quarter:int,user_id:int,subject_id?:?int,subject_label?:?string,submitted_at?:?string,document_name?:?string,document_link?:?string,document_base64?:?string} $data
     */
    public function logEntry(User $actor, array $data): SubmissionRatingEntry
    {
        $member = User::where('status', '<>', 'inactive')->findOrFail((int) $data['user_id']);
        $unit = $this->unitFor($member);
        abort_if(! $unit, 422, 'That person is not in an academic unit this school year.');

        $byHead = $this->isHead($actor, $unit) || $actor->isSuperAdmin();
        abort_unless($byHead || (int) $actor->id === (int) $member->id, 403, 'You can only log your own submissions.');
        abort_if((int) $unit->head_user_id === (int) $member->id, 422, 'Unit heads do not submit to their own report.');

        $type = SubmissionRatingDocumentType::active()->findOrFail((int) $data['document_type_id']);
        $report = $this->ensure($unit->school_year_id, $unit->id, $type->id, (int) $data['quarter']);
        abort_unless($report->isEditable(), 409, 'This report is already signed and with the approvers. Ask the unit head to have it returned first.');

        $subjectId = ! empty($data['subject_id']) ? (int) $data['subject_id'] : null;
        $subjectLabel = trim((string) ($data['subject_label'] ?? '')) ?: null;
        if ($type->requires_subject && ! $subjectId && ! $subjectLabel) {
            abort(422, 'This document type needs a subject.');
        }

        $link = trim((string) ($data['document_link'] ?? '')) ?: null;
        $hasFile = ! empty($data['document_base64']);
        abort_if(! $link && ! $hasFile, 422, 'Attach the file or paste a link to the document.');

        $submittedAt = $byHead && ! empty($data['submitted_at'])
            ? Carbon::parse($data['submitted_at'], 'Asia/Manila')->timezone(config('app.timezone'))
            : now();
        abort_if($submittedAt->isFuture() && $submittedAt->diffInMinutes(now()) > 5, 422, 'The submission date cannot be in the future.');

        return DB::transaction(function () use ($report, $member, $actor, $subjectId, $subjectLabel, $submittedAt, $data, $link, $hasFile, $byHead) {
            $entry = SubmissionRatingEntry::create([
                'report_id' => $report->id,
                'user_id' => $member->id,
                'subject_id' => $subjectId,
                'subject_label' => $subjectLabel,
                'position_snapshot' => $member->position,
                'submitted_at' => $submittedAt,
                'submitted_via' => ((int) $actor->id === (int) $member->id) ? 'member' : 'head',
                'logged_by_id' => $actor->id,
                'document_name' => trim((string) ($data['document_name'] ?? '')) ?: null,
                'document_link' => $link,
            ]);

            if ($hasFile) {
                $stored = $this->storeFile($entry, (string) $data['document_base64'], (string) ($data['document_name'] ?? 'document'));
                $entry->update($stored);
            }

            if ($byHead && (int) $actor->id !== (int) $member->id) {
                $this->notifyUser($member, $this->label($report), 'Your submission was recorded by your unit head', $this->memberUrl($report));
            } elseif ($unitHead = User::find($this->unitHeadId($report))) {
                $this->notifyUser($unitHead, $this->label($report), $member->name.' submitted a document for rating', route('submission-rating.index', ['quarter' => $report->quarter, 'type' => $report->document_type_id]));
            }

            return $entry;
        });
    }

    public function rate(User $actor, SubmissionRatingEntry $entry, array $data): SubmissionRatingEntry
    {
        $report = $entry->report;
        abort_unless($this->canRate($actor, $report), 403, 'Only the unit head can rate submissions.');
        abort_unless($report->isEditable(), 409, 'This report is already signed. Return it first to change ratings.');

        $entry->fill([
            'quality' => $this->score($data['quality'] ?? null),
            'efficiency' => $this->score($data['efficiency'] ?? null),
            'timeliness' => $this->score($data['timeliness'] ?? null),
            'remarks' => trim((string) ($data['remarks'] ?? '')) ?: null,
        ]);
        if (! empty($data['submitted_at'])) {
            $entry->submitted_at = Carbon::parse($data['submitted_at'], 'Asia/Manila')->timezone(config('app.timezone'));
        }
        if (array_key_exists('subject_label', $data)) {
            $entry->subject_label = trim((string) $data['subject_label']) ?: null;
        }
        $wasRated = $entry->getOriginal('rated_at') !== null;
        $entry->rated_by_id = $actor->id;
        $entry->rated_at = now();
        $entry->save();

        if ($entry->isRated() && ! $wasRated && (int) $entry->user_id !== (int) $actor->id) {
            $this->notifyUser(User::find($entry->user_id), $this->label($report), 'Your submission has been rated', $this->memberUrl($report));
        }

        return $entry;
    }

    public function deleteEntry(User $actor, SubmissionRatingEntry $entry): void
    {
        $report = $entry->report;
        abort_unless($report->isEditable(), 409, 'This report is already signed.');
        $own = (int) $entry->user_id === (int) $actor->id && ! $entry->isRated();
        abort_unless($own || $this->canRate($actor, $report), 403, 'You cannot remove this submission.');

        if ($entry->document_s3_key) {
            Storage::disk('s3')->delete($entry->document_s3_key);
        }
        $entry->delete();
    }

    /** May $user open the attached file? The member, their unit head, the signers, admins. */
    public function canOpenDocument(User $user, SubmissionRatingEntry $entry): bool
    {
        return (int) $entry->user_id === (int) $user->id || $this->canViewReport($user, $entry->report);
    }

    /**
     * Replace the IPCR V2 targets an entry is evidence for. Items must belong to an IPCR V2 record
     * of the member who made the submission. The member and the unit head may tag.
     *
     * @param array<int, array{type:string,id:int}> $items
     */
    public function syncTags(User $actor, SubmissionRatingEntry $entry, array $items): void
    {
        $report = $entry->report;
        abort_unless((int) $entry->user_id === (int) $actor->id || $this->canRate($actor, $report), 403, 'You cannot tag this submission.');

        $rows = [];
        foreach ($items as $item) {
            $type = $item['type'] ?? '';
            $id = (int) ($item['id'] ?? 0);
            $model = match ($type) {
                SubmissionRatingIpcrTag::CORE => IpcrV2CoreItem::find($id),
                SubmissionRatingIpcrTag::SUPPORT => IpcrV2SupportItem::find($id),
                default => null,
            };
            abort_if(! $model, 422, 'That IPCR item does not exist.');
            $ipcr = IpcrV2Record::find($model->ipcr_v2_id);
            abort_unless($ipcr && (int) $ipcr->user_id === (int) $entry->user_id, 422, 'You can only tag targets from the submitter\'s own IPCR.');
            abort_if($ipcr->isFinalized(), 422, 'That IPCR is already signed and final.');
            $rows[] = ['ipcr_v2_id' => $ipcr->id, 'item_type' => $type, 'item_id' => $id];
        }

        DB::transaction(function () use ($entry, $rows, $actor) {
            $entry->tags()->delete();
            foreach ($rows as $row) {
                $entry->tags()->create($row + ['tagged_by_id' => $actor->id]);
            }
        });
    }

    // ── Completeness and data ─────────────────────────────────────────────────

    /**
     * @return array{members:array,missing:array,unrated:int,entries:int,ready:bool}
     */
    public function completeness(SubmissionRatingReport $report): array
    {
        $report->loadMissing('academicUnit');

        return $this->completenessFor($report->academicUnit, $report->entries()->get());
    }

    /** Same check for a unit that has no report row yet (nothing is created just by looking). */
    public function completenessFor(AcademicUnit $unit, Collection $entries): array
    {
        $members = $this->membersOf($unit);

        $rows = $members->map(function (User $m) use ($entries) {
            $mine = $entries->where('user_id', $m->id);

            return [
                'user_id' => $m->id,
                'name' => $this->displayName($m),
                'entries' => $mine->count(),
                'rated' => $mine->filter->isRated()->count(),
            ];
        })->values();

        $missing = $rows->where('entries', 0)->pluck('name')->values()->all();
        $unrated = $entries->reject->isRated()->count();

        return [
            'members' => $rows->all(),
            'missing' => $missing,
            'unrated' => $unrated,
            'entries' => $entries->count(),
            'ready' => $entries->isNotEmpty() && $unrated === 0 && $missing === [],
        ];
    }

    /** The printable data: frozen numbers once signed, live numbers while still a draft. */
    public function dataFor(SubmissionRatingReport $report): array
    {
        return ($report->status !== SubmissionRatingReport::STATUS_DRAFT && $report->snapshot)
            ? $report->snapshot
            : $this->build($report);
    }

    public function build(SubmissionRatingReport $report): array
    {
        $report->loadMissing(['academicUnit', 'documentType', 'schoolYear']);
        $entries = $report->entries()->with(['user', 'subject'])->get()
            ->sortBy(fn ($e) => [mb_strtoupper($this->displayName($e->user)), $e->subject_label ?? $e->subject?->code ?? '', $e->submitted_at])
            ->values();

        $rows = [];
        foreach ($entries as $e) {
            $when = $e->submittedLabel();
            $rows[] = [
                'entry_id' => $e->id,
                'name' => mb_strtoupper($this->displayName($e->user)),
                'position' => $e->position_snapshot ?: $e->user?->position,
                'subject' => $e->subject_label ?: ($e->subject?->code ?? $e->subject?->name),
                'date' => $when['date'],
                'time' => $when['time'],
                'quality' => $e->quality,
                'efficiency' => $e->efficiency,
                'timeliness' => $e->timeliness,
                'remarks' => $e->remarks,
            ];
        }

        $completeness = $this->completeness($report);
        $rated = $entries->filter->isRated();

        return [
            'document_type' => $report->documentType?->name,
            'requires_subject' => (bool) $report->documentType?->requires_subject,
            'unit_name' => $report->academicUnit?->name,
            'unit_code' => $report->academicUnit?->code,
            'school_year' => $report->schoolYear?->name,
            'quarter' => $report->quarter,
            'rows' => $rows,
            'missing' => $completeness['missing'],
            'totals' => [
                'entries' => count($rows),
                'avg_quality' => $rated->isNotEmpty() ? round($rated->avg('quality'), 2) : null,
                'avg_efficiency' => $rated->isNotEmpty() ? round($rated->avg('efficiency'), 2) : null,
                'avg_timeliness' => $rated->isNotEmpty() ? round($rated->avg('timeliness'), 2) : null,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Workflow ──────────────────────────────────────────────────────────────

    /** The unit head signs the report and sends it up (ACIDAA first, CID Chief next). */
    public function submit(SubmissionRatingReport $report, User $user, ?string $pin, bool $acknowledgeMissing = false): SubmissionRatingReport
    {
        abort_unless($this->canRate($user, $report), 403, 'Only the unit head can sign and send this report.');
        abort_unless($report->isEditable(), 409, 'This report was already submitted. Refresh the page.');

        $c = $this->completeness($report);
        abort_if($c['entries'] === 0, 422, 'There are no submissions to report yet.');
        abort_if($c['unrated'] > 0, 422, "{$c['unrated']} submission(s) are still unrated. Rate them all first.");
        abort_if($c['missing'] !== [] && ! $acknowledgeMissing, 422, 'Some unit members have not submitted: '.implode('; ', $c['missing']).'. Confirm to send the report without them.');

        $this->signatures->assertSigningPin($user, $pin);

        $data = $this->build($report);
        $acting = $user->isSuperAdmin() && ! $this->canRateAsHead($user, $report);
        $acidaa = $this->acidaaFor($report->school_year_id);
        // No ACIDAA, or the ACIDAA is the unit head: nobody else to review first, so it goes to the CID Chief.
        $skipAcidaa = ! $acidaa || (int) $acidaa->id === (int) $user->id;

        $this->cas($report, SubmissionRatingReport::STATUS_DRAFT, [
            'status' => $skipAcidaa ? SubmissionRatingReport::STATUS_AWAITING_CID : SubmissionRatingReport::STATUS_AWAITING_ACIDAA,
            'snapshot' => json_encode($data),
            'missing_acknowledged' => $c['missing'] ? implode('; ', $c['missing']) : null,
            'prepared_by_id' => $user->id,
            'prepared_at' => now(),
            'acting_as' => $acting ? 'admin' : null,
        ]);
        $this->sign($report, $user, SubmissionRatingReport::STAGE_PREPARED, $acting ? ['acting_as' => 'admin'] : []);
        $this->notifyNext($report);

        return $report;
    }

    /** ACIDAA reviews, then the CID Chief acknowledges. */
    public function approve(SubmissionRatingReport $r, User $user, ?string $pin, bool $pinVerified = false, ?User $authority = null): SubmissionRatingReport
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $stage = $this->actingStage($r, $authority);
        abort_if($stage === null, 403, 'You cannot act on this report at its current stage.');
        if (! $pinVerified) {
            $this->signatures->assertSigningPin($user, $pin);
        }

        $designated = $stage === self::ACIDAA ? $this->holdsAcidaa($authority, $r->school_year_id) : $authority->hasRole('CID Chief');
        $acting = $user->isSuperAdmin() && ! $designated;
        [$set, $sigStage] = $stage === self::ACIDAA
            ? [['acidaa_by_id' => $user->id, 'acidaa_at' => now(), 'status' => SubmissionRatingReport::STATUS_AWAITING_CID], SubmissionRatingReport::STAGE_ACIDAA]
            : [['cid_by_id' => $user->id, 'cid_at' => now(), 'status' => SubmissionRatingReport::STATUS_ACKNOWLEDGED], SubmissionRatingReport::STAGE_CID];
        if ($acting) {
            $set['acting_as'] = 'admin';
        }

        $this->cas($r, $r->status, $set);
        $this->sign($r, $user, $sigStage, $acting ? ['acting_as' => 'admin'] : []);

        if ($r->status === SubmissionRatingReport::STATUS_ACKNOWLEDGED) {
            $this->notifyHeadAndMembers($r);
            \App\Services\Approvals\ApprovalDecisionNotifier::send(User::find($this->unitHeadId($r)), 'Submission Rating Report', $this->label($r), 'approved', url: route('submission-rating.index', ['quarter' => $r->quarter, 'type' => $r->document_type_id]));
        } else {
            $this->notifyNext($r);
        }

        return $r;
    }

    /** One PIN, many reports; a stale or unauthorized item is skipped and reported. */
    public function bulkApprove(array $ids, User $user, ?string $pin): array
    {
        $this->signatures->assertSigningPin($user, $pin);

        $approved = [];
        $skipped = [];
        foreach (SubmissionRatingReport::whereIn('id', $ids)->get() as $report) {
            try {
                $this->approve($report, $user, $pin, true);
                $approved[] = $report->id;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = ['id' => $report->id, 'reason' => $e->getMessage() ?: 'Could not be approved.'];
            }
        }

        return compact('approved', 'skipped');
    }

    /** ACIDAA / CID Chief send it back to the unit head, who may revise and resubmit in a new cycle. */
    public function returnReview(SubmissionRatingReport $r, User $user, string $reason, ?User $authority = null): SubmissionRatingReport
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $reason = trim($reason);
        abort_if($reason === '', 422, 'A reason is required to return this report.');
        abort_if($this->actingStage($r, $authority) === null, 403, 'You cannot return this report.');

        $this->cas($r, $r->status, [
            'status' => SubmissionRatingReport::STATUS_DRAFT,
            'cycle' => $r->cycle + 1,
            'snapshot' => null,
            'missing_acknowledged' => null,
            'prepared_by_id' => null, 'prepared_at' => null,
            'acidaa_by_id' => null, 'acidaa_at' => null,
            'cid_by_id' => null, 'cid_at' => null,
            'acting_as' => null,
            'returned_by_id' => $user->id, 'returned_at' => now(), 'returned_reason' => $reason,
        ]);

        if ($head = User::find($this->unitHeadId($r))) {
            $this->notifyUser($head, $this->label($r), 'Returned by '.$user->name, route('submission-rating.index', ['quarter' => $r->quarter, 'type' => $r->document_type_id]), $reason);
            \App\Services\Approvals\ApprovalDecisionNotifier::send($head, 'Submission Rating Report', $this->label($r), 'returned', remarks: $reason, url: route('submission-rating.index', ['quarter' => $r->quarter, 'type' => $r->document_type_id]));
        }

        return $r;
    }

    // ── IPCR evidence (read-only; never writes ratings) ───────────────────────

    /**
     * Rated submissions of the IPCR owner that count as evidence for this record: anything tagged to
     * one of its items, plus everything submitted inside its rating period. Only reports the unit head
     * has already signed are included, so unfinished drafts never leak into a performance review.
     */
    public function evidenceForIpcr(IpcrV2Record $ipcr): array
    {
        $ipcr->loadMissing('period');
        $period = $ipcr->period;

        $taggedIds = SubmissionRatingIpcrTag::where('ipcr_v2_id', $ipcr->id)->pluck('entry_id');

        $entries = SubmissionRatingEntry::with(['report.documentType', 'subject', 'tags'])
            ->where('user_id', $ipcr->user_id)
            ->whereNotNull('rated_at')
            ->whereHas('report', fn ($q) => $q->where('status', '<>', SubmissionRatingReport::STATUS_DRAFT))
            ->where(function ($q) use ($taggedIds, $period) {
                $q->whereIn('id', $taggedIds);
                if ($period?->start_date && $period?->end_date) {
                    $q->orWhereBetween('submitted_at', [$period->start_date->copy()->startOfDay(), $period->end_date->copy()->endOfDay()]);
                }
            })
            ->orderBy('submitted_at')
            ->get()
            ->filter->isRated();

        $core = $ipcr->coreItems()->get(['id', 'label', 'success_indicator'])->keyBy('id');
        $support = $ipcr->supportItems()->get(['id', 'label'])->keyBy('id');

        $rows = $entries->map(function (SubmissionRatingEntry $e) use ($ipcr, $core, $support) {
            $when = $e->submittedLabel();

            return [
                'id' => $e->id,
                'document' => $e->report->documentType?->name,
                'quarter' => $e->report->quarter,
                'subject' => $e->subject_label ?: $e->subject?->code,
                'date' => $when['date'],
                'time' => $when['time'],
                'quality' => $e->quality,
                'efficiency' => $e->efficiency,
                'timeliness' => $e->timeliness,
                'remarks' => $e->remarks,
                'report_status' => $e->report->status,
                'tags' => $e->tags->where('ipcr_v2_id', $ipcr->id)->map(fn ($t) => [
                    'type' => $t->item_type,
                    'id' => $t->item_id,
                    'label' => $t->item_type === SubmissionRatingIpcrTag::CORE
                        ? ($core[$t->item_id]->label ?? 'Core item')
                        : ($support[$t->item_id]->label ?? 'Support item'),
                ])->values()->all(),
            ];
        })->values();

        $avg = fn (string $k) => $rows->isNotEmpty() ? round($rows->avg($k), 2) : null;

        return [
            'rows' => $rows->all(),
            'averages' => ['quality' => $avg('quality'), 'efficiency' => $avg('efficiency'), 'timeliness' => $avg('timeliness')],
            'count' => $rows->count(),
        ];
    }

    /** The IPCR V2 targets a member can tag evidence to (open, non-final records only). */
    public function taggableTargets(User $member): array
    {
        return IpcrV2Record::with(['period:id,label,status', 'coreItems:id,ipcr_v2_id,label', 'supportItems:id,ipcr_v2_id,label'])
            ->where('user_id', $member->id)
            ->where('status', '<>', IpcrV2Record::STATUS_DIRECTOR_SIGNED)
            ->whereHas('period', fn ($q) => $q->where('status', 'open'))
            ->latest('id')
            ->get()
            ->map(fn ($r) => [
                'ipcr_id' => $r->id,
                'period' => $r->period?->label,
                'items' => collect($r->coreItems)->map(fn ($i) => ['type' => 'core', 'id' => $i->id, 'label' => $i->label])
                    ->concat(collect($r->supportItems)->map(fn ($i) => ['type' => 'support', 'id' => $i->id, 'label' => $i->label]))
                    ->values()->all(),
            ])->all();
    }

    // ── Plumbing ──────────────────────────────────────────────────────────────

    public function displayName(?User $user): string
    {
        return $user ? $this->names->formal($user) : '—';
    }

    public function label(SubmissionRatingReport $r): string
    {
        $r->loadMissing(['documentType', 'academicUnit']);

        return 'Submission Rating — '.($r->documentType?->name ?? 'Document').' — '.($r->academicUnit?->name ?? 'Unit').' — Q'.$r->quarter;
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            null, SubmissionRatingReport::STATUS_DRAFT => 'Not submitted',
            SubmissionRatingReport::STATUS_AWAITING_ACIDAA => 'Awaiting ACIDAA',
            SubmissionRatingReport::STATUS_AWAITING_CID => 'Awaiting CID Chief',
            SubmissionRatingReport::STATUS_ACKNOWLEDGED => 'Acknowledged by the CID Chief',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private function score(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $n = (int) $v;
        abort_unless($n >= 1 && $n <= 5, 422, 'Ratings are 1 to 5.');

        return $n;
    }

    private function canRateAsHead(User $user, SubmissionRatingReport $report): bool
    {
        $report->loadMissing('academicUnit');

        return $report->academicUnit && $this->isHead($user, $report->academicUnit);
    }

    private function unitHeadId(SubmissionRatingReport $r): ?int
    {
        return AcademicUnit::whereKey($r->academic_unit_id)->value('head_user_id');
    }

    private function memberUrl(SubmissionRatingReport $r): string
    {
        return route('submission-rating.index', ['quarter' => $r->quarter, 'type' => $r->document_type_id]);
    }

    /** @return array{document_s3_key:string,document_name:string} */
    private function storeFile(SubmissionRatingEntry $entry, string $dataUri, string $name): array
    {
        $base64 = preg_replace('/^data:[^;]*;base64,/', '', $dataUri);
        $bytes = base64_decode((string) $base64, true);
        abort_if($bytes === false || $bytes === '', 422, 'The file could not be read.');
        abort_if(strlen($bytes) > self::MAX_FILE_BYTES, 422, 'The file is larger than 8 MB. Upload it to Drive and paste the link instead.');

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        abort_unless(in_array($ext, self::FILE_EXTENSIONS, true), 422, 'That file type is not accepted.');
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($name, PATHINFO_FILENAME)) ?: 'document';
        // S3 has no real directories: a slashed key is enough (never makeDirectory()).
        $key = "submission-rating/{$entry->report_id}/{$entry->user_id}_".now()->format('YmdHis')."_{$safe}.{$ext}";
        Storage::disk('s3')->put($key, $bytes);

        return ['document_s3_key' => $key, 'document_name' => $safe.'.'.$ext];
    }

    private function notifyNext(SubmissionRatingReport $r): void
    {
        if ($r->status === SubmissionRatingReport::STATUS_AWAITING_ACIDAA) {
            $by = 'Signed by the unit head, awaiting your review';
            $next = collect([$this->acidaaFor($r->school_year_id)])->filter();
        } else {
            $by = $r->acidaa_by_id ? 'Reviewed by the ACIDAA, awaiting your acknowledgment' : 'Signed by the unit head, awaiting your acknowledgment';
            $next = User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))->where('status', '<>', 'inactive')->get();
        }
        foreach ($next as $user) {
            $this->notifyUser($user, $this->label($r), $by, route('approvals.inbox'));
        }
    }

    private function notifyHeadAndMembers(SubmissionRatingReport $r): void
    {
        if ($head = User::find($r->prepared_by_id)) {
            $this->notifyUser($head, $this->label($r), 'Acknowledged by the CID Chief', route('submission-rating.index', ['quarter' => $r->quarter, 'type' => $r->document_type_id]));
        }
    }

    private function notifyUser(?User $user, string $reference, string $status, string $url, ?string $remarks = null): void
    {
        if ($user) {
            NotificationService::notifyUser($user, 'Submission Rating Report', $reference, $status, $url, $remarks);
        }
    }

    /** Atomic compare-and-set on status; a racing or stale caller gets 409. */
    private function cas(SubmissionRatingReport $r, string $from, array $set): void
    {
        $n = SubmissionRatingReport::whereKey($r->id)->where('status', $from)->update($set + ['updated_at' => now()]);
        abort_if($n !== 1, 409, 'This report was just updated by someone else. Refresh the page.');
        $r->refresh();
    }

    /** Signing failure is logged and never blocks the workflow (same contract as the ILA summary). */
    private function sign(SubmissionRatingReport $r, User $user, string $stage, array $extra = []): void
    {
        try {
            $this->signatures->sign(
                signer: $user,
                signableType: SubmissionRatingReport::class,
                signableId: $r->id,
                documentTitle: $this->label($r),
                contentToHash: json_encode($r->snapshot),
                metadata: array_merge(['stage' => $stage, 'cycle' => $r->cycle, 'quarter' => $r->quarter, 'academic_unit_id' => $r->academic_unit_id], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('Submission rating report sign failed', ['report_id' => $r->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }

    /** Current-cycle signatures keyed by stage, for the printed form. */
    public function signaturesFor(?SubmissionRatingReport $r): array
    {
        if (! $r) {
            return [];
        }
        $out = [];
        $records = DigitalSignature::where('signable_type', SubmissionRatingReport::class)->where('signable_id', $r->id)
            ->with('signer')->orderBy('signed_at')->get();
        foreach ($records as $sig) {
            if ((int) ($sig->metadata['cycle'] ?? 1) !== (int) $r->cycle || empty($sig->metadata['stage'])) {
                continue;
            }
            $out[$sig->metadata['stage']] = [
                'uri' => $sig->signer ? $this->signatures->getSignatureDataUri($sig->signer) : null,
                'name' => $sig->signer?->name,
                'signed_at' => $sig->signed_at?->toIso8601String(),
            ];
        }

        return $out;
    }
}
