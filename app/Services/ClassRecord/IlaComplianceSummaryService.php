<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordIlaRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\IlaComplianceSummary;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Summary of Independent Learning Activity Compliance, per section per quarter (SWR-2026-0026).
 *
 *   ACIDAA prepares and signs → CID Chief notes → Campus Director notes.
 *
 * Numbers come from each ILP subject's ILA Monitoring Report (class_record_ila_*). ILA is "complied
 * with unless marked otherwise", so a scholar's complied count for a subject is the quarter's ILA
 * dates minus the ones marked non-compliant. The numbers are frozen into `snapshot` when the ACIDAA
 * submits, so the approvers sign exactly what the ACIDAA signed. Stage authority is by identity,
 * like WatReviewService; the PIN is verified before any state change and state moves by an atomic
 * compare-and-set.
 */
class IlaComplianceSummaryService
{
    public const CID = 'cid';
    public const DIRECTOR = 'director';

    /** A scholar at or above this overall percentage is remarked Compliant; below it, Noncompliant (SWR-2026-0031). */
    public const COMPLIANT_THRESHOLD = 60.0;

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $signoff,
    ) {}

    // ── Data ──────────────────────────────────────────────────────────────────

    /** @return Collection<int, Section> sections that have at least one ILP class record this school year */
    public function sections(int $schoolYearId): Collection
    {
        $ids = $this->records($schoolYearId)->pluck('section_id')->unique();

        return Section::whereIn('id', $ids)->orderBy('levelid')->orderBy('sectionname')->get();
    }

    /** ILP-subject class records of a section. */
    private function records(int $schoolYearId, ?int $sectionId = null): Collection
    {
        return ClassRecord::with('subject:id,name,has_ilp')
            ->where('school_year_id', $schoolYearId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->where('status', '<>', 'archived')
            ->get()
            ->filter(fn ($r) => $r->subject?->has_ilp)
            ->sortBy('subject_name')
            ->values();
    }

    /**
     * @return array{section_label:string, quarter:int, quarter_label:string, subjects:array, rows:array, totals:array}
     */
    public function build(int $schoolYearId, int $sectionId, int $quarter): array
    {
        $section = Section::find($sectionId, ['id', 'levelid', 'sectionname']);
        $records = $this->records($schoolYearId, $sectionId);

        $subjects = [];
        $students = [];   // key => ['name' => ..., 'sort' => ..., 'cells' => [subjectIdx => [c, t]]]
        foreach ($records as $idx => $record) {
            $subjects[] = ['class_record_id' => $record->id, 'name' => $record->subject_name];
            $q = ClassRecordQuarter::with('students')->where('class_record_id', $record->id)->where('quarter', $quarter)->first();
            if (! $q) {
                continue;
            }
            $dateIds = ClassRecordIlaDate::where('class_record_quarter_id', $q->id)->pluck('id');
            $nonCompliant = ClassRecordIlaRecord::whereIn('class_record_ila_date_id', $dateIds)
                ->where('status', 'non_compliant')
                ->selectRaw('class_record_student_id, COUNT(*) as n')
                ->groupBy('class_record_student_id')
                ->pluck('n', 'class_record_student_id');

            foreach ($q->students as $s) {
                $key = $s->student_id ? 's'.$s->student_id : 'n'.mb_strtoupper($s->family_name.'|'.$s->given_name);
                $name = mb_strtoupper(trim($s->family_name.', '.$s->given_name.' '.($s->middle_initial ? rtrim($s->middle_initial, '.').'.' : '')));
                $students[$key] ??= ['name' => $name, 'sex' => $s->sex, 'cells' => []];
                $total = $dateIds->count();
                $students[$key]['cells'][$idx] = [max(0, $total - (int) ($nonCompliant[$s->id] ?? 0)), $total];
            }
        }

        $rows = collect($students)->sortBy([['sex', 'desc'], ['name', 'asc']])->values()->map(function ($s, $i) use ($records) {
            $cells = [];
            $complied = $total = 0;
            foreach (array_keys($records->all()) as $idx) {
                $cells[] = $s['cells'][$idx] ?? null;
                if (isset($s['cells'][$idx])) {
                    $complied += $s['cells'][$idx][0];
                    $total += $s['cells'][$idx][1];
                }
            }
            $pct = $total > 0 ? round($complied / $total * 100, 1) : null;

            return [
                'no' => $i + 1,
                'name' => $s['name'],
                'cells' => $cells,
                'complied' => $complied,
                'total' => $total,
                'percentage' => $pct,
                'remark' => $pct === null ? null : ($pct >= self::COMPLIANT_THRESHOLD ? 'Compliant' : 'Noncompliant'),
            ];
        })->all();

        $scored = collect($rows)->whereNotNull('percentage');

        return [
            'section_label' => $section ? "{$section->levelid} - {$section->sectionname}" : "Section #{$sectionId}",
            'quarter' => $quarter,
            'quarter_label' => ClassRecordIlaPdfService::QUARTER_LABELS[$quarter] ?? '',
            'subjects' => $subjects,
            'rows' => $rows,
            'totals' => [
                'students' => count($rows),
                'compliant' => $scored->where('remark', 'Compliant')->count(),
                'noncompliant' => $scored->where('remark', 'Noncompliant')->count(),
            ],
        ];
    }

    /** What the page and PDF show: the frozen numbers once submitted, live numbers while still a draft. */
    public function dataFor(int $schoolYearId, int $sectionId, int $quarter, ?IlaComplianceSummary $summary = null): array
    {
        $summary ??= $this->find($schoolYearId, $sectionId, $quarter);

        return ($summary && $summary->status !== IlaComplianceSummary::STATUS_DRAFT && $summary->snapshot)
            ? $summary->snapshot
            : $this->build($schoolYearId, $sectionId, $quarter);
    }

    public function find(int $schoolYearId, int $sectionId, int $quarter): ?IlaComplianceSummary
    {
        return IlaComplianceSummary::where(['school_year_id' => $schoolYearId, 'section_id' => $sectionId, 'quarter' => $quarter])->first();
    }

    // ── Who may act ───────────────────────────────────────────────────────────

    public function acidaaFor(int $schoolYearId): ?User
    {
        return $this->signoff->acidaaForSchoolYear($schoolYearId);
    }

    public function cidChiefFor(int $schoolYearId): ?User
    {
        return $this->signoff->cidChiefForSchoolYear($schoolYearId)
            ?? User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))->where('status', '<>', 'inactive')->first();
    }

    public function directorFor(): ?User
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->where('status', '<>', 'inactive')->first();
    }

    public function canPrepare(User $user, int $schoolYearId): bool
    {
        return $user->isSuperAdmin() || (int) $this->acidaaFor($schoolYearId)?->id === (int) $user->id;
    }

    /** May $user see the page at all? The three signers and Administrators. */
    public function canView(User $user, int $schoolYearId): bool
    {
        return $this->canPrepare($user, $schoolYearId)
            || $user->hasRole('CID Chief')
            || $user->hasRole('OCD');
    }

    /** The stage $user may act on for this summary right now, or null. */
    public function actingStage(IlaComplianceSummary $s, User $user): ?string
    {
        $stage = match ($s->status) {
            IlaComplianceSummary::STATUS_AWAITING_CID => self::CID,
            IlaComplianceSummary::STATUS_AWAITING_DIRECTOR => self::DIRECTOR,
            default => null,
        };
        if ($stage === null) {
            return null;
        }
        if ($user->isSuperAdmin()) {
            return $stage;
        }
        // never two signatures from one person in one cycle
        if (in_array((int) $user->id, array_filter([(int) $s->prepared_by_id, (int) $s->cid_by_id]), true)) {
            return null;
        }

        return match ($stage) {
            self::CID => $user->hasRole('CID Chief') ? $stage : null,
            self::DIRECTOR => $user->hasRole('OCD') ? $stage : null,
        };
    }

    // ── Workflow ──────────────────────────────────────────────────────────────

    /** ACIDAA signs and sends the summary up. */
    public function submit(int $schoolYearId, int $sectionId, int $quarter, User $user, ?string $pin): IlaComplianceSummary
    {
        abort_unless($this->canPrepare($user, $schoolYearId), 403, 'Only the ACIDAA can submit the Summary of ILA Compliance.');
        abort_unless(in_array($quarter, [1, 2, 3, 4], true), 422, 'Quarter must be 1-4.');
        $this->signatures->assertSigningPin($user, $pin);

        $data = $this->build($schoolYearId, $sectionId, $quarter);
        abort_if(empty($data['subjects']) || empty($data['rows']), 422, 'This section has no ILA data for the quarter yet.');

        $summary = $this->ensure($schoolYearId, $sectionId, $quarter);
        abort_unless($summary->status === IlaComplianceSummary::STATUS_DRAFT, 409, 'This summary was already submitted. Refresh the page.');

        $acting = $user->isSuperAdmin() && (int) $this->acidaaFor($schoolYearId)?->id !== (int) $user->id;
        $this->cas($summary, IlaComplianceSummary::STATUS_DRAFT, [
            'status' => IlaComplianceSummary::STATUS_AWAITING_CID,
            'snapshot' => json_encode($data),
            'prepared_by_id' => $user->id,
            'prepared_at' => now(),
            'acting_as' => $acting ? 'admin' : null,
        ]);
        $this->sign($summary, $user, IlaComplianceSummary::STAGE_PREPARED, $acting ? ['acting_as' => 'admin'] : []);
        $this->notifyNext($summary);

        return $summary;
    }

    /** CID Chief notes, then the Campus Director notes. */
    public function approve(IlaComplianceSummary $s, User $user, ?string $pin, bool $pinVerified = false, ?User $authority = null): IlaComplianceSummary
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $stage = $this->actingStage($s, $authority);
        abort_if($stage === null, 403, 'You cannot act on this summary at its current stage.');
        if (! $pinVerified) {
            $this->signatures->assertSigningPin($user, $pin);
        }

        $designated = $stage === self::CID ? $authority->hasRole('CID Chief') : $authority->hasRole('OCD');
        $acting = $user->isSuperAdmin() && ! $designated;
        [$set, $sigStage] = $stage === self::CID
            ? [['cid_by_id' => $user->id, 'cid_at' => now(), 'status' => IlaComplianceSummary::STATUS_AWAITING_DIRECTOR], IlaComplianceSummary::STAGE_CID]
            : [['director_by_id' => $user->id, 'director_at' => now(), 'status' => IlaComplianceSummary::STATUS_APPROVED], IlaComplianceSummary::STAGE_DIRECTOR];
        if ($acting) {
            $set['acting_as'] = 'admin';
        }

        $this->cas($s, $s->status, $set);
        $this->sign($s, $user, $sigStage, $acting ? ['acting_as' => 'admin'] : []);

        if ($s->status === IlaComplianceSummary::STATUS_APPROVED) {
            if ($prepared = User::find($s->prepared_by_id)) {
                NotificationService::notifyUser($prepared, 'Summary of ILA Compliance', $this->label($s), 'Noted by the Campus Director', route('class-records.ila-summary.index', ['section' => $s->section_id, 'quarter' => $s->quarter]));
                \App\Services\Approvals\ApprovalDecisionNotifier::send($prepared, 'Summary of ILA Compliance', $this->label($s), 'approved', url: route('class-records.ila-summary.index', ['section' => $s->section_id, 'quarter' => $s->quarter]));
            }
        } else {
            $this->notifyNext($s);
        }

        return $s;
    }

    /** One PIN, many summaries; a stale or unauthorized item is skipped and reported. */
    public function bulkApprove(array $ids, User $user, ?string $pin): array
    {
        $this->signatures->assertSigningPin($user, $pin);

        $approved = [];
        $skipped = [];
        foreach (IlaComplianceSummary::whereIn('id', $ids)->get() as $summary) {
            try {
                $this->approve($summary, $user, $pin, true);
                $approved[] = $summary->id;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = ['id' => $summary->id, 'reason' => $e->getMessage() ?: 'Could not be approved.'];
            }
        }

        return compact('approved', 'skipped');
    }

    /** CID Chief / Campus Director send it back to the ACIDAA, who may resubmit in a new cycle. */
    public function returnReview(IlaComplianceSummary $s, User $user, string $reason, ?User $authority = null): IlaComplianceSummary
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $reason = trim($reason);
        abort_if($reason === '', 422, 'A reason is required to return this summary.');
        abort_if($this->actingStage($s, $authority) === null, 403, 'You cannot return this summary.');

        $this->cas($s, $s->status, [
            'status' => IlaComplianceSummary::STATUS_DRAFT,
            'cycle' => $s->cycle + 1,
            'snapshot' => null,
            'prepared_by_id' => null, 'prepared_at' => null,
            'cid_by_id' => null, 'cid_at' => null,
            'director_by_id' => null, 'director_at' => null,
            'acting_as' => null,
            'returned_by_id' => $user->id, 'returned_at' => now(), 'returned_reason' => $reason,
        ]);

        $acidaa = $this->acidaaFor($s->school_year_id);
        if ($acidaa) {
            NotificationService::notifyUser($acidaa, 'Summary of ILA Compliance', $this->label($s), 'Returned by '.$user->name, route('class-records.ila-summary.index', ['section' => $s->section_id, 'quarter' => $s->quarter]), $reason);
            \App\Services\Approvals\ApprovalDecisionNotifier::send($acidaa, 'Summary of ILA Compliance', $this->label($s), 'returned', remarks: $reason, url: route('class-records.ila-summary.index', ['section' => $s->section_id, 'quarter' => $s->quarter]));
        }

        return $s;
    }

    // ── Plumbing ──────────────────────────────────────────────────────────────

    public function label(IlaComplianceSummary $s): string
    {
        $section = Section::find($s->section_id, ['levelid', 'sectionname']);
        $name = $section ? "Grade {$section->levelid} {$section->sectionname}" : "Section #{$s->section_id}";

        return "ILA Compliance — {$name} — Q{$s->quarter}";
    }

    private function ensure(int $schoolYearId, int $sectionId, int $quarter): IlaComplianceSummary
    {
        $keys = ['school_year_id' => $schoolYearId, 'section_id' => $sectionId, 'quarter' => $quarter];
        try {
            return IlaComplianceSummary::firstOrCreate($keys, ['status' => IlaComplianceSummary::STATUS_DRAFT, 'cycle' => 1]);
        } catch (UniqueConstraintViolationException) {
            return IlaComplianceSummary::where($keys)->firstOrFail();
        }
    }

    private function notifyNext(IlaComplianceSummary $s): void
    {
        $by = $s->status === IlaComplianceSummary::STATUS_AWAITING_CID
            ? 'Prepared by the ACIDAA — awaiting your note'
            : 'Noted by the CID Chief — awaiting your note';
        $next = $s->status === IlaComplianceSummary::STATUS_AWAITING_CID
            ? User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))->where('status', '<>', 'inactive')->get()
            : User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->where('status', '<>', 'inactive')->get();
        foreach ($next as $user) {
            NotificationService::notifyUser($user, 'Summary of ILA Compliance', $this->label($s), $by, route('approvals.inbox'));
        }
    }

    /** Atomic compare-and-set on status; a racing or stale caller gets 409. */
    private function cas(IlaComplianceSummary $s, string $from, array $set): void
    {
        $n = IlaComplianceSummary::whereKey($s->id)->where('status', $from)->update($set + ['updated_at' => now()]);
        abort_if($n !== 1, 409, 'This summary was just updated by someone else. Refresh the page.');
        $s->refresh();
    }

    /** Signing failure is logged and never blocks the workflow (same contract as the WAT chain). */
    private function sign(IlaComplianceSummary $s, User $user, string $stage, array $extra = []): void
    {
        try {
            $this->signatures->sign(
                signer: $user,
                signableType: IlaComplianceSummary::class,
                signableId: $s->id,
                documentTitle: 'Summary of ILA Compliance — '.$this->label($s),
                contentToHash: json_encode($s->snapshot),
                metadata: array_merge(['stage' => $stage, 'cycle' => $s->cycle, 'section_id' => $s->section_id, 'quarter' => $s->quarter], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('ILA compliance summary sign failed', ['summary_id' => $s->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }

    /** Current-cycle signatures keyed by stage, for the printed form. */
    public function signaturesFor(?IlaComplianceSummary $s): array
    {
        if (! $s) {
            return [];
        }
        $out = [];
        $records = DigitalSignature::where('signable_type', IlaComplianceSummary::class)->where('signable_id', $s->id)
            ->with('signer')->orderBy('signed_at')->get();
        foreach ($records as $sig) {
            if ((int) ($sig->metadata['cycle'] ?? 1) !== (int) $s->cycle || empty($sig->metadata['stage'])) {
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

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            null, IlaComplianceSummary::STATUS_DRAFT => 'Not submitted',
            IlaComplianceSummary::STATUS_AWAITING_CID => 'Awaiting CID Chief',
            IlaComplianceSummary::STATUS_AWAITING_DIRECTOR => 'Awaiting Campus Director',
            IlaComplianceSummary::STATUS_APPROVED => 'Noted by the Campus Director',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }
}
