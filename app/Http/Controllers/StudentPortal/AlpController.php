<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpNoticeFile;
use App\Services\ALP\AlpFileService;
use App\Services\ALP\AlpNoticeService;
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
        private readonly AlpNoticeService $notices,
        private readonly AlpFileService $files,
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
        $notices = $this->notices->forStudent($student);
        $unread = $this->notices->unreadIds($student, $notices);

        return Inertia::render('StudentPortal/Alp', $this->classList->overview($student) + [
            'officerForms' => $this->officerForms->formsFor($student),
            'notices' => $notices->map(fn (AlpNotice $n) => $this->notices->present($n, 'student-portal.alp.notices.file') + ['unread' => in_array($n->id, $unread, true)])->values()->all(),
            'unreadNotices' => count($unread),
            'certificates' => \App\Models\ALP\AlpCertificate::where('status', 'approved')
                ->whereHas('membership', fn ($q) => $q->where('student_id', $student->id))->latest('id')->get()
                ->map(fn ($c) => ['id' => $c->id, 'certificate_no' => $c->certificate_no, 'club' => $c->data['club'], 'school_year' => $c->data['school_year']])->all(),
        ]);
    }

    /** The student's own approved ALP completion certificate. */
    public function certificate(\App\Models\ALP\AlpCertificate $certificate, \App\Services\ALP\AlpCertificateService $certificates)
    {
        abort_unless($certificate->status === 'approved' && (int) $certificate->membership?->student_id === (int) $this->student()->id, 404);

        return response($certificates->pdf($certificate), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$certificate->certificate_no.'.pdf"']);
    }

    /** A memo attached to a notice of the student's own club; opening it marks the notice read. */
    public function noticeFile(AlpNotice $notice, AlpNoticeFile $file)
    {
        $student = $this->student();
        abort_unless($this->notices->visibleToStudent($notice, $student) && (int) $file->alp_notice_id === (int) $notice->id && ! $file->removed_at, 404);
        $this->notices->markRead($notice, $student);

        return $this->files->stream($file->file_id);
    }

    public function noticeRead(AlpNotice $notice): JsonResponse
    {
        $student = $this->student();
        abort_unless($this->notices->visibleToStudent($notice, $student), 404);
        $this->notices->markRead($notice, $student);

        return response()->json(['ok' => true]);
    }

    public function noticesReadAll(): JsonResponse
    {
        $this->notices->markAllRead($this->student());

        return response()->json(['ok' => true]);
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
