<?php

namespace App\Services\ALP;

use App\Mail\AlpAnecdotalParentMail;
use App\Models\ALP\AlpAnecdotalReport;
use App\Models\ALP\AlpProgramCycle;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\Correspondence\CorrespondenceService;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use App\Services\SnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PSHS-00-F-CID-16 anecdotal report for an ALP member (SWR-2026-0067): draft → adviser signs and it goes to the
 * parents → the parent/guardian signs by typed name on a personal link (with a date-of-birth check) → the CID Chief
 * notes it, with optional remarks. Once sent the text is frozen; changing it means withdrawing or returning it, which
 * clears the signatures.
 */
class AlpAnecdotalService
{
    public const QUARTERS = ['1st Quarter', '2nd Quarter', '3rd Quarter', '4th Quarter'];

    public const MAX_FAILED_ATTEMPTS = 5;

    public const LINK_DAYS = 30;

    public const EDITABLE = ['draft', 'returned'];

    private const CLEARED = [
        'adviser_signed_at' => null, 'token_hash' => null, 'token_expires_at' => null, 'failed_attempts' => 0,
        'parent_name' => null, 'parent_relationship' => null, 'parent_signed_at' => null, 'parent_ip' => null,
    ];

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly AlpWorkflowService $workflow,
        private readonly AlpCertificateService $certificates,
        private readonly CorrespondenceService $parents,
        private readonly SnapshotService $snapshots,
    ) {}

    /** Create or edit; with $send the adviser signs and the parents are emailed. */
    public function save(AlpProgramCycle $cycle, User $user, array $data, bool $send, ?string $pin): AlpAnecdotalReport
    {
        abort_unless((int) $cycle->adviser_id === (int) $user->id, 403, 'Only the ALP adviser writes anecdotal reports.');
        $membership = $cycle->memberships()->findOrFail($data['alp_membership_id']);

        $report = empty($data['id']) ? new AlpAnecdotalReport(['status' => 'draft'])
            : AlpAnecdotalReport::where('alp_program_cycle_id', $cycle->id)->findOrFail($data['id']);
        abort_unless(in_array($report->status, self::EDITABLE, true), 422, 'This report has been sent. Withdraw it before editing.');

        $emails = [];
        if ($send) {
            $emails = $this->parentEmails((int) $membership->student_id);
            $this->workflow->verifyPinWhenConfigured($user, $pin);
        }

        $report->fill([
            'alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id, 'quarter' => $data['quarter'],
            'narrative' => $data['narrative'], 'prepared_by' => $user->id, 'status' => 'draft',
        ] + self::CLEARED)->save();

        if ($send) {
            DB::transaction(function () use ($report, $user) {
                $report->update(['status' => 'awaiting_parent', 'adviser_signed_at' => now()]);
                $this->sign($report, $user, 'adviser');
            });
            $this->email($report, $emails);
        }
        $this->workflow->log($cycle, $user, $send ? 'anecdotal_sent' : 'anecdotal_saved', $report);

        return $report;
    }

    /** A fresh link (the previous one stops working). */
    public function resend(AlpAnecdotalReport $report, User $user): void
    {
        abort_unless((int) $report->cycle->adviser_id === (int) $user->id, 403);
        abort_unless($report->status === 'awaiting_parent', 422, 'This report is not waiting for a parent.');
        $this->email($report, $this->parentEmails((int) $report->membership->student_id));
    }

    public function withdraw(AlpAnecdotalReport $report, User $user): void
    {
        abort_unless((int) $report->cycle->adviser_id === (int) $user->id, 403);
        abort_unless(in_array($report->status, ['awaiting_parent', 'awaiting_cid'], true), 422, 'There is nothing to withdraw.');
        $report->update(['status' => 'draft'] + self::CLEARED);
        $this->workflow->log($report->cycle, $user, 'anecdotal_withdrawn', $report);
    }

    public function findByToken(string $token): ?AlpAnecdotalReport
    {
        $report = AlpAnecdotalReport::where('token_hash', hash('sha256', $token))->with(['membership.student', 'cycle.program', 'cycle.schoolYear', 'cycle.adviser'])->first();

        return $report && $report->token_expires_at?->isFuture() && $report->failed_attempts < self::MAX_FAILED_ATTEMPTS ? $report : null;
    }

    public function parentSign(AlpAnecdotalReport $report, string $name, string $relationship, ?string $ip): void
    {
        $signed = AlpAnecdotalReport::whereKey($report->id)->where('status', 'awaiting_parent')->update([
            'status' => 'awaiting_cid', 'parent_name' => $name, 'parent_relationship' => $relationship,
            'parent_signed_at' => now(), 'parent_ip' => $ip, 'updated_at' => now(),
        ]);
        if (! $signed) {
            return;
        }
        $this->notify($report->cycle->adviser, $report, 'Signed by the parent/guardian');
        $this->notify($this->certificates->cidChief(), $report, 'Waiting for the CID Chief');
    }

    public function canNote(AlpAnecdotalReport $report, User $user): bool
    {
        return $report->status === 'awaiting_cid' && (int) $this->certificates->cidChief()?->id === (int) $user->id;
    }

    public function note(AlpAnecdotalReport $report, User $user, ?string $pin, ?string $remarks): void
    {
        abort_unless($this->canNote($report, $user), 403, 'This report is not waiting for your signature.');
        $this->workflow->verifyPinWhenConfigured($user, $pin);
        $remarks = Str::limit(trim((string) $remarks), 1000, '') ?: null;
        DB::transaction(function () use ($report, $user, $remarks) {
            $report->update(['status' => 'noted', 'cid_remarks' => $remarks, 'noted_at' => now(), 'token_hash' => null]);
            $this->sign($report, $user, 'cid');
            $this->snapshots->recordApproval($report, 'alp_anecdotal_cid', 1, 'approved', $user, $remarks ?? '');
        });
        $this->workflow->log($report->cycle, $user, 'anecdotal_noted', $report);
        $this->notify($report->cycle->adviser, $report, 'Noted by the CID Chief');
    }

    public function returnReport(AlpAnecdotalReport $report, User $user, string $reason): void
    {
        abort_unless($this->canNote($report, $user), 403, 'This report is not waiting for you.');
        $report->update(['status' => 'returned'] + self::CLEARED);
        $this->snapshots->recordApproval($report, 'alp_anecdotal_return', 1, 'returned', $user, $reason);
        $this->workflow->log($report->cycle, $user, 'anecdotal_returned', $report, ['reason' => $reason]);
        $this->notify($report->cycle->adviser, $report, 'Returned for revision', $reason);
    }

    /** Rows for the club's tab. */
    public function listFor(AlpProgramCycle $cycle): array
    {
        return AlpAnecdotalReport::where('alp_program_cycle_id', $cycle->id)->with('membership.student')->latest('id')->get()
            ->map(fn (AlpAnecdotalReport $r) => [
                'id' => $r->id, 'alp_membership_id' => $r->alp_membership_id, 'quarter' => $r->quarter, 'narrative' => $r->narrative,
                'status' => $r->status, 'name' => $r->membership?->student?->full_name, 'parent_name' => $r->parent_name,
                'cid_remarks' => $r->cid_remarks,
            ])->all();
    }

    public function html(AlpAnecdotalReport $report): string
    {
        $report->loadMissing(['membership.student', 'cycle.program', 'cycle.schoolYear', 'cycle.adviser']);
        $signed = DigitalSignature::where('signable_type', AlpAnecdotalReport::class)->where('signable_id', $report->id)
            ->with('signer:id,name,electronic_signature')->orderBy('id')->get()->keyBy(fn ($s) => $s->metadata['stage'] ?? '');
        $image = fn (string $stage, $current) => $current && $signed->has($stage)
            ? $this->signatures->getImageDataUriFromPath($signed[$stage]->signer?->electronic_signature) : null;

        return view('alp.forms.anecdotal-cid16', [
            'report' => $report,
            'adviserImage' => $image('adviser', $report->adviser_signed_at),
            'cidImage' => $image('cid', $report->noted_at),
            'cidName' => ($report->noted_at ? $signed->get('cid')?->signer?->name : null) ?? $this->certificates->cidChief()?->name,
        ])->render();
    }

    private function sign(AlpAnecdotalReport $report, User $user, string $stage): void
    {
        $this->signatures->sign($user, AlpAnecdotalReport::class, $report->id, 'ALP Anecdotal Report (PSHS-00-F-CID-16)',
            json_encode([$report->id, $report->alp_membership_id, $report->quarter, $report->narrative]), ['stage' => $stage]);
    }

    /** @return string[] valid parent/guardian addresses; refuses when the parent could not receive or open the link */
    private function parentEmails(int $studentId): array
    {
        $emails = collect($this->parents->candidates($studentId))->where('status', 'ok')->pluck('email')->all();
        if (! $emails) {
            throw ValidationException::withMessages(['send' => 'No valid parent/guardian email is on this scholar\'s record. Ask the Records Office to update it.']);
        }
        if (! $this->parents->studentBirthday($studentId)) {
            throw ValidationException::withMessages(['send' => 'This scholar has no valid birthday on record, so a parent could not open the report. Update the record first.']);
        }

        return $emails;
    }

    private function email(AlpAnecdotalReport $report, array $emails): void
    {
        $token = Str::random(48);
        $report->update(['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDays(self::LINK_DAYS), 'failed_attempts' => 0]);
        $report->loadMissing('cycle.program');
        $failed = 0;
        foreach ($emails as $email) {
            try {
                Mail::to($email)->send(new AlpAnecdotalParentMail(route('alp.anecdotal.parent.show', $token), $report->cycle->program->name, $report->token_expires_at->format('F j, Y')));
            } catch (\Throwable $e) {
                $failed++;
                logger()->warning('ALP anecdotal parent email failed', ['report_id' => $report->id, 'error' => $e->getMessage()]);
            }
        }
        if ($failed === count($emails)) {
            throw ValidationException::withMessages(['send' => 'The report is signed, but the email could not be sent. Use "Email parent again".']);
        }
    }

    private function notify(?User $user, AlpAnecdotalReport $report, string $status, ?string $detail = null): void
    {
        if (! $user) {
            return;
        }
        try {
            NotificationService::notifyUser($user, 'ALP Anecdotal Report', $report->membership?->student?->full_name ?? 'Scholar', $status, route('approvals.inbox'), $detail);
        } catch (\Throwable $e) {
            logger()->warning('ALP anecdotal notification failed', ['report_id' => $report->id, 'error' => $e->getMessage()]);
        }
    }
}
