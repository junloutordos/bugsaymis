<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpCertificate;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgramCycle;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use App\Services\SnapshotService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ALP completion certificates (SWR-2026-0062, BOT Resolution 2025-06-163). A club's completed members are handled as
 * one batch: the adviser issues them, the coordinator and then the CID Chief approve, each with one PIN entry. Every
 * certificate carries its own signature rows, and only an approved one can be downloaded.
 */
class AlpCertificateService
{
    private const NEXT = ['pending_coordinator' => 'pending_cid', 'pending_cid' => 'approved'];

    private const STAGE_PREFIX = 'alp_certificate_';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly AlpWorkflowService $workflow,
        private readonly SnapshotService $snapshots,
        private readonly AlpPdfService $pdf,
    ) {}

    public function cidChief(): ?User
    {
        return User::havingRole('CID Chief')->where('status', '<>', 'inactive')->first();
    }

    /** adviser | coordinator | cid, or null when there is nothing to sign. */
    public function stage(AlpProgramCycle $cycle): ?string
    {
        $statuses = AlpCertificate::where('alp_program_cycle_id', $cycle->id)->pluck('status');
        if ($statuses->contains('pending_coordinator')) {
            return 'coordinator';
        }
        if ($statuses->contains('pending_cid')) {
            return 'cid';
        }

        return $cycle->status === 'closed' && $this->toIssue($cycle)->isNotEmpty() ? 'adviser' : null;
    }

    public function holder(AlpProgramCycle $cycle, string $stage): ?User
    {
        return match ($stage) {
            'adviser' => $cycle->adviser,
            'coordinator' => $cycle->coordinator,
            'cid' => $this->cidChief(),
        };
    }

    /** Exactly the person printed on the certificate signs; there is no administrator bypass. */
    public function canSign(AlpProgramCycle $cycle, User $user): bool
    {
        $stage = $this->stage($cycle);

        return $stage !== null && (int) $this->holder($cycle, $stage)?->id === (int) $user->id;
    }

    public function overview(AlpProgramCycle $cycle, User $user): array
    {
        $rows = AlpCertificate::where('alp_program_cycle_id', $cycle->id)->orderBy('certificate_no')->get();
        $stage = $this->stage($cycle);

        return [
            'closed' => $cycle->status === 'closed',
            'stage' => $stage,
            'canSign' => $this->canSign($cycle, $user),
            'waitingFor' => $stage ? $this->holder($cycle, $stage)?->name : null,
            'toIssue' => $this->toIssue($cycle)->count(),
            'rows' => $rows->map(fn (AlpCertificate $c) => [
                'id' => $c->id, 'membership_id' => $c->alp_membership_id, 'certificate_no' => $c->certificate_no,
                'name' => $c->data['student_name'], 'grade_section' => $c->data['grade_section'], 'status' => $c->status,
            ])->values()->all(),
        ];
    }

    /** Sign whatever stage the batch is on. */
    public function sign(AlpProgramCycle $cycle, User $user, ?string $pin): int
    {
        return Cache::lock('alp-certificates:'.$cycle->id, 60)->block(5, function () use ($cycle, $user, $pin) {
            abort_unless($cycle->status === 'closed', 422, 'Certificates are issued after year-end closing.');
            $stage = $this->stage($cycle);
            abort_if($stage === null, 422, 'There is no certificate waiting for a signature.');
            abort_unless($this->canSign($cycle, $user), 403, 'These certificates are not waiting for your signature.');
            abort_unless($cycle->adviser && $cycle->coordinator && $this->cidChief(), 422, 'Assign the ALP adviser, coordinator and CID Chief first.');
            $this->workflow->verifyPinWhenConfigured($user, $pin);

            $count = DB::transaction(function () use ($cycle, $user, $stage) {
                $batch = $stage === 'adviser' ? $this->issue($cycle, $user) : $this->pending($cycle, $stage);
                foreach ($batch as $certificate) {
                    $this->signatures->sign($user, AlpCertificate::class, $certificate->id, "ALP Certificate {$certificate->certificate_no}",
                        json_encode([$certificate->certificate_no, $certificate->data]), ['stage' => self::STAGE_PREFIX.$stage]);
                    if ($stage !== 'adviser') {
                        $next = self::NEXT[$certificate->status];
                        $certificate->update(['status' => $next, 'given_on' => $next === 'approved' ? now()->toDateString() : null]);
                    }
                }
                $this->snapshots->recordApproval($cycle, self::STAGE_PREFIX.$stage, 1, 'approved', $user, "{$batch->count()} certificate(s)");
                $this->workflow->log($cycle, $user, 'certificates_signed', $cycle, ['stage' => $stage, 'count' => $batch->count()]);

                return $batch->count();
            });

            $this->notifyNext($cycle);

            return $count;
        });
    }

    public function returnBatch(AlpProgramCycle $cycle, User $user, string $reason): void
    {
        abort_unless(in_array($this->stage($cycle), ['coordinator', 'cid'], true) && $this->canSign($cycle, $user), 403, 'These certificates are not waiting for you.');
        AlpCertificate::where('alp_program_cycle_id', $cycle->id)->whereIn('status', array_keys(self::NEXT))->update(['status' => 'returned', 'updated_at' => now()]);
        $this->snapshots->recordApproval($cycle, 'alp_certificate_return', 1, 'returned', $user, $reason);
        $this->workflow->log($cycle, $user, 'certificates_returned', $cycle, ['reason' => $reason]);
        if ($cycle->adviser) {
            $this->notify($cycle->adviser, $cycle, 'Certificates returned', $reason);
        }
    }

    public function html(AlpCertificate $certificate): string
    {
        $signed = DigitalSignature::where('signable_type', AlpCertificate::class)->where('signable_id', $certificate->id)
            ->with('signer:id,electronic_signature')->orderBy('id')->get()
            ->keyBy(fn ($s) => substr((string) ($s->metadata['stage'] ?? ''), strlen(self::STAGE_PREFIX)));
        $images = $signed->map(fn ($s) => $this->signatures->getImageDataUriFromPath($s->signer?->electronic_signature))->all();

        return view('alp.forms.certificate', [
            'certificate' => $certificate,
            'data' => $certificate->data,
            'images' => $certificate->status === 'approved' ? $images : [],
        ])->render();
    }

    public function pdf(AlpCertificate $certificate): string
    {
        return $this->pdf->withLetterhead($this->html($certificate));
    }

    /** Completed members without a certificate, or whose certificate was returned. */
    private function toIssue(AlpProgramCycle $cycle): Collection
    {
        $kept = AlpCertificate::where('alp_program_cycle_id', $cycle->id)->where('status', '<>', 'returned')->pluck('alp_membership_id');

        return AlpMembership::where('alp_program_cycle_id', $cycle->id)->where('status', 'completed')->whereNotIn('id', $kept)
            ->with(['student', 'enrollment.section'])->get()
            ->sortBy(fn ($m) => $m->student?->lastname.' '.$m->student?->firstname)->values();
    }

    private function pending(AlpProgramCycle $cycle, string $stage): Collection
    {
        return AlpCertificate::where('alp_program_cycle_id', $cycle->id)->where('status', 'pending_'.$stage)->lockForUpdate()->get();
    }

    private function issue(AlpProgramCycle $cycle, User $adviser): Collection
    {
        $cycle->loadMissing(['program', 'schoolYear']);
        $prefix = 'ALP-'.$cycle->schoolYear->name.'-'.preg_replace('/^ALP-/i', '', $cycle->program->code).'-';
        $last = (int) AlpCertificate::where('certificate_no', 'like', $prefix.'%')->pluck('certificate_no')
            ->map(fn ($no) => (int) substr($no, strlen($prefix)))->max();

        return $this->toIssue($cycle)->map(function (AlpMembership $membership) use ($cycle, $adviser, $prefix, &$last) {
            $section = $membership->enrollment?->section;
            $certificate = AlpCertificate::firstOrNew(['alp_membership_id' => $membership->id]);
            $certificate->certificate_no ??= $prefix.str_pad((string) ++$last, 4, '0', STR_PAD_LEFT);
            $certificate->fill([
                'alp_program_cycle_id' => $cycle->id, 'status' => 'pending_coordinator', 'prepared_by' => $adviser->id,
                'submitted_at' => now(), 'given_on' => null,
                'data' => [
                    'student_name' => AlpNameFormatter::format($membership->student?->full_name),
                    'grade_section' => $section ? trim(($section->levelid ? 'Grade '.$section->levelid.' - ' : '').$section->sectionname) : '',
                    'club' => $cycle->program->name,
                    'school_year' => $cycle->schoolYear->name,
                    'adviser_name' => $cycle->adviser?->name,
                    'coordinator_name' => $cycle->coordinator?->name,
                    'cid_chief_name' => $this->cidChief()?->name,
                ],
            ])->save();

            return $certificate;
        });
    }

    private function notifyNext(AlpProgramCycle $cycle): void
    {
        $stage = $this->stage($cycle);
        $holder = $stage ? $this->holder($cycle, $stage) : $cycle->adviser;
        if ($holder) {
            $this->notify($holder, $cycle, $stage ? 'Certificates waiting for your signature' : 'Certificates approved and ready to download');
        }
    }

    private function notify(User $user, AlpProgramCycle $cycle, string $status, ?string $detail = null): void
    {
        try {
            NotificationService::notifyUser($user, 'ALP Completion Certificates', $cycle->program?->name ?? 'ALP', $status, route('approvals.inbox'), $detail);
        } catch (\Throwable $e) {
            logger()->warning('ALP certificate notification failed', ['cycle_id' => $cycle->id, 'error' => $e->getMessage()]);
        }
    }
}
