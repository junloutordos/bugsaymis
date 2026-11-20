<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpMembership;
use App\Models\Student;
use App\Services\StudentSignature\ClassListSigningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** "My ALP" in the Student Portal: the student's active ALP membership and signing their row of the class list. */
class AlpController extends Controller
{
    public function __construct(private readonly ClassListSigningService $classList) {}

    private function student(): Student
    {
        $pisay = session('student_pisaysystemID');
        abort_unless($pisay, 403);

        return Student::where('pisaysystemID', $pisay)->firstOrFail();
    }

    public function index()
    {
        return Inertia::render('StudentPortal/Alp', $this->classList->overview($this->student()));
    }

    public function sign(Request $request, AlpMembership $membership): JsonResponse
    {
        abort_if(session()->has('student_impersonated_by'), 403);
        $data = $request->validate(['pin' => ['required', 'string']]);

        $sig = $this->classList->sign($this->student(), $membership, $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }
}
