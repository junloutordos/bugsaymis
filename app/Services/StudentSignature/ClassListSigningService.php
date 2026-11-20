<?php

namespace App\Services\StudentSignature;

use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpProgramCycle;
use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\StudentSignatureImage;
use App\Services\ALP\AlpNameFormatter;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * A student signs their own row of the ALP Official Class List (PSHS-00-F-DSA-29).
 * One DigitalSignature per membership, recorded with signer_type = Student; the form later shows the
 * signature image the student had AT SIGNING TIME (metadata.image_id), never their current one.
 */
class ClassListSigningService
{
    public const STAGE = 'class_list_member';
    public const FORM = 'PSHS-00-F-DSA-29-Ver02-Rev0';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly StudentSignatureImageService $images,
        private readonly StudentSignatureCredentialService $creds,
    ) {}

    /** Canonical JSON of what the student is signing (sorted keys), hashed by signAsStudent(). */
    public function canonicalContent(AlpMembership $m): string
    {
        $m->loadMissing(['student', 'cycle.program', 'cycle.schoolYear', 'enrollment.section']);
        $payload = [
            'form' => self::FORM,
            'cycle_id' => $m->alp_program_cycle_id,
            'program' => $m->cycle?->program?->name,
            'school_year' => $m->cycle?->schoolYear?->name,
            'student_id' => $m->student_id,
            'name' => AlpNameFormatter::format($m->student?->full_name),
            'grade_section' => trim(($m->enrollment?->grade_level ?? '').' - '.($m->enrollment?->section?->sectionname ?? ''), ' -'),
            'joined_at' => $m->joined_at?->toDateString(),
        ];
        ksort($payload);

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function contentHash(AlpMembership $m): string
    {
        return hash('sha256', $this->canonicalContent($m));
    }

    /** Signing is only for the student's own, active membership, with a saved signature and PIN. */
    public function assertCanSign(Student $student, AlpMembership $m): void
    {
        abort_unless((int) $m->student_id === (int) $student->id, 403);

        if ($m->status !== 'active') {
            throw ValidationException::withMessages(['status' => 'You can only sign while you are an active member of this ALP.']);
        }
        if (! $this->images->current($student)) {
            throw ValidationException::withMessages(['signature' => 'Set up your signature first.']);
        }
        if (! $this->creds->hasPin($student)) {
            throw ValidationException::withMessages(['signature' => 'Set your signing PIN first.']);
        }
    }

    /** Idempotent: a membership already signed by this student returns its signature without asking for the PIN. */
    public function sign(Student $student, AlpMembership $m, string $pin): DigitalSignature
    {
        abort_unless((int) $m->student_id === (int) $student->id, 403);

        if ($existing = $this->existing($student, $m)) {
            return $existing;
        }

        $this->assertCanSign($student, $m);

        if ($this->creds->pinAttemptsExhausted($student)) {
            $this->creds->recordEvent($student, 'alp.class_list_sign_failed', ['cycle_id' => $m->alp_program_cycle_id, 'reason' => 'too_many_attempts']);
            throw ValidationException::withMessages(['pin' => 'Too many wrong PINs. Please wait about 15 minutes and try again.']);
        }
        if (! $this->creds->verifyPin($student, $pin)) {
            $this->creds->recordEvent($student, 'alp.class_list_sign_failed', ['cycle_id' => $m->alp_program_cycle_id, 'reason' => $this->creds->isLocked($student) ? 'locked' : 'wrong_pin']);
            throw ValidationException::withMessages([
                'pin' => $this->creds->isLocked($student)
                    ? 'Your digital signing is locked. Unlock it in your signature settings first.'
                    : 'The signing PIN is incorrect.',
            ]);
        }

        // Serialise double taps / two devices: the second caller finds the first one's signature and returns it.
        return Cache::lock('alp-class-list-sign:'.$m->id, 10)->block(5, function () use ($student, $m) {
            if ($existing = $this->existing($student, $m)) {
                return $existing;
            }
            $sig = $this->signatures->signAsStudent(
                $student,
                AlpMembership::class,
                $m->id,
                'Official Class List ('.self::FORM.')',
                $this->canonicalContent($m),
                ['stage' => self::STAGE, 'cycle_id' => $m->alp_program_cycle_id, 'image_id' => $this->images->current($student)->id],
            );
            $this->creds->recordEvent($student, 'alp.class_list_signed', ['cycle_id' => $m->alp_program_cycle_id]);

            return $sig;
        });
    }

    /**
     * Everything the "My ALP" screens (web and AtlasGo) need: the student's active memberships with their signing
     * state, whether signature + PIN are set up, and whether signing is locked.
     *
     * @return array{memberships: array<int, array<string, mixed>>, setupComplete: bool, locked: bool}
     */
    public function overview(Student $student): array
    {
        $setupComplete = $this->images->current($student) !== null && $this->creds->hasPin($student);
        $locked = $this->creds->isLocked($student);

        $memberships = AlpMembership::where('student_id', $student->id)->where('status', 'active')
            ->with(['cycle.program', 'cycle.adviser', 'cycle.schoolYear'])->orderByDesc('id')->get()
            ->map(function (AlpMembership $m) use ($student, $setupComplete, $locked) {
                $sig = $this->existing($student, $m);
                $reason = match (true) {
                    $sig !== null => null,
                    ! $setupComplete => 'Set up your signature and PIN first.',
                    $locked => 'Your signing is locked. Unlock it in your signature settings.',
                    default => null,
                };

                return [
                    'id' => $m->id,
                    'program' => $m->cycle?->program?->name,
                    'cycle_status' => $m->cycle?->status,
                    'school_year' => $m->cycle?->schoolYear?->name,
                    'adviser' => AlpNameFormatter::format($m->cycle?->adviser?->name, $m->cycle?->adviser),
                    'joined_at' => $m->joined_at?->toDateString(),
                    'signed' => $sig !== null,
                    'signed_at' => $sig?->signed_at?->toIso8601String(),
                    'can_sign' => $sig === null && $reason === null,
                    'blocked_reason' => $reason,
                ];
            })->values()->all();

        return ['memberships' => $memberships, 'setupComplete' => $setupComplete, 'locked' => $locked];
    }

    public function existing(Student $student, AlpMembership $m): ?DigitalSignature
    {
        return DigitalSignature::signedByStudents()
            ->where('signable_type', AlpMembership::class)
            ->where('signable_id', $m->id)
            ->where('signer_id', $student->id)
            ->where('metadata->stage', self::STAGE)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * membership id => ['image' => data URI of the image used when signing, 'signed_at' => Carbon, 'token' => verification token]
     * for every ACTIVE member who signed. One signature query for the whole cycle.
     *
     * @return array<int, array{image: ?string, signed_at: \Carbon\Carbon, token: string}>
     */
    public function signedMap(AlpProgramCycle $cycle): array
    {
        $sigs = $this->signatureRows($cycle)->get();
        $imageIds = $sigs->map(fn ($s) => $s->metadata['image_id'] ?? null)->filter()->unique()->all();
        $imageRows = $imageIds ? StudentSignatureImage::whereIn('id', $imageIds)->get()->keyBy('id') : collect();

        $map = [];
        foreach ($sigs->sortBy('id') as $sig) { // the latest signature per membership wins
            $image = $imageRows->get($sig->metadata['image_id'] ?? 0);
            $map[(int) $sig->signable_id] = [
                'image' => $this->images->dataUri($image),
                'signed_at' => $sig->signed_at,
                'token' => $sig->verification_token,
            ];
        }

        return $map;
    }

    /** @return array{signed:int,total:int,unsigned_membership_ids:int[]} */
    public function progress(AlpProgramCycle $cycle): array
    {
        $activeIds = $cycle->memberships()->where('status', 'active')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $signedIds = $this->signatureRows($cycle)->pluck('signable_id')->map(fn ($id) => (int) $id)->unique()->all();
        $unsigned = array_values(array_diff($activeIds, $signedIds));

        return ['signed' => count($activeIds) - count($unsigned), 'total' => count($activeIds), 'unsigned_membership_ids' => $unsigned];
    }

    /** @return array<int, \Carbon\Carbon> membership id => when the student signed (active members only) */
    public function signedDates(AlpProgramCycle $cycle): array
    {
        $dates = [];
        foreach ($this->signatureRows($cycle)->orderBy('id')->get(['signable_id', 'signed_at']) as $row) {
            $dates[(int) $row->signable_id] = $row->signed_at;
        }

        return $dates;
    }

    private function signatureRows(AlpProgramCycle $cycle)
    {
        return DigitalSignature::signedByStudents()
            ->where('signable_type', AlpMembership::class)
            ->whereIn('signable_id', $cycle->memberships()->where('status', 'active')->select('id'))
            ->where('metadata->stage', self::STAGE);
    }
}
