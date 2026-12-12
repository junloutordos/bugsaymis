<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\SnapshotService;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use App\Services\StudentSignature\FormContentSnapshot;
use App\Services\StudentSignature\OfficerFormSigningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Each ALP report is signed in the order of its own signature block, and only those signatures print on it. A staff
 * signature is bound to the report's content (FormContentSnapshot): change the figures and it has to be signed again.
 * ALP officers (students) sign through OfficerFormSigningService; staff stages wait for them.
 */
class AlpReportSigningService
{
    public const CHAINS = [
        'accomplishment' => ['adviser', 'coordinator', 'acidsa'],
        'attendance_summary' => ['adviser', 'coordinator', 'acidsa'],
        'attendance_infractions' => ['adviser', 'coordinator', 'acidsa'],
        'financial' => ['treasurer', 'president', 'adviser', 'acidsa'],
        'coordinator' => ['coordinator', 'acidsa'],
        // SWR-2026-0086/0087: the order of the printed signature blocks of PSHS-00-F-DSA-01 and DSA-06.
        'activity_proposal' => ['president', 'adviser', 'coordinator', 'cid_chief', 'accountant', 'budget_officer', 'fad_chief', 'campus_director'],
        'activity_report' => ['president', 'adviser', 'coordinator', 'acidsa'],
    ];

    /** Certificate of Availability of Fund: only a proposal that asks for money has these three stages. */
    private const FUND_STAGES = ['accountant', 'budget_officer', 'fad_chief'];

    /** Staff stages after which the preparer can no longer change the form. */
    private const LOCKING_STAGES = ['coordinator', 'acidsa', 'cid_chief', 'accountant', 'budget_officer', 'fad_chief', 'campus_director'];

    private const OFFICERS = ['treasurer', 'president'];

    private const LABELS = [
        'treasurer' => 'ALP Treasurer', 'president' => 'ALP President', 'adviser' => 'ALP Adviser',
        'coordinator' => 'ALP Coordinator', 'acidsa' => 'Assistant CID Chief for Student Affairs',
        'cid_chief' => 'CID Chief', 'accountant' => 'Accountant', 'budget_officer' => 'Budget Officer',
        'fad_chief' => 'FAD Chief', 'campus_director' => 'Campus Director',
    ];

    /** The signature block's role name for each staff stage. */
    private const PRINT_KEYS = [
        'adviser' => 'adviser', 'coordinator' => 'coordinator', 'acidsa' => 'dsa_chief',
        'cid_chief' => 'cid_chief', 'accountant' => 'accountant', 'budget_officer' => 'budget_officer', 'fad_chief' => 'fad_chief', 'campus_director' => 'campus_director',
    ];

