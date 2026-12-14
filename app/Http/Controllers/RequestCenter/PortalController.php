<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Setting;
use App\Models\Student;
use App\Services\RequestCenter\PaymentOrderPdf;
use App\Services\RequestCenter\RequestPresenter;
use App\Services\RequestCenter\RequestService;
use App\Services\RequestCenter\RequestSlipPdf;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Current students, identified by their portal session. */
class PortalController extends Controller
{
    use AnswersSurvey, FilingRules;

    public function __construct(private RequestService $service, private RequestPresenter $presenter) {}

    public function index(Request $request)
    {
        return Inertia::render('StudentPortal/Requests', [
            'documents' => $this->catalogue('student'),
            'requests' => RecordRequest::with('items.steps')->where('series', 'S')->where('pisaysystem_id', $this->studentId($request))
                ->latest('id')->get()->map(fn ($r) => $this->presenter->forRequester($r)),
            'claimLocation' => Setting::get('claim_location'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->filingRules());
        $student = Student::where('pisaysystemID', $this->studentId($request))->firstOrFail();
        $name = trim("{$student->firstname} {$student->lastname}");

        $this->service->file([
            'series' => 'S', 'requester_kind' => 'self', 'requester_name' => $name, 'scholar_name' => $name,
            'pisaysystem_id' => $student->pisaysystemID, 'email' => $request->session()->get('student_google_email'),
            'purpose' => $data['purpose'], 'pages' => $data['pages'] ?? [],
        ], $data['documents'], $data['attachments'] ?? [], null);

        return back()->with('success', 'Request submitted.');
    }

    public function slip(Request $request, RecordRequest $rcRequest, RequestSlipPdf $pdf)
    {
        $this->own($request, $rcRequest);

        return $pdf->response($rcRequest);
    }

    public function order(Request $request, RecordRequest $rcRequest, PaymentOrderPdf $pdf)
    {
        $this->own($request, $rcRequest);

        return $pdf->response($rcRequest->paymentOrder ?? abort(404));
    }

    public function survey(Request $request, RecordRequest $rcRequest)
    {
        $this->own($request, $rcRequest);

        return $this->surveyPage($rcRequest, route('student-portal.requests.survey.store', $rcRequest), route('student-portal.requests.index'));
    }

    public function answerSurvey(Request $request, RecordRequest $rcRequest)
    {
        $this->own($request, $rcRequest);

        return $this->saveSurvey($request, $rcRequest);
    }

    public function resubmit(Request $request, RecordRequest $rcRequest)
    {
        $this->own($request, $rcRequest);
        $data = $request->validate(array_intersect_key($this->filingRules(), array_flip(['attachments', 'attachments.*.key', 'attachments.*.name', 'attachments.*.data_uri'])));
        $this->service->resubmit($rcRequest, $data['attachments'] ?? []);

        return back()->with('success', 'Sent back to the office.');
    }

    public function cancel(Request $request, RecordRequest $rcRequest)
    {
        $this->own($request, $rcRequest);
        $this->service->cancel($rcRequest, 'Cancelled by the requester');

        return back()->with('success', 'Request cancelled.');
    }

    private function studentId(Request $request): string
    {
        return (string) $request->session()->get('student_pisaysystemID');
    }

    private function own(Request $request, RecordRequest $rcRequest): void
    {
        abort_unless($rcRequest->series === 'S' && $rcRequest->pisaysystem_id === $this->studentId($request), 404);
    }
}
