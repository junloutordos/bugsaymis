<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpMembership;
use App\Models\Student;
use App\Services\ALP\AlpNameFormatter;
use App\Services\StudentSignature\ClassListSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** "My ALP" in the Student Portal: the student's active ALP membership and signing their row of the class list. */
class AlpController extends Controller
{
    public function __construct(
        private readonly ClassListSigningService $classList,
        private readonly StudentSignatureCredentialService $creds,
        private readonly StudentSignatureImageService $images,
    ) {}

    private function student(): Student
    {
        $pisay = session('student_pisaysystemID');
        abort_unless($pisay, 403);

        return Student::where('pisaysystemID', $pisay)->firstOrFail();
    }

    public function index()
    {
        $student = $this->student();
        $setupComplete = $this->images->current($student) !== null && $this->creds->hasPin($student);
        $locked = $this->creds->isLocked($student);

        $memberships = AlpMembership::where('student_id', $student->id)->where('status', 'active')
            ->with(['cycle.program', 'cycle.adviser', 'cycle.schoolYear'])->orderByDesc('id')->get()
            ->map(function (AlpMembership $m) use ($student, $setupComplete, $locked) {
                $sig = $this->classList->existing($student, $m);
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
            })->values();

        return Inertia::render('StudentPortal/Alp', [
            'memberships' => $memberships,
            'setupComplete' => $setupComplete,
            'locked' => $locked,
        ]);
    }

    public function sign(Request $request, AlpMembership $membership): JsonResponse
    {
        abort_if(session()->has('student_impersonated_by'), 403);
        $data = $request->validate(['pin' => ['required', 'string']]);

        $sig = $this->classList->sign($this->student(), $membership, $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }
}
