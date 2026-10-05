<?php

namespace App\Http\Controllers\Administration;

use App\Http\Controllers\Controller;
use App\Models\Administration\CoaCertificate;
use App\Models\Administration\CoaVisit;
use App\Services\CertificateOfAppearanceService;
use App\Services\CoaRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class CoaRequestController extends Controller
{
    public function __construct(
        private CoaRequestService $requests,
        private CertificateOfAppearanceService $coaSvc,
    ) {}

    public function index(Request $request): Response
    {
        $requests = CoaVisit::employeeRequests()
            ->where('created_by', $request->user()->id)
            ->with(['certificates', 'decider:id,name'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (CoaVisit $v) => [
                'id'               => $v->id,
                'purpose'          => $v->purpose,
                'office_visited'   => $v->office_visited,
                'date_from'        => $v->date_from?->format('Y-m-d'),
                'date_to'          => $v->date_to?->format('Y-m-d'),
                'remarks'          => $v->remarks,
                'status'           => $v->status,
                'filed_at'         => $v->created_at?->toIso8601String(),
                'decided_at'       => $v->decided_at?->toIso8601String(),
                'decided_by'       => $v->decider?->name,
                'decision_remarks' => $v->decision_remarks,
                'certificates'     => $v->certificates->map(fn ($c) => [
                    'id'             => $c->id,
                    'visitor_name'   => $c->visitor_name,
                    'organization'   => $c->organization,
                    'position'       => $c->position,
                    'email'          => $c->email,
                    'control_number' => $c->control_number,
                ])->all(),
            ]);

        return Inertia::render('Administration/COA/MyRequests', ['requests' => $requests]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'purpose'                 => 'required|string|max:500',
            'office_visited'          => 'nullable|string|max:255',
            'date_from'               => 'required|date',
            'date_to'                 => 'nullable|date|after_or_equal:date_from',
            'remarks'                 => 'nullable|string|max:1000',
            'visitors'                => 'required|array|min:1|max:50',
            'visitors.*.visitor_name' => 'required|string|max:255',
            'visitors.*.organization' => 'nullable|string|max:255',
            'visitors.*.position'     => 'nullable|string|max:255',
            'visitors.*.email'        => 'required|email|max:255',
        ], [
            'visitors.required'                => 'Add at least one visitor.',
            'visitors.*.visitor_name.required' => 'Each visitor needs a name.',
            'visitors.*.email.required'        => 'Each visitor needs an email address.',
            'visitors.*.email.email'           => 'One of the visitor email addresses is invalid.',
        ]);

        $this->requests->submit($request->user(), $data);

        return back()->with('success', 'Request submitted. The Office of the Campus Director has been notified.');
    }

    public function cancel(Request $request, CoaVisit $visit): RedirectResponse
    {
        $this->requests->cancel($visit, $request->user());

        return back()->with('success', 'Request cancelled.');
    }

    /** Owner-only PDF download of an issued certificate. */
    public function pdf(Request $request, CoaCertificate $certificate)
    {
        $visit = $certificate->visit;
        abort_unless($this->requests->isOwnedBy($visit, $request->user()), 403);
        abort_if($visit->status !== 'issued', 404);

        $path = $this->coaSvc->pdfPath($certificate);
        if (! Storage::disk('s3')->exists($path)) {
            $path = $this->coaSvc->generatePdf($certificate);
        }

        return response(Storage::disk('s3')->get($path), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $certificate->control_number . '.pdf"',
        ]);
    }
}
