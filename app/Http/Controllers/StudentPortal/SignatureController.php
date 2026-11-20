<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * A student's Digital Signature page (signature image, signing PIN, emailed-code proof, lock) in the portal.
 * Mirrors UserSignatureController for employees. The portal session — not a Laravel guard — identifies the student.
 */
class SignatureController extends Controller
{
    public function __construct(
        private readonly StudentSignatureImageService $images,
        private readonly StudentSignatureCredentialService $creds,
    ) {}

    private function student(): Student
    {
        $pisay = session('student_pisaysystemID');
        abort_unless($pisay, 403);

        return Student::where('pisaysystemID', $pisay)->firstOrFail();
    }

    /** An Administrator viewing as a student must never change that student's signing secrets. */
    private function denyImpersonation(): void
    {
        abort_if(session()->has('student_impersonated_by'), 403);
    }

    public function show()
    {
        $student = $this->student();
        $credential = $this->creds->credentials($student);

        return Inertia::render('StudentPortal/Signature', [
            'hasSignature' => $this->images->current($student) !== null,
            'hasPin' => $this->creds->hasPin($student),
            'signatureUri' => $this->images->dataUri($this->images->current($student)),
            'locked' => $credential->locked_at !== null,
            'lockedAt' => $credential->locked_at?->toIso8601String(),
            'changedAt' => $credential->credentials_changed_at?->toIso8601String(),
            'activity' => $this->creds->activityFor($student),
            'hasSchoolEmail' => trim((string) $student->student_email) !== '',
        ]);
    }

    /** Set or change the PIN. Needs fresh proof; an existing PIN also needs the current PIN (unless "forgot"). */
    public function setPin(Request $request): JsonResponse
    {
        $this->denyImpersonation();
        $student = $this->student();
        if ($blocked = $this->guard($request, $student)) {
            return $blocked;
        }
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

        return response()->json(['ok' => true]);
    }

    /** Replace the signature image (drawn or uploaded PNG). Needs fresh proof and, when set, the current PIN. */
    public function saveSignature(Request $request): JsonResponse
    {
        $this->denyImpersonation();
        $student = $this->student();
        if ($blocked = $this->guard($request, $student)) {
            return $blocked;
        }
        $data = $request->validate([
            'signature_base64' => ['required', 'string'],
            'source' => ['required', 'in:drawn,uploaded'],
            'current_pin' => ['nullable', 'string'],
        ]);
        $this->creds->assertCurrentPin($student, $data['current_pin'] ?? null);
        $had = $this->images->current($student) !== null;

        $image = $this->images->store($student, $data['signature_base64'], $data['source']);
        $this->creds->recordEvent($student, 'signature.image_replaced', ['first' => ! $had, 'source' => $data['source']]);

        return response()->json(['ok' => true, 'signatureUri' => $this->images->dataUri($image)]);
    }

    public function removeSignature(Request $request): JsonResponse
    {
        $this->denyImpersonation();
        $student = $this->student();
        if ($blocked = $this->guard($request, $student)) {
            return $blocked;
        }
        $data = $request->validate(['current_pin' => ['nullable', 'string']]);
        $this->creds->assertCurrentPin($student, $data['current_pin'] ?? null);

        $this->images->remove($student); // the file stays: forms signed earlier may reference it
        $this->creds->recordEvent($student, 'signature.image_removed');

        return response()->json(['ok' => true]);
    }

    /** Email a one-time code to the school address. Allowed while locked (it is how a student unlocks). */
    public function sendCode(Request $request): JsonResponse
    {
        $this->denyImpersonation();
        $this->creds->sendEmailCode($this->student());

        return response()->json(['ok' => true]);
    }

    public function verifyCode(Request $request): JsonResponse
    {
        $this->denyImpersonation();
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        if (! $this->creds->verifyEmailCode($this->student(), $data['code'], $request)) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Ask for a new one.']);
        }

        return response()->json(['ok' => true]);
    }

    public function unlock(Request $request): JsonResponse
    {
        $this->denyImpersonation();
        $student = $this->student();
        // The proof must postdate the lock: an older one cannot undo "This wasn't me".
        if (! $this->creds->hasProofSinceLock($student, $request)) {
            return response()->json(['proof_required' => 'email', 'message' => 'Enter the code we email you to continue.'], 409);
        }
        if ($this->creds->isLocked($student)) {
            $this->creds->unlock($student);
        }

        return response()->json(['ok' => true]);
    }

    /** Checks a typed PIN without signing anything (the sign sheet uses it for early feedback). */
    public function verifyPin(Request $request): JsonResponse
    {
        $data = $request->validate(['pin' => ['required', 'string']]);
        if (session()->has('student_impersonated_by')) {
            return response()->json(['ok' => false]);
        }

        return response()->json(['ok' => $this->creds->verifyPin($this->student(), $data['pin'])]);
    }

    /** "This wasn't me" link from the change notice: signed + expiring, works signed out. */
    public function lockViaLink(Request $request, int $student)
    {
        $this->creds->lock(Student::findOrFail($student));

        $message = 'Your digital signing is locked. Sign in to the Student Portal and unlock it after verifying it is you.';

        return session()->has('student_pisaysystemID')
            ? redirect()->route('student-portal.signature')->with('success', $message)
            : redirect()->route('student-portal.login')->with('success', $message);
    }

    private function guard(Request $request, Student $student): ?JsonResponse
    {
        if ($this->creds->isLocked($student)) {
            return response()->json(['locked' => true, 'message' => 'Your signing is locked. Unlock it first.'], 423);
        }

        return $this->proofRequired($request, $student);
    }

    private function proofRequired(Request $request, Student $student): ?JsonResponse
    {
        if ($this->creds->hasFreshProof($student, $request)) {
            return null;
        }

        return response()->json(['proof_required' => 'email', 'message' => 'Enter the code we email you to continue.'], 409);
    }
}
