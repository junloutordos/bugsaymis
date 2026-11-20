<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpMembership;
use App\Models\Student;
use App\Models\ALP\AlpDocument;
use App\Services\ALP\AlpPdfService;
use App\Services\StudentSignature\ClassListSigningService;
use App\Services\StudentSignature\OfficerFormSigningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** AtlasGo "My ALP": the student's active ALP membership and signing their row of the Official Class List. */
class StudentAlpApiController extends Controller
{
    public function __construct(
        private readonly ClassListSigningService $classList,
        private readonly OfficerFormSigningService $officerForms,
    ) {}

    private function student(Request $request): Student
    {
        $student = $request->user();
        abort_unless($student instanceof Student, 403);

        return $student;
    }

    public function index(Request $request): JsonResponse
    {
        $student = $this->student($request);

        return response()->json($this->classList->overview($student) + ['officer_forms' => $this->officerForms->formsFor($student)]);
    }

    public function sign(Request $request, AlpMembership $membership): JsonResponse
    {
        $data = $request->validate(['pin' => ['required', 'string']]);

        $sig = $this->classList->sign($this->student($request), $membership, $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }

    /** Sign an ALP form as the cycle's President/Treasurer (DSA-24/25/26/30/34). */
    public function signForm(Request $request, string $type, int $id): JsonResponse
    {
        $student = $this->student($request);
        $data = $request->validate(['slot' => ['required', 'in:president,treasurer'], 'pin' => ['required', 'string']]);

        $sig = $this->officerForms->sign($student, $this->officerForms->findForm($type, $id), $data['slot'], $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }

    /** The form as a PDF so the officer can read it before signing; only forms they hold a slot on. */
    public function previewForm(Request $request, AlpPdfService $pdf, string $type, int $id)
    {
        $student = $this->student($request);
        $form = $this->officerForms->findForm($type, $id);
        abort_unless($this->officerForms->listsFor($student, $form), 403);

        $bytes = $form instanceof AlpDocument ? $pdf->document($form) : $pdf->report($form);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$form->form_code.'.pdf"']);
    }
}
