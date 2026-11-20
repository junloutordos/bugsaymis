<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\StudentSignature\StudentSignatureWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AtlasGo: a student's signature image, signing PIN, emailed-code proof and lock. Same actions, JSON shapes and
 * status codes (409 proof required, 423 locked, 422 validation) as the Student Portal — see StudentSignatureWorkflow.
 * The Sanctum token IS the student (EnsureStudentPrincipal guards the group); the proof is bound to that token.
 */
class StudentSignatureApiController extends Controller
{
    public function __construct(private readonly StudentSignatureWorkflow $workflow) {}

    private function student(Request $request): Student
    {
        $student = $request->user();
        abort_unless($student instanceof Student, 403);

        return $student;
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json($this->workflow->status($this->student($request)));
    }

    public function saveSignature(Request $request): JsonResponse
    {
        return response()->json($this->workflow->saveSignature($this->student($request), $request));
    }

    public function removeSignature(Request $request): JsonResponse
    {
        return response()->json($this->workflow->removeSignature($this->student($request), $request));
    }

    public function setPin(Request $request): JsonResponse
    {
        return response()->json($this->workflow->setPin($this->student($request), $request));
    }

    public function sendCode(Request $request): JsonResponse
    {
        return response()->json($this->workflow->sendCode($this->student($request)));
    }

    public function verifyCode(Request $request): JsonResponse
    {
        return response()->json($this->workflow->verifyCode($this->student($request), $request));
    }

    public function unlock(Request $request): JsonResponse
    {
        return response()->json($this->workflow->unlock($this->student($request), $request));
    }

    public function verifyPin(Request $request): JsonResponse
    {
        return response()->json($this->workflow->verifyPin($this->student($request), $request));
    }
}
