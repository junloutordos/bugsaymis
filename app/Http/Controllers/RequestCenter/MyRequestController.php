<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Setting;
use App\Services\RequestCenter\PaymentOrderPdf;
use App\Services\RequestCenter\RequestPresenter;
use App\Services\RequestCenter\RequestService;
use App\Services\RequestCenter\RequestSlipPdf;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** School personnel: internal (I-) requests. */
class MyRequestController extends Controller
{
    use AnswersSurvey, FilingRules;

    public function __construct(private RequestService $service, private RequestPresenter $presenter) {}

    public function index(Request $request)
    {
        return Inertia::render('RequestCenter/My/Index', [
            'documents' => $this->catalogue('personnel'),
            'requests' => RecordRequest::with('items.steps')->where('series', 'I')->where('user_id', $request->user()->id)
                ->latest('id')->get()->map(fn ($r) => $this->presenter->forRequester($r)),
            'claimLocation' => Setting::get('claim_location'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->filingRules());
        $user = $request->user();

        $this->service->file([
            'series' => 'I', 'requester_kind' => 'self', 'requester_name' => $user->name, 'scholar_name' => $user->name,
            'email' => $user->email, 'purpose' => $data['purpose'], 'pages' => $data['pages'] ?? [],
        ], $data['documents'], $data['attachments'] ?? [], $user);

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

        return $this->surveyPage($rcRequest, route('request-center.my.survey.store', $rcRequest), route('request-center.my.index'));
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

    private function own(Request $request, RecordRequest $rcRequest): void
    {
        abort_unless($rcRequest->user_id === $request->user()->id, 404);
    }
}
