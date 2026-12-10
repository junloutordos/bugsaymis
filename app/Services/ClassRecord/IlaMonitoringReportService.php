<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\IlaMonitoringReport;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\User;
use App\Services\Approvals\ApprovalDecisionNotifier;
use App\Services\DigitalSignatureService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\NotificationService;
use App\Services\PersonNameFormatter;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * ILA Monitoring Report submission and signing (SWR-2026-0073), per class record per quarter:
 *
 *   Subject Teacher submits and signs → Homeroom Coordinator → ACIDAA → CID Chief ("Approved by").
 *
 * The report is frozen into `snapshot` when the teacher submits, so every signer signs exactly what the
 * teacher signed, and the quarter's ILA is locked until a signer returns it. Stage authority is by identity
 * (like WatReviewService / IlaComplianceSummaryService): the teachers of the record, the Homeroom Coordinator
 * resolved when the report was submitted, the ACIDAA designation holder, the CID Chief role — plus the
 * Administrator role. class-records.admin is deliberately NOT enough: the CID Chief holds it and must not
 * be able to submit for the teacher or sign the coordinator or ACIDAA stage. The PIN (or passkey) is verified
 * before any state change and state moves by an atomic compare-and-set.
 */
class IlaMonitoringReportService
{
    public const COORDINATOR = 'coordinator';
    public const ACIDAA = 'acidaa';
    public const CID = 'cid';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $signoff,
        private readonly AdvisoryScheduleScopeService $advisory,
        private readonly ClassRecordIlaPdfService $printData,
        private readonly PersonNameFormatter $names,
    ) {}

    // ── Lookups ───────────────────────────────────────────────────────────────

    public function find(int $classRecordId, int $quarter): ?IlaMonitoringReport
    {
        return IlaMonitoringReport::where(['class_record_id' => $classRecordId, 'quarter' => $quarter])->first();
    }

    /** Submitted or approved: the quarter's ILA grid may not change until a signer returns the report. */
    public function isLocked(int $classRecordId, int $quarter): bool
    {
        return IlaMonitoringReport::where(['class_record_id' => $classRecordId, 'quarter' => $quarter])
            ->where('status', '<>', IlaMonitoringReport::STATUS_DRAFT)->exists();
    }

    /** The Homeroom Coordinator printed as "Monitored by": grade-wide coordinator wins over a per-section adviser. */
    public function coordinatorFor(ClassRecord $record): ?User
    {
        $termId = AcademicTerm::where('school_year_id', $record->school_year_id)->orderByDesc('is_current')->orderBy('id')->value('id');
        $userId = $termId ? $this->advisory->adviserUserIdsBySection($termId, [$record->section_id])->get($record->section_id) : null;

        return $userId ? User::find($userId) : null;
    }

    public function acidaaFor(ClassRecord $record): ?User
    {
        return $this->signoff->acidaaForSchoolYear($record->school_year_id);
    }

    public function cidChiefFor(ClassRecord $record): ?User
    {
        return $this->signoff->cidChiefFor($record);
    }

    // ── Who may act ───────────────────────────────────────────────────────────

    /** The record's teachers, whoever currently covers them (Access Control → Delegations, module "ila"), or an Administrator. */
    public function canPrepare(User $user, ClassRecord $record): bool
    {
        return $user->isSuperAdmin()
            || in_array((int) $user->id, $record->allTeacherIds(), true)
            || array_intersect($user->coveredUserIds('ila'), $record->allTeacherIds()) !== [];
    }

    /**
     * May $user open the printed report of a submitted ILA Monitoring Report? Its signers (the teacher, the Homeroom
     * Coordinator and ACIDAA resolved at submission, the CID Chief) must be able to read what they are asked to sign,
     * even where the class-record view rules would not let them in.
     */
    public function canViewReport(User $user, ClassRecord $record, int $quarter): bool
    {
        $r = $this->find($record->id, $quarter);
        if (! $r || ! $r->isLocked()) {
            return false;
        }

        return in_array((int) $user->id, array_filter([(int) $r->prepared_by_id, (int) $r->acidaa_user_id]), true)
            || ((int) $r->coordinator_user_id > 0 && in_array((int) $r->coordinator_user_id, $user->actingIds('ila'), true))
            || $user->hasRole('CID Chief');
    }

    /** The stage $user may act on for this report right now, or null. */
    public function actingStage(IlaMonitoringReport $r, User $user): ?string
    {
        $stage = match ($r->status) {
            IlaMonitoringReport::STATUS_AWAITING_COORDINATOR => self::COORDINATOR,
            IlaMonitoringReport::STATUS_AWAITING_ACIDAA => self::ACIDAA,
            IlaMonitoringReport::STATUS_AWAITING_CID => self::CID,
            default => null,
        };
        if ($stage === null) {
            return null;
        }
        if ($user->isSuperAdmin()) {
            return $stage;
        }
        // never two signatures from one person in one cycle
        if (in_array((int) $user->id, array_filter([(int) $r->prepared_by_id, (int) $r->coordinator_by_id, (int) $r->acidaa_by_id]), true)) {
            return null;
        }

        return $this->designated($r, $user, $stage) ? $stage : null;
    }

    /** Is $user the person this report is waiting on by designation (not merely an Administrator who may act)? */
    public function isDesignatedForCurrentStage(IlaMonitoringReport $r, User $user): bool
    {
        $stage = match ($r->status) {
            IlaMonitoringReport::STATUS_AWAITING_COORDINATOR => self::COORDINATOR,
            IlaMonitoringReport::STATUS_AWAITING_ACIDAA => self::ACIDAA,
            IlaMonitoringReport::STATUS_AWAITING_CID => self::CID,
            default => null,
        };

        return $stage !== null && $this->designated($r, $user, $stage);
    }

    /**
     * Is $user the person this stage belongs to? The Homeroom Coordinator stage also accepts someone who currently
     * covers the coordinator (module "ila") — they stay themselves and sign with their own PIN. The ACIDAA and
     * CID Chief stages are approver roles and are never delegated.
     */
    private function designated(IlaMonitoringReport $r, User $user, string $stage): bool
    {
        return match ($stage) {
            self::COORDINATOR => ($id = $this->approverId($r, 'coordinator_user_id', fn (ClassRecord $c) => $this->coordinatorFor($c))) > 0
                && in_array($id, $user->actingIds('ila'), true),
            self::ACIDAA => $this->approverId($r, 'acidaa_user_id', fn (ClassRecord $c) => $this->acidaaFor($c)) === (int) $user->id,
            self::CID => $user->hasRole('CID Chief'),
        };
    }

    /** The approver resolved when the report was submitted, or — if nobody held the post then — whoever holds it now. */
    private function approverId(IlaMonitoringReport $r, string $column, \Closure $resolve): int
    {
        if ($r->{$column}) {
            return (int) $r->{$column};
        }
        $record = ClassRecord::find($r->class_record_id);

        return $record ? (int) $resolve($record)?->id : 0;
    }

    // ── Workflow ──────────────────────────────────────────────────────────────

    /** The teacher signs the report and sends it up; the quarter's ILA is locked from here. */
    public function submit(ClassRecord $record, int $quarter, User $user, ?string $pin): IlaMonitoringReport
    {
        abort_unless($record->subject?->has_ilp, 403, "This subject doesn't have an Independent Learning Period — ILA is not applicable.");
        abort_unless($this->canPrepare($user, $record), 403, 'Only the subject teacher can submit the ILA Monitoring Report.');
        abort_unless(in_array($quarter, [1, 2, 3, 4], true), 422, 'Quarter must be 1-4.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        $this->signatures->assertSigningPin($user, $pin);

        $record->loadMissing('teacher');
        $classQuarter = ClassRecordQuarter::where(['class_record_id' => $record->id, 'quarter' => $quarter])->firstOrFail();
        abort_if($classQuarter->is_locked, 403, 'Quarter is locked.');
        // ILA is "complied with unless marked otherwise": blanks become Compliant before the report is frozen,
        // so a quarter whose grid was never opened does not freeze as blanks.
        ClassRecordIlaDate::seedMissingForQuarter($classQuarter->id);
        $coordinator = $this->coordinatorFor($record);
        $acidaa = $this->acidaaFor($record);
        $cid = $this->cidChiefFor($record);

        $snapshot = $this->buildSnapshot($record, $classQuarter, [
            'prepared' => $record->teacher ? $this->names->formal($record->teacher) : null,
            'coordinator' => $coordinator ? $this->names->formal($coordinator) : null,
            'acidaa' => $acidaa ? $this->names->formal($acidaa) : null,
            'cid' => $cid ? $this->names->formal($cid) : null,
        ]);
        abort_if($snapshot['dates'] === [], 422, 'There are no ILA dates for this quarter yet.');

        $report = $this->ensure($record->id, $quarter);
        abort_unless($report->status === IlaMonitoringReport::STATUS_DRAFT, 409, 'This report was already submitted. Refresh the page.');

        $acting = $user->isSuperAdmin() && ! in_array((int) $user->id, $record->allTeacherIds(), true);
        $this->cas($report, IlaMonitoringReport::STATUS_DRAFT, [
            'status' => IlaMonitoringReport::STATUS_AWAITING_COORDINATOR,
            'snapshot' => json_encode($snapshot),
            'coordinator_user_id' => $coordinator?->id,
            'acidaa_user_id' => $acidaa?->id,
            'prepared_by_id' => $user->id,
            'prepared_at' => now(),
            'acting_as' => $acting ? 'admin' : null,
        ]);
        $this->sign($report, $user, IlaMonitoringReport::STAGE_PREPARED, $acting ? ['acting_as' => 'admin'] : []);
        $this->notifyNext($report);

        return $report;
    }

    /** Homeroom Coordinator → ACIDAA → CID Chief each sign in turn. */
    public function approve(IlaMonitoringReport $r, User $user, ?string $pin, bool $pinVerified = false, ?User $authority = null): IlaMonitoringReport
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $stage = $this->actingStage($r, $authority);
        abort_if($stage === null, 403, 'You cannot act on this report at its current stage.');
        // The coordinator signs as the person holding that role, so it is never covered by a delegate.
        abort_if($stage === self::COORDINATOR && $authority->id !== $user->id, 403, 'The coordinator stage cannot be signed under a delegation.');
        if (! $pinVerified) {
            $this->signatures->assertSigningPin($user, $pin);
        }

        $acting = $user->isSuperAdmin() && ! $this->designated($r, $authority, $stage);
        [$set, $sigStage] = match ($stage) {
            self::COORDINATOR => [['coordinator_by_id' => $user->id, 'coordinator_at' => now(), 'status' => IlaMonitoringReport::STATUS_AWAITING_ACIDAA], IlaMonitoringReport::STAGE_COORDINATOR],
            self::ACIDAA => [['acidaa_by_id' => $user->id, 'acidaa_at' => now(), 'status' => IlaMonitoringReport::STATUS_AWAITING_CID], IlaMonitoringReport::STAGE_ACIDAA],
            self::CID => [['cid_by_id' => $user->id, 'cid_at' => now(), 'status' => IlaMonitoringReport::STATUS_APPROVED], IlaMonitoringReport::STAGE_CID],
        };
        if ($acting) {
            $set['acting_as'] = 'admin';
        }

        $this->cas($r, $r->status, $set);
        $this->sign($r, $user, $sigStage, $acting ? ['acting_as' => 'admin'] : []);

        if ($r->status === IlaMonitoringReport::STATUS_APPROVED) {
            if ($prepared = User::find($r->prepared_by_id)) {
                NotificationService::notifyUser($prepared, 'ILA Monitoring Report', $this->label($r), 'Approved by the CID Chief', $this->pdfUrl($r));
                ApprovalDecisionNotifier::send($prepared, 'ILA Monitoring Report', $this->label($r), 'approved', url: $this->pdfUrl($r));
            }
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
        foreach (IlaMonitoringReport::whereIn('id', $ids)->get() as $report) {
            try {
                $this->approve($report, $user, $pin, true);
                $approved[] = $report->id;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = ['id' => $report->id, 'reason' => $e->getMessage() ?: 'Could not be approved.'];
            }
        }

        return compact('approved', 'skipped');
    }

    /** Any signer sends it back to the teacher, who may edit the ILA and resubmit in a new cycle. */
    public function returnReview(IlaMonitoringReport $r, User $user, string $reason, ?User $authority = null): IlaMonitoringReport
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $reason = trim($reason);
        abort_if($reason === '', 422, 'A reason is required to return this report.');
        abort_if($this->actingStage($r, $authority) === null, 403, 'You cannot return this report.');

        $teacherId = $r->prepared_by_id;
        $this->cas($r, $r->status, [
            'status' => IlaMonitoringReport::STATUS_DRAFT,
            'cycle' => $r->cycle + 1,
            'snapshot' => null,
            'coordinator_user_id' => null, 'acidaa_user_id' => null,
            'prepared_by_id' => null, 'prepared_at' => null,
            'coordinator_by_id' => null, 'coordinator_at' => null,
            'acidaa_by_id' => null, 'acidaa_at' => null,
            'cid_by_id' => null, 'cid_at' => null,
            'acting_as' => null,
            'returned_by_id' => $user->id, 'returned_at' => now(), 'returned_reason' => $reason,
        ]);

        if ($teacher = User::find($teacherId)) {
            $url = $this->ilaUrl($r);
            NotificationService::notifyUser($teacher, 'ILA Monitoring Report', $this->label($r), 'Returned by '.$user->name, $url, $reason);
            ApprovalDecisionNotifier::send($teacher, 'ILA Monitoring Report', $this->label($r), 'returned', remarks: $reason, url: $url);
        }

        return $r;
    }

    // ── Read model for the ILA tab ────────────────────────────────────────────

    /** What the ILA tab shows $user: where the report stands, who has signed, and whether they may submit. */
    public function workflowFor(ClassRecord $record, int $quarter, User $user): array
    {
        $report = $this->find($record->id, $quarter);
        $status = $report?->status ?? IlaMonitoringReport::STATUS_DRAFT;
        $sigs = $this->signaturesFor($report);
        $designated = $report?->snapshot['signatories'] ?? [];

        $order = [
            ['key' => 'prepared', 'caption' => 'Prepared by', 'role' => 'Subject Teacher'],
            ['key' => 'coordinator', 'caption' => 'Monitored by', 'role' => 'Homeroom Coordinator'],
            ['key' => 'acidaa', 'caption' => 'Reviewed by', 'role' => 'ACIDAA'],
            ['key' => 'cid', 'caption' => 'Approved by', 'role' => 'CID Chief'],
        ];
        $current = match ($status) {
            IlaMonitoringReport::STATUS_AWAITING_COORDINATOR => 'coordinator',
            IlaMonitoringReport::STATUS_AWAITING_ACIDAA => 'acidaa',
            IlaMonitoringReport::STATUS_AWAITING_CID => 'cid',
            default => null,
        };
        $steps = array_map(fn ($step) => $step + [
            'name' => $sigs[$step['key']]['name'] ?? ($designated[$step['key']] ?? null),
            'signed_at' => $sigs[$step['key']]['signed_at'] ?? null,
            'state' => isset($sigs[$step['key']]) ? 'done' : ($step['key'] === $current ? 'current' : 'pending'),
        ], $order);

        return [
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'locked' => $status !== IlaMonitoringReport::STATUS_DRAFT,
            'can_submit' => $status === IlaMonitoringReport::STATUS_DRAFT
                && $record->subject?->has_ilp
                && $record->isCurrentSchoolYear()
                && $this->canPrepare($user, $record),
            'steps' => $report && $status !== IlaMonitoringReport::STATUS_DRAFT ? $steps : [],
            'cycle' => $report?->cycle ?? 1,
            'returned' => $report && $status === IlaMonitoringReport::STATUS_DRAFT && $report->returned_reason ? [
                'by' => $report->returnedBy?->name, 'at' => $report->returned_at?->toISOString(), 'reason' => $report->returned_reason,
            ] : null,
            'has_pin' => ! empty($user->signature_pin),
            'signature_uri' => $this->signatures->getSignatureDataUri($user),
            'pdf_url' => route('class-records.ila.pdf', ['classRecord' => $record->id, 'q' => $quarter]),
        ];
    }

    // ── Snapshot and print ────────────────────────────────────────────────────

    /** The report as signed: header, dates, scholars, marks and totals, so later grid edits can never change it. */
    private function buildSnapshot(ClassRecord $record, ClassRecordQuarter $quarter, array $signatories): array
    {
        $data = $this->printData->buildPrintData($quarter);

        return [
            'header' => [
                'subject' => $record->subject_name,
                'section' => $record->year_level_section,
                'school_year' => $record->school_year,
                'quarter_label' => ClassRecordIlaPdfService::QUARTER_LABELS[$quarter->quarter] ?? '',
            ],
            'dates' => $data['dates']->map(fn ($d) => [
                'id' => $d->id, 'date' => $d->date->format('Y-m-d'),
                'title' => $d->assessment?->title ?: ($d->title ?: ClassRecordIlaPdfService::DEFAULT_TITLE),
            ])->values()->all(),
            'students' => $data['students']->map(fn ($s) => ['id' => $s->id, 'name' => $s->full_name])->values()->all(),
            'records' => $data['recordsMap']->all(),
            'totals' => $data['totals']->all(),
            'signatories' => $signatories,
        ];
    }

    /** buildPrintData()-shaped data rebuilt from a frozen snapshot, for the PDF of a submitted report. */
    public function printDataFromSnapshot(array $snapshot): array
    {
        $dates = collect($snapshot['dates'])->map(fn ($d) => (object) [
            'id' => $d['id'], 'date' => \Carbon\Carbon::parse($d['date']), 'title' => $d['title'], 'assessment' => null,
        ]);
        $chunks = $dates->chunk(20)->values();

        return [
            'dates' => $dates,
            'students' => collect($snapshot['students'])->map(fn ($s) => (object) ['id' => $s['id'], 'full_name' => $s['name']]),
            'recordsMap' => collect($snapshot['records']),
            'totals' => collect($snapshot['totals']),
            'chunks' => $chunks,
            'activities' => $dates->map(fn ($d) => ['date' => $d->date, 'title' => $d->title])->values(),
        ];
    }

    /** Current-cycle signatures keyed by stage ('prepared' | 'coordinator' | 'acidaa' | 'cid'), for the printed form. */
    public function signaturesFor(?IlaMonitoringReport $r): array
    {
        if (! $r) {
            return [];
        }
        $keys = [
            IlaMonitoringReport::STAGE_PREPARED => 'prepared', IlaMonitoringReport::STAGE_COORDINATOR => 'coordinator',
            IlaMonitoringReport::STAGE_ACIDAA => 'acidaa', IlaMonitoringReport::STAGE_CID => 'cid',
        ];
        $out = [];
        $records = DigitalSignature::where('signable_type', IlaMonitoringReport::class)->where('signable_id', $r->id)
            ->with('signer')->orderBy('signed_at')->get();
        foreach ($records as $sig) {
            $stage = $sig->metadata['stage'] ?? null;
            if ((int) ($sig->metadata['cycle'] ?? 1) !== (int) $r->cycle || ! isset($keys[$stage])) {
                continue;
            }
            $out[$keys[$stage]] = [
                'uri' => $sig->signer ? $this->signatures->getSignatureDataUri($sig->signer) : null,
                'name' => $sig->signer ? $this->names->formal($sig->signer) : null,
                'signed_at' => $sig->signed_at?->toIso8601String(),
                'signed_on' => $sig->signed_at?->timezone('Asia/Manila')->format('M j, Y'),
            ];
        }

        return $out;
    }

    // ── Plumbing ──────────────────────────────────────────────────────────────

    public function label(IlaMonitoringReport $r): string
    {
        $record = ClassRecord::find($r->class_record_id);

        return 'ILA Monitoring Report — '.($record ? "{$record->subject_name} — {$record->year_level_section}" : "Class record #{$r->class_record_id}").' — Q'.$r->quarter;
    }

    public function pdfUrl(IlaMonitoringReport $r): string
    {
        return route('class-records.ila.pdf', ['classRecord' => $r->class_record_id, 'q' => $r->quarter]);
    }

    private function ilaUrl(IlaMonitoringReport $r): string
    {
        return route('class-records.show', $r->class_record_id);
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            null, IlaMonitoringReport::STATUS_DRAFT => 'Not submitted',
            IlaMonitoringReport::STATUS_AWAITING_COORDINATOR => 'Awaiting Homeroom Coordinator',
            IlaMonitoringReport::STATUS_AWAITING_ACIDAA => 'Awaiting ACIDAA',
            IlaMonitoringReport::STATUS_AWAITING_CID => 'Awaiting CID Chief',
            IlaMonitoringReport::STATUS_APPROVED => 'Approved by the CID Chief',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private function ensure(int $classRecordId, int $quarter): IlaMonitoringReport
    {
        $keys = ['class_record_id' => $classRecordId, 'quarter' => $quarter];
        try {
            return IlaMonitoringReport::firstOrCreate($keys, ['status' => IlaMonitoringReport::STATUS_DRAFT, 'cycle' => 1]);
        } catch (UniqueConstraintViolationException) {
            return IlaMonitoringReport::where($keys)->firstOrFail();
        }
    }

    private function notifyNext(IlaMonitoringReport $r): void
    {
        [$by, $next] = match ($r->status) {
            IlaMonitoringReport::STATUS_AWAITING_COORDINATOR => ['Signed by the subject teacher — awaiting your review', User::whereKey($r->coordinator_user_id)->get()],
            IlaMonitoringReport::STATUS_AWAITING_ACIDAA => ['Reviewed by the Homeroom Coordinator — awaiting your review', User::whereKey($r->acidaa_user_id)->get()],
            default => ['Reviewed by the ACIDAA — awaiting your approval', User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))->where('status', '<>', 'inactive')->get()],
        };
        foreach ($next as $user) {
            NotificationService::notifyUser($user, 'ILA Monitoring Report', $this->label($r), $by, route('approvals.inbox'));
        }
    }

    /** Atomic compare-and-set on status; a racing or stale caller gets 409. */
    private function cas(IlaMonitoringReport $r, string $from, array $set): void
    {
        $n = IlaMonitoringReport::whereKey($r->id)->where('status', $from)->update($set + ['updated_at' => now()]);
        abort_if($n !== 1, 409, 'This report was just updated by someone else. Refresh the page.');
        $r->refresh();
    }

    /** Signing failure is logged and never blocks the workflow (same contract as the WAT chain). */
    private function sign(IlaMonitoringReport $r, User $user, string $stage, array $extra = []): void
    {
        try {
            $this->signatures->sign(
                signer: $user,
                signableType: IlaMonitoringReport::class,
                signableId: $r->id,
                documentTitle: $this->label($r),
                contentToHash: json_encode($r->snapshot),
                metadata: array_merge(['stage' => $stage, 'cycle' => $r->cycle, 'class_record_id' => $r->class_record_id, 'quarter' => $r->quarter], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('ILA monitoring report sign failed', ['report_id' => $r->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }
}
