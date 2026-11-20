<?php

namespace App\Services\StudentSignature;

use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The student signature-setup actions (signature image, PIN, emailed-code proof, lock), shared by the Student Portal
 * controller (web session) and the AtlasGo API controller (bearer token). Blocked states are thrown as
 * SigningLockedException (423) / ProofRequiredException (409); validation problems as ValidationException (422).
 */
class StudentSignatureWorkflow
{
    public function __construct(
        private readonly StudentSignatureImageService $images,
        private readonly StudentSignatureCredentialService $creds,
    ) {}

    public function status(Student $student): array
    {
        $credential = $this->creds->credentials($student);
        $image = $this->images->current($student);

        return [
            'hasSignature' => $image !== null,
            'hasPin' => $this->creds->hasPin($student),
            'signatureUri' => $this->images->dataUri($image),
            'locked' => $credential->locked_at !== null,
            'lockedAt' => $credential->locked_at?->toIso8601String(),
            'changedAt' => $credential->credentials_changed_at?->toIso8601String(),
            'activity' => $this->creds->activityFor($student),
            'hasSchoolEmail' => trim((string) $student->student_email) !== '',
        ];
    }

    /** Set or change the PIN. Needs fresh proof; an existing PIN also needs the current PIN (unless "forgot"). */
    public function setPin(Student $student, Request $request): array
    {
        $this->guard($student, $request);
        $data = $request->validate([
            'pin' => ['required', 'digits:6', 'confirmed'],
            'pin_confirmation' => ['required'],
            'current_pin' => ['nullable', 'string'],
            'forgot' => ['nullable', 'boolean'],
        ]);
        $had = $this->creds->hasPin($student);
        if ($had && ! $request->boolean('forgot')) {
            $this->creds->assertCurrentPin($student, $data['current_pin'] ?? null);
        }

        $this->creds->setPin($student, $data['pin']);
        $this->creds->recordEvent($student, $had ? 'signature.pin_changed' : 'signature.pin_set', $request->boolean('forgot') ? ['forgot' => true] : []);

        return ['ok' => true];
    }

    /** Replace the signature image (drawn or uploaded PNG). Needs fresh proof and, when set, the current PIN. */
    public function saveSignature(Student $student, Request $request): array
    {
        $this->guard($student, $request);
        $data = $request->validate([
            'signature_base64' => ['required', 'string'],
            'source' => ['required', 'in:drawn,uploaded'],
            'current_pin' => ['nullable', 'string'],
        ]);
        $this->creds->assertCurrentPin($student, $data['current_pin'] ?? null);
        $had = $this->images->current($student) !== null;

        $image = $this->images->store($student, $data['signature_base64'], $data['source']);
        $this->creds->recordEvent($student, 'signature.image_replaced', ['first' => ! $had, 'source' => $data['source']]);

        return ['ok' => true, 'signatureUri' => $this->images->dataUri($image)];
    }

    public function removeSignature(Student $student, Request $request): array
    {
        $this->guard($student, $request);
        $data = $request->validate(['current_pin' => ['nullable', 'string']]);
        $this->creds->assertCurrentPin($student, $data['current_pin'] ?? null);

        $this->images->remove($student); // the file stays: forms signed earlier may reference it
        $this->creds->recordEvent($student, 'signature.image_removed');

        return ['ok' => true];
    }

    /** Email a one-time code to the school address. Allowed while locked (it is how a student unlocks). */
    public function sendCode(Student $student): array
    {
        $this->creds->sendEmailCode($student);

        return ['ok' => true];
    }

    public function verifyCode(Student $student, Request $request): array
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        if (! $this->creds->verifyEmailCode($student, $data['code'], $request)) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Ask for a new one.']);
        }

        return ['ok' => true];
    }

    /** The proof must postdate the lock: an older one cannot undo "This wasn't me". */
    public function unlock(Student $student, Request $request): array
    {
        if (! $this->creds->hasProofSinceLock($student, $request)) {
            throw new ProofRequiredException;
        }
        if ($this->creds->isLocked($student)) {
            $this->creds->unlock($student);
        }

        return ['ok' => true];
    }

    /** Checks a typed PIN without signing anything (the sign sheet uses it for early feedback). */
    public function verifyPin(Student $student, Request $request): array
    {
        $data = $request->validate(['pin' => ['required', 'string']]);

        return ['ok' => $this->creds->verifyPin($student, $data['pin'])];
    }

    private function guard(Student $student, Request $request): void
    {
        if ($this->creds->isLocked($student)) {
            throw new SigningLockedException;
        }
        if (! $this->creds->hasFreshProof($student, $request)) {
            throw new ProofRequiredException;
        }
    }
}
