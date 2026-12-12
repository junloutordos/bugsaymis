<?php

namespace App\Services\StudentSignature;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\StudentSignatureImage;
use App\Services\ALP\AlpOfficerResolver;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The cycle's current ALP President / Treasurer signs the QMS forms where their name has a signature slot
 * (DSA-24, 25, 26, 30 and 34). A signature is bound to the form's content (FormContentSnapshot); it only prints
 * while the signer is still the current officer AND the form is unchanged since.
 */
class OfficerFormSigningService
{
    public const STAGES = ['president' => 'alp_president', 'treasurer' => 'alp_treasurer'];

    private const DOCUMENT_SLOTS = [
        'application' => ['president'],
        'constitution' => ['president'],
        'adviser_acceptance' => ['president'],
        'calendar' => ['president'],
    ];

    private const REPORT_SLOTS = ['financial' => ['treasurer', 'president'], 'activity_proposal' => ['president'], 'activity_report' => ['president']];

    private const TITLES = [
        'application' => 'Application for Accreditation',
        'constitution' => 'Constitution and By-Laws',
        'adviser_acceptance' => 'Adviser Acceptance Letter',
        'calendar' => 'Calendar of Activities',
        'financial' => 'Financial Report',
        'activity_proposal' => 'Activity Proposal',
        'activity_report' => 'Activity Report',
    ];

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly StudentSignatureImageService $images,
        private readonly StudentSignatureCredentialService $creds,
        private readonly AlpOfficerResolver $officers,
        private readonly FormContentSnapshot $snapshot,
    ) {}

    public static function key(AlpDocument|AlpReport $form): string
    {
        return ($form instanceof AlpDocument ? 'document:' : 'report:').$form->id;
    }

    /** Resolve the route's `{type}/{id}` pair; anything else is a 404. */
    public function findForm(string $type, int $id): AlpDocument|AlpReport
    {
        return match ($type) {
            'document' => AlpDocument::findOrFail($id),
            'report' => AlpReport::findOrFail($id),
            default => abort(404),
        };
    }

    /** True when the student is currently an officer with a slot on this form (the preview gate). */
    public function listsFor(Student $student, AlpDocument|AlpReport $form): bool
    {
        return collect($this->formsFor($student))->contains('key', self::key($form));
    }

    /** @return string[] the officer slots this form has. */
    public function slotsOn(AlpDocument|AlpReport $form): array
    {
        return $form instanceof AlpDocument
            ? (self::DOCUMENT_SLOTS[$form->document_type] ?? [])
            : (self::REPORT_SLOTS[$form->report_type] ?? []);
    }

    private function typeOf(AlpDocument|AlpReport $form): string
    {
        return $form instanceof AlpDocument ? $form->document_type : $form->report_type;
    }

    /** @return array<int, array<string, mixed>> every form the student may sign (or has signed) as an officer. */
    public function formsFor(Student $student): array
    {
        $setupComplete = $this->images->current($student) !== null && $this->creds->hasPin($student);
        $locked = $this->creds->isLocked($student);
        $rows = [];

        $cycles = AlpProgramCycle::whereHas('memberships', fn ($q) => $q->where('student_id', $student->id)->where('status', 'active'))
            ->where('status', '<>', 'closed')->with(['program', 'officers.membership'])->get();

        foreach ($cycles as $cycle) {
            $slots = $this->officers->slotsHeldBy($student, $cycle);
            if (! $slots) {
                continue;
            }
            $signatures = $this->signaturesFor($cycle);
            $forms = AlpDocument::where('alp_program_cycle_id', $cycle->id)->whereIn('document_type', array_keys(self::DOCUMENT_SLOTS))->orderBy('id')->get()
                ->concat(AlpReport::where('alp_program_cycle_id', $cycle->id)->whereIn('report_type', array_keys(self::REPORT_SLOTS))->orderBy('id')->get());

            foreach ($forms as $form) {
                if ($this->isUnsentActivityForm($form)) {
                    continue;
                }
                foreach (array_intersect($slots, $this->slotsOn($form)) as $slot) {
                    $entry = $signatures[self::key($form)][$slot] ?? null;
                    $status = match (true) {
                        $entry === null => 'awaiting',
                        $entry['valid'] => 'signed',
                        default => 'stale',
                    };
                    $reason = match (true) {
                        $status === 'signed' => null,
                        ! $setupComplete => 'Set up your signature and PIN first.',
                        $locked => 'Your signing is locked. Unlock it in your signature settings.',
                        $slot === 'president' && $this->awaitsTreasurer($cycle, $form) => 'Waiting for the Treasurer to sign first.',
                        default => null,
                    };
                    $rows[] = [
                        'key' => self::key($form),
                        'type' => $form instanceof AlpDocument ? 'document' : 'report',
                        'id' => $form->id,
                        'slot' => $slot,
                        'form_code' => $form->form_code,
                        'title' => self::TITLES[$this->typeOf($form)] ?? 'ALP form',
                        'program' => $cycle->program?->name,
                        'head_title' => $cycle->headOfficerTitle(),
                        'status' => $status,
                        'signed_at' => $entry && $entry['valid'] ? $entry['signed_at']->toIso8601String() : null,
                        'can_sign' => $status !== 'signed' && $reason === null,
                        'blocked_reason' => $reason,
                    ];
                }
            }
        }

        return $rows;
    }

    /** An Activity Proposal/Report the adviser has not sent yet (or has been returned): nothing for the proponent to sign. */
    private function isUnsentActivityForm(AlpDocument|AlpReport $form): bool
    {
        return $form instanceof AlpReport && $form->isActivityForm() && ! in_array($form->status, ['submitted', 'approved'], true);
    }

    /** True on a financial report whose current Treasurer has not validly signed yet. */
    private function awaitsTreasurer(AlpProgramCycle $cycle, AlpDocument|AlpReport $form): bool
    {
        if (! $form instanceof AlpReport || $form->report_type !== 'financial' || ! $this->officers->officerFor($cycle, 'treasurer')) {
            return false;
        }

        return ! ($this->signaturesFor($cycle)[self::key($form)]['treasurer']['valid'] ?? false);
    }

    /** Tell the officer whose turn it is on a report (push and email). Never blocks the action that caused it. */
    public function notifyTurn(AlpReport $report, string $slot): void
    {
        $cycle = AlpProgramCycle::with('program')->find($report->alp_program_cycle_id);
        $student = $cycle ? $this->officers->officerFor($cycle, $slot)?->membership?->student : null;
        if (! $student) {
            return;
        }
        $program = $cycle->program?->name ?? 'your ALP';
        $forms = [['title' => self::TITLES[$report->report_type] ?? 'ALP report', 'form_code' => $report->form_code, 'slot' => $slot, 'stale' => false]];
        try {
            app(\App\Services\StudentAttendance\StudentPushService::class)->send((int) $student->id, 'Report waiting for your signature', 'The '.$forms[0]['title'].' of '.$program.' needs your e-signature.', ['type' => 'alp_officer_forms']);
        } catch (\Throwable $e) {
            logger()->warning('ALP officer turn push failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
        }
        $email = trim((string) $student->student_email);
        if ($email !== '') {
            try {
                \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\AlpOfficerFormReminderMail($student, $forms, $program));
            } catch (\Throwable $e) {
                logger()->warning('ALP officer turn email failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** 403 unless the student currently holds that slot for the form's cycle and the form has it. */
    public function assertCanSign(Student $student, AlpDocument|AlpReport $form, string $slot): void
    {
        $cycle = AlpProgramCycle::find($form->alp_program_cycle_id);
        abort_unless(
            $cycle && in_array($slot, $this->slotsOn($form), true) && in_array($slot, $this->officers->slotsHeldBy($student, $cycle), true),
            403
        );

        if ($this->isUnsentActivityForm($form)) {
            throw ValidationException::withMessages(['status' => 'The adviser has not sent this form for signing yet.']);
        }
        // DSA-34 is signed Treasurer first, then the President.
        if ($slot === 'president' && $this->awaitsTreasurer($cycle, $form)) {
            throw ValidationException::withMessages(['status' => 'The ALP Treasurer signs this financial report first.']);
        }
        if ($cycle->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'This ALP cycle is closed.']);
        }
        if (! $this->images->current($student)) {
            throw ValidationException::withMessages(['signature' => 'Set up your signature first.']);
        }
        if (! $this->creds->hasPin($student)) {
            throw ValidationException::withMessages(['signature' => 'Set your signing PIN first.']);
        }
    }

    /** Idempotent while the form is unchanged since the student signed it. */
    public function sign(Student $student, AlpDocument|AlpReport $form, string $slot, string $pin): DigitalSignature
    {
        $this->assertCanSign($student, $form, $slot);
        $hash = $this->snapshot->hash($form);

        if ($existing = $this->validExisting($student, $form, $slot, $hash)) {
            return $existing;
        }

        $fail = fn (string $reason) => $this->creds->recordEvent($student, 'alp.officer_form_sign_failed', ['form' => self::key($form), 'slot' => $slot, 'reason' => $reason]);

        if ($pin === 'passkey' || $this->creds->pinAttemptsExhausted($student)) {
            $fail($pin === 'passkey' ? 'passkey_not_supported' : 'too_many_attempts');
            throw ValidationException::withMessages(['pin' => $pin === 'passkey'
                ? 'Please enter your signing PIN.'
                : 'Too many wrong PINs. Please wait about 15 minutes and try again.']);
        }
        if (! $this->creds->verifyPin($student, $pin)) {
            $locked = $this->creds->isLocked($student);
            $fail($locked ? 'locked' : 'wrong_pin');
            throw ValidationException::withMessages(['pin' => $locked
                ? 'Your digital signing is locked. Unlock it in your signature settings first.'
                : 'The signing PIN is incorrect.']);
        }

        return Cache::lock('alp-officer-sign:'.self::key($form).':'.$slot, 10)->block(5, function () use ($student, $form, $slot, $hash) {
            if ($existing = $this->validExisting($student, $form, $slot, $hash)) {
                return $existing;
            }
            $cycleId = (int) $form->alp_program_cycle_id;
            $sig = $this->signatures->signAsStudent(
                $student,
                $form::class,
                $form->id,
                (self::TITLES[$this->typeOf($form)] ?? 'ALP form').' ('.$form->form_code.')',
                $this->snapshot->canonical($form),
                [
                    'stage' => self::STAGES[$slot], 'slot' => $slot, 'cycle_id' => $cycleId,
                    'image_id' => $this->images->current($student)->id,
                    'position' => $this->officers->officerFor(AlpProgramCycle::find($cycleId), $slot)?->position,
                ],
            );
            $this->creds->recordEvent($student, 'alp.officer_form_signed', ['form' => self::key($form), 'slot' => $slot, 'cycle_id' => $cycleId]);
            if ($slot === 'treasurer' && $form instanceof AlpReport && $form->report_type === 'financial' && $form->status === 'submitted') {
                $this->notifyTurn($form, 'president');
            }
            // The proponent signs first on an activity form; the adviser is next.
            if ($slot === 'president' && $form instanceof AlpReport && $form->isActivityForm() && $form->status === 'submitted') {
                app(\App\Services\ALP\AlpReportSigningService::class)->notifyNext($form);
            }

            return $sig;
        });
    }

    private function validExisting(Student $student, AlpDocument|AlpReport $form, string $slot, string $hash): ?DigitalSignature
    {
        $latest = DigitalSignature::signedByStudents()
            ->where('signable_type', $form::class)->where('signable_id', $form->id)
            ->where('signer_id', $student->id)
            ->where('metadata->stage', self::STAGES[$slot])
            ->orderByDesc('id')->first();
        // Only the LATEST row counts (the same rule signaturesFor() applies); an older row with a matching hash
        // (content edited and then reverted) must not stop a fresh signature from being written.
        return $latest && hash_equals($hash, (string) $latest->document_hash) ? $latest : null;
    }

    /**
     * What the coordinator sees: per form and slot `signed` | `awaiting` | `stale`, or null when the form has no such
     * slot or the cycle has no current officer for it; plus how many officer signatures are in.
     *
     * @return array{forms: array<int, array<string, mixed>>, summary: array{signed: int, total: int}}
     */
    public function statusFor(AlpProgramCycle $cycle): array
    {
        $signatures = $this->signaturesFor($cycle);
        $present = [];
        foreach (AlpOfficerResolver::SLOTS as $slot) {
            $present[$slot] = $this->officers->officerFor($cycle, $slot)?->membership?->status === 'active';
        }

        $forms = AlpDocument::where('alp_program_cycle_id', $cycle->id)->whereIn('document_type', array_keys(self::DOCUMENT_SLOTS))->orderBy('id')->get()
            ->concat(AlpReport::where('alp_program_cycle_id', $cycle->id)->whereIn('report_type', array_keys(self::REPORT_SLOTS))->whereNotIn('report_type', \App\Services\ALP\AlpActivityFormService::TYPES)->orderBy('id')->get());

        $rows = [];
        $signed = $total = 0;
        foreach ($forms as $form) {
            $row = [
                'key' => self::key($form),
                'type' => $form instanceof AlpDocument ? 'document' : 'report',
                'id' => $form->id,
                'form_code' => $form->form_code,
                'title' => self::TITLES[$this->typeOf($form)] ?? 'ALP form',
                'president' => null,
                'treasurer' => null,
            ];
            foreach ($this->slotsOn($form) as $slot) {
                if (! $present[$slot]) {
                    continue;
                }
                $entry = $signatures[self::key($form)][$slot] ?? null;
                $row[$slot] = $entry === null ? 'awaiting' : ($entry['valid'] ? 'signed' : 'stale');
                $total++;
                $signed += $row[$slot] === 'signed' ? 1 : 0;
            }
            $rows[] = $row;
        }

        return ['forms' => $rows, 'summary' => ['signed' => $signed, 'total' => $total]];
    }

    /**
     * The current President/Treasurer (active members only) who still have forms to sign or re-sign, with those forms.
     *
     * @return array<int, array<int, array{title: string, form_code: ?string, slot: string, stale: bool}>> student id => forms
     */
    public function pendingByOfficer(AlpProgramCycle $cycle): array
    {
        $status = $this->statusFor($cycle);
        $pending = [];
        foreach (AlpOfficerResolver::SLOTS as $slot) {
            $membership = $this->officers->officerFor($cycle, $slot)?->membership;
            if (! $membership || $membership->status !== 'active') {
                continue;
            }
            foreach ($status['forms'] as $form) {
                if (in_array($form[$slot], ['awaiting', 'stale'], true)) {
                    $pending[(int) $membership->student_id][] = ['title' => $form['title'], 'form_code' => $form['form_code'], 'slot' => $slot, 'stale' => $form[$slot] === 'stale'];
                }
            }
        }

        return $pending;
    }

    /**
     * "document:{id}"|"report:{id}" => [slot => ['image' => ?dataUri, 'signed_at' => Carbon, 'token' => string, 'valid' => bool]]
     * for the cycle's signable forms; the latest signature per slot. One digital_signatures query.
     * Only a valid one (signer is still the current officer AND the form is unchanged) carries an image.
     */
    public function signaturesFor(AlpProgramCycle $cycle): array
    {
        $docs = AlpDocument::where('alp_program_cycle_id', $cycle->id)->whereIn('document_type', array_keys(self::DOCUMENT_SLOTS))->get();
        $reports = AlpReport::where('alp_program_cycle_id', $cycle->id)->whereIn('report_type', array_keys(self::REPORT_SLOTS))->get();
        if ($docs->isEmpty() && $reports->isEmpty()) {
            return [];
        }

        $sigs = DigitalSignature::signedByStudents()
            ->whereIn('metadata->stage', array_values(self::STAGES))
            ->where(function ($q) use ($docs, $reports) {
                if ($docs->isNotEmpty()) {
                    $q->orWhere(fn ($w) => $w->where('signable_type', AlpDocument::class)->whereIn('signable_id', $docs->pluck('id')));
                }
                if ($reports->isNotEmpty()) {
                    $q->orWhere(fn ($w) => $w->where('signable_type', AlpReport::class)->whereIn('signable_id', $reports->pluck('id')));
                }
            })->orderBy('id')->get();

        $imageIds = $sigs->map(fn ($s) => $s->metadata['image_id'] ?? null)->filter()->unique()->all();
        $imageRows = $imageIds ? StudentSignatureImage::whereIn('id', $imageIds)->get()->keyBy('id') : collect();

        $currentSigner = [];
        foreach (AlpOfficerResolver::SLOTS as $slot) {
            $currentSigner[$slot] = $this->officers->officerFor($cycle, $slot)?->membership;
        }

        $byKey = $docs->keyBy(fn ($d) => self::key($d))->union($reports->keyBy(fn ($r) => self::key($r)));
        $hashes = [];
        $map = [];
        foreach ($sigs as $sig) { // ascending id: the latest per slot wins
            $slot = array_search($sig->metadata['stage'] ?? null, self::STAGES, true);
            // A replaced officer's row is history: it never makes the new officer look "changed since you signed".
            if ($slot === false || ! $currentSigner[$slot] || (int) $currentSigner[$slot]->student_id !== (int) $sig->signer_id) {
                continue;
            }
            $key = ($sig->signable_type === AlpDocument::class ? 'document:' : 'report:').$sig->signable_id;
            $form = $byKey->get($key);
            if ($slot === false || ! $form) {
                continue;
            }
            $hashes[$key] ??= $this->snapshot->hash($form);
            $membership = $currentSigner[$slot];
            $valid = $membership && $membership->status === 'active'
                && (int) $membership->student_id === (int) $sig->signer_id
                && hash_equals($hashes[$key], (string) $sig->document_hash)
                && in_array($slot, $this->slotsOn($form), true);

            $map[$key][$slot] = [
                'image' => $valid ? $this->images->dataUri($imageRows->get($sig->metadata['image_id'] ?? 0)) : null,
                'signed_at' => $sig->signed_at,
                'token' => $sig->verification_token,
                'valid' => $valid,
            ];
        }

        return $map;
    }
}
