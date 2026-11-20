<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpMembership;
use App\Models\Student;
use App\Services\ALP\AlpPdfService;
use App\Services\StudentSignature\ClassListSigningService;
use App\Services\StudentSignature\OfficerFormSigningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** "My ALP" in the Student Portal: the student's active ALP membership and signing their row of the class list. */
class AlpController extends Controller
{
    public function __construct(
        private readonly ClassListSigningService $classList,
        private readonly OfficerFormSigningService $officerForms,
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

        return Inertia::render('StudentPortal/Alp', $this->classList->overview($student) + [
            'officerForms' => $this->officerForms->formsFor($student),
        ]);
    }

    public function sign(Request $request, AlpMembership $membership): JsonResponse
    {
        abort_if(session()->has('student_impersonated_by'), 403);
        $data = $request->validate(['pin' => ['required', 'string']]);

        $sig = $this->classList->sign($this->student(), $membership, $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }

    /** Sign an ALP form as the cycle's President/Treasurer (DSA-24/25/26/30/34). */
    public function signForm(Request $request, string $type, int $id): JsonResponse
    {
        abort_if(session()->has('student_impersonated_by'), 403);
        $data = $request->validate(['slot' => ['required', 'in:president,treasurer'], 'pin' => ['required', 'string']]);

        $sig = $this->officerForms->sign($this->student(), $this->officerForms->findForm($type, $id), $data['slot'], $data['pin']);

        return response()->json(['ok' => true, 'signed_at' => $sig->signed_at->toIso8601String()]);
    }

    /** The form as a PDF, so the officer can read what they are about to sign. Only for forms they hold a slot on. */
    public function previewForm(AlpPdfService $pdf, string $type, int $id)
    {
        $form = $this->officerForms->findForm($type, $id);
        abort_unless($this->officerForms->listsFor($this->student(), $form), 403);

        $bytes = $form instanceof \App\Models\ALP\AlpDocument ? $pdf->document($form) : $pdf->report($form);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$form->form_code.'.pdf"']);
    }
}
