<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpMembership;
use App\Models\Student;
use App\Services\StudentSignature\ClassListSigningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** AtlasGo "My ALP": the student's active ALP membership and signing their row of the Official Class List. */
class StudentAlpApiController extends Controller
{
    public function __construct(private readonly ClassListSigningService $classList) {}

    private function student(Request $request): Student
    {
        $student = $request->user();
        abort_unless($student instanceof Student, 403);

        return $student;
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->classList->overview($this->student($request)));
    }

    public function sign(Request $request, AlpMembership $membership): JsonResponse
    {
        $data = $request->validate(['pin' => ['required', 'string']]);

        $sig = $this->classList->sign($this->student($request), $membership, $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }
}
