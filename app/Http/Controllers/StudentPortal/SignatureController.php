<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * A student's Digital Signature page (signature image, signing PIN, emailed-code proof, lock) in the portal.
 * The portal SESSION — not a Laravel guard — identifies the student; the actions live in StudentSignatureWorkflow
 * (shared with the AtlasGo API).
 */
class SignatureController extends Controller
{
    public function __construct(
        private readonly StudentSignatureWorkflow $workflow,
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
        return Inertia::render('StudentPortal/Signature', $this->workflow->status($this->student()));
    }

    public function setPin(Request $request): JsonResponse
    {
        $this->denyImpersonation();

        return response()->json($this->workflow->setPin($this->student(), $request));
    }

    public function saveSignature(Request $request): JsonResponse
    {
        $this->denyImpersonation();

        return response()->json($this->workflow->saveSignature($this->student(), $request));
    }

    public function removeSignature(Request $request): JsonResponse
    {
        $this->denyImpersonation();

        return response()->json($this->workflow->removeSignature($this->student(), $request));
    }

    public function sendCode(Request $request): JsonResponse
    {
        $this->denyImpersonation();

        return response()->json($this->workflow->sendCode($this->student()));
    }

    public function verifyCode(Request $request): JsonResponse
    {
        $this->denyImpersonation();

        return response()->json($this->workflow->verifyCode($this->student(), $request));
    }

    public function unlock(Request $request): JsonResponse
    {
        $this->denyImpersonation();

        return response()->json($this->workflow->unlock($this->student(), $request));
    }

    public function verifyPin(Request $request): JsonResponse
    {
        if (session()->has('student_impersonated_by')) {
            $request->validate(['pin' => ['required', 'string']]);

            return response()->json(['ok' => false]);
        }

        return response()->json($this->workflow->verifyPin($this->student(), $request));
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
}