    private const STAGE_PREFIX = 'alp_report_';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly FormContentSnapshot $snapshot,
        private readonly AlpAccessService $access,
        private readonly AlpWorkflowService $workflow,
        private readonly SnapshotService $snapshots,
    ) {}

    public function hasChain(AlpReport $report): bool
    {
        return isset(self::CHAINS[$report->report_type]);
    }

    /** The stages this report is signed through, in order. A proposal that asks for no money skips the fund certification. */
    public function chain(AlpReport $report): array
    {
        $chain = self::CHAINS[$report->report_type];
        if ($report->report_type === AlpActivityFormService::PROPOSAL && ! data_get($report->data, 'funds_required', false)) {
            $chain = array_values(array_diff($chain, self::FUND_STAGES));
        }

        return $chain;
    }

    /** The chain an editor shows before the form has been saved: nobody has signed, nobody's turn yet. */
    public function previewChain(string $type): array
    {
        return array_map(fn ($stage) => ['stage' => $stage, 'label' => self::LABELS[$stage], 'name' => null, 'user_id' => null, 'signed_at' => null, 'state' => 'waiting', 'conditional' => in_array($stage, self::FUND_STAGES, true)], self::CHAINS[$type] ?? []);
    }

    /** What the form is about, for lists and notices: an activity form's activity, otherwise the report period. */
    public static function subject(AlpReport $report): string
    {
        return $report->isActivityForm() ? ($report->activity?->title ?? ($report->data['title'] ?? $report->period)) : (string) $report->period;
    }

    public static function title(AlpReport $report): string
    {
        return $report->isActivityForm() ? AlpActivityFormService::FORMS[$report->report_type]['title'] : ucwords(str_replace('_', ' ', $report->report_type)).' Report';
    }

    /**
     * @return array<int, array{stage: string, label: string, name: ?string, user_id: ?int, signed_at: ?\Illuminate\Support\Carbon, state: string}>
     *                                                                                                                          state: signed | next | waiting
     */
    public function status(AlpReport $report): array
    {
        if (! $this->hasChain($report)) {
            return [];
        }
        $cycle = $report->cycle()->with(['adviser', 'coordinator', 'program', 'schoolYear'])->first();
        $staff = $this->validStaffSignatures($report, $cycle);
        $officers = app(OfficerFormSigningService::class);
        $officerEntries = array_intersect($this->chain($report), self::OFFICERS)
            ? ($officers->signaturesFor($cycle)[OfficerFormSigningService::key($report)] ?? [])
            : [];
        $resolver = app(AlpOfficerResolver::class);

        $pendingFound = false;

        return array_map(function (string $stage) use ($cycle, $staff, $officerEntries, $resolver, &$pendingFound) {
            if (in_array($stage, self::OFFICERS, true)) {
                $student = $resolver->officerFor($cycle, $stage)?->membership?->student;
                $name = $student?->full_name;
                $userId = null;
                $signedAt = ($officerEntries[$stage]['valid'] ?? false) ? $officerEntries[$stage]['signed_at'] : null;
            } else {
                $holder = $this->holder($cycle, $stage);
                $name = $holder?->name;
                $userId = $holder?->id;
                $signedAt = ($staff[$stage] ?? null)?->signed_at;
            }
            // Nothing after the first unsigned stage counts as someone's turn.
            $state = $signedAt && ! $pendingFound ? 'signed' : ($pendingFound ? 'waiting' : 'next');
            $pendingFound = $pendingFound || $state !== 'signed';

            return ['stage' => $stage, 'label' => self::LABELS[$stage], 'name' => $name, 'user_id' => $userId, 'signed_at' => $state === 'signed' ? $signedAt : null, 'state' => $state];
        }, $this->chain($report));
    }

    /** The stage a submitted report is waiting on, or null. */
    public function nextStage(AlpReport $report): ?array
    {
        return $report->status === 'submitted' ? collect($this->status($report))->firstWhere('state', 'next') : null;
    }

    /** Exactly the person printed on the form signs; there is no administrator bypass. */
    public function canSign(AlpReport $report, User $user): bool
    {
        $next = $this->nextStage($report);

        return (int) ($next['user_id'] ?? 0) === (int) $user->id
            || (($next['stage'] ?? null) === 'campus_director' && $this->isCampusDirector($user));
    }

    /** The Campus Director may hold more than one OCD account; whichever of them is signed in signs. */
    private function isCampusDirector(User $user): bool
    {
        return $user->status !== 'inactive' && $user->hasRole('OCD');
    }

    public function sign(AlpReport $report, User $user, ?string $pin, string $remarks = ''): void
    {
        Cache::lock('alp-report-sign:'.$report->id, 10)->block(5, function () use ($report, $user, $pin, $remarks) {
            $report->refresh();
            abort_unless($report->status === 'submitted', 422, 'Only a submitted report can be signed.');
            abort_unless($this->canSign($report, $user), 403, 'This report is not waiting for your signature.');
            $this->workflow->verifyPinWhenConfigured($user, $pin);

            $stage = $this->nextStage($report)['stage'];
            $this->signatures->sign(
                $user,
                AlpReport::class,
                $report->id,
                'ALP '.self::title($report).($report->form_code ? " ({$report->form_code})" : ''),
                $this->snapshot->canonical($report),
                ['stage' => self::STAGE_PREFIX.$stage, 'cycle_id' => $report->alp_program_cycle_id, 'period' => $report->period],
            );
            $this->snapshots->recordApproval($report, 'alp_report_'.$stage, 1, 'approved', $user, $remarks);
            $this->workflow->log($report->cycle, $user, 'report_signed', $report, ['stage' => $stage]);
            $this->settle($report, $user);
            $this->notifyNext($report, $user);
        });
    }

    /** In-app notice to the staff signer whose turn it now is. Student officers are told by their own flow. */
    public function notifyNext(AlpReport $report, ?User $actor = null): void
    {
        $report->refresh();
        $userId = $this->nextStage($report)['user_id'] ?? null;
        if (! $userId || (int) $userId === (int) $actor?->id || ! ($signer = User::find($userId))) {
            return;
        }
        $cycle = $report->cycle()->with('program:id,code,name')->first();
        NotificationService::notifyUser($signer, 'ALP Report', "{$cycle->program->code} ".self::subject($report), 'Waiting for your signature',
            $report->isActivityForm() ? route('approvals.inbox') : route('alp.cycles.show', $cycle), self::title($report));
    }

    /**
     * Once the Coordinator or the ACIDSA has signed, or the report is approved, saving over it is refused. Until then
     * the preparer may still revise it, which voids their own signature.
     */
    public function isLocked(AlpReport $report): bool
    {
        if ($report->status === 'approved') {
            return true;
        }

        return $report->status === 'submitted' && collect($this->status($report))
            ->contains(fn ($s) => $s['state'] === 'signed' && in_array($s['stage'], self::LOCKING_STAGES, true));
    }

    /** Mark approved once every stage has signed (also after an unchanged report is resubmitted). */
    public function settle(AlpReport $report, ?User $actor = null): void
    {
        $report->refresh();
        if ($report->status !== 'submitted' || ! $this->hasChain($report)) {
            return;
        }
        $stages = collect($this->status($report));
        if ($stages->every(fn ($s) => $s['state'] === 'signed')) {
            $report->update(['status' => 'approved', 'reviewed_by' => $actor?->id ?? $stages->last()['user_id'], 'approved_at' => now()]);
        }
    }

    public function returnReport(AlpReport $report, User $user, string $reason): void
    {
        abort_unless($this->canSign($report, $user), 403, 'This report is not waiting for you.');
        $report->update(['status' => 'returned']);
        $this->snapshots->recordApproval($report, 'alp_report_return', 1, 'returned', $user, $reason);
        $this->workflow->log($report->cycle, $user, 'report_returned', $report, ['reason' => $reason]);
    }

    /**
     * Staff signature images and dates for the printed report, keyed by the signature block's role names.
     *
     * @return array{images: array<string, ?string>, dates: array<string, \Illuminate\Support\Carbon>}
     */
    public function printed(AlpReport $report): array
    {
        $cycle = $report->cycle()->with(['adviser', 'coordinator', 'program', 'schoolYear'])->first();
        $images = $dates = [];
        foreach ($this->validStaffSignatures($report, $cycle) + $this->legacyApproval($report, $cycle) as $stage => $signature) {
            $images[self::PRINT_KEYS[$stage]] = $this->signatures->getImageDataUriFromPath($signature->signer?->electronic_signature);
            $dates[self::PRINT_KEYS[$stage]] = $signature->signed_at;
        }

        return compact('images', 'dates');
    }

    /** Verification QR for this report's own signatures; null while nobody has signed it. */
    public function footer(AlpReport $report): ?array
    {
        $officers = collect(app(OfficerFormSigningService::class)->signaturesFor($report->cycle)[OfficerFormSigningService::key($report)] ?? [])
            ->where('valid', true)->count();
        $count = count($this->printed($report)['dates']) + $officers;
        if ($count === 0) {
            return null;
        }
        $params = ['type' => 'alp-report', 'id' => $report->id];
        \App\Services\Signature\SignedPdfRegistry::tagDocument('alp-report', $report->id);
        // Officers are students: their names are listed only to someone holding the signed link printed on the form.
        $url = $officers > 0 ? \Illuminate\Support\Facades\URL::signedRoute('document.verify.doc', $params) : route('document.verify.doc', $params);

        return ['qr' => base64_encode(\SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(120)->margin(1)->generate($url)), 'url' => $url, 'count' => $count];
    }

    public function holder(AlpProgramCycle $cycle, string $stage): ?User
    {
        return match ($stage) {
            'adviser' => $cycle->adviser,
            'coordinator' => $cycle->coordinator,
            'acidsa' => $this->access->dsaChiefHolder(),
            'cid_chief' => $this->access->cidChiefHolder(),
            'accountant' => $this->access->positionHolder('Accountant', 'Accountant'),
            'budget_officer' => $this->access->positionHolder('Budget Officer', 'Budget Officer'),
            'fad_chief' => $this->access->divisionChiefHolder('FAD Chief'),
            'campus_director' => $this->access->campusDirector(),
            default => null,
        };
    }

    /** @return array<string, DigitalSignature> stage => its latest signature, if the right person signed this content */
    private function validStaffSignatures(AlpReport $report, AlpProgramCycle $cycle): array
    {
        $rows = DigitalSignature::where('signable_type', AlpReport::class)->where('signable_id', $report->id)
            ->where('metadata->stage', 'like', self::STAGE_PREFIX.'%')
            ->with('signer:id,electronic_signature')->orderBy('id')->get()
            ->keyBy(fn (DigitalSignature $s) => substr((string) ($s->metadata['stage'] ?? ''), strlen(self::STAGE_PREFIX)));
        if ($rows->isEmpty()) {
            return [];
        }
        $hash = $this->snapshot->hash($report->fresh());

        $valid = [];
        foreach (array_keys(self::PRINT_KEYS) as $stage) {
            $signature = $rows->get($stage);
            if ($signature && hash_equals($hash, (string) $signature->document_hash)
                && ((int) $signature->signer_id === (int) $this->holder($cycle, $stage)?->id
                    || ($stage === 'campus_director' && $signature->signer && $this->isCampusDirector($signature->signer)))) {
                $valid[$stage] = $signature;
            }
        }

        return $valid;
    }

    /** Reports approved before the signing chain carry one "report_review" signature: print it where its signer sits. */
    private function legacyApproval(AlpReport $report, AlpProgramCycle $cycle): array
    {
        if ($report->status !== 'approved') {
            return [];
        }
        $signature = DigitalSignature::where('signable_type', AlpReport::class)->where('signable_id', $report->id)
            ->where('metadata->stage', 'report_review')->with('signer:id,electronic_signature')->latest('id')->first();
        if (! $signature) {
            return [];
        }
        foreach (['coordinator', 'acidsa'] as $stage) {
            if ((int) $this->holder($cycle, $stage)?->id === (int) $signature->signer_id) {
                return [$stage => $signature];
            }
        }

        return [];
    }
}
