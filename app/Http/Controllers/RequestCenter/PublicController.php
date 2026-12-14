<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Setting;
use App\Services\Policy\PolicyService;
use App\Services\RequestCenter\EmailCode;
use App\Services\RequestCenter\Notifier;
use App\Services\RequestCenter\PaymentOrderPdf;
use App\Services\RequestCenter\RequestPresenter;
use App\Services\RequestCenter\RequestService;
use App\Services\RequestCenter\RequestSlipPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Alumni, students' parents and representatives. No account: an email code to file, a private link to track. */
class PublicController extends Controller
{
    use AnswersSurvey, FilingRules;

    public function __construct(private RequestService $service, private RequestPresenter $presenter) {}

    public function create()
    {
        $this->ensureOpen();

        return Inertia::render('RequestCenter/Public/Create', [
            'documents' => $this->catalogue('alumni', 'student'),
            'privacyNotice' => Setting::get('privacy_notice'),
            'publishedPolicyUrl' => app(PolicyService::class)->latest('privacy_notice') ? route('privacy.public') : null,
        ]);
    }

    public function code(Request $request, EmailCode $codes)
    {
        $this->ensureOpen();
        $codes->send($request->validate(['email' => ['required', 'email', 'max:255']])['email']);

        return back()->with('success', 'Check your email for the 6-digit code.');
    }

    public function store(Request $request, EmailCode $codes)
    {
        $this->ensureOpen();
        $data = $request->validate($this->filingRules() + [
            'website' => ['prohibited'],
            'series' => ['required', 'in:A,S'],
            'requester_kind' => ['required', 'in:self,representative,parent_guardian'],
            'requester_name' => ['required', 'string', 'max:255'],
            'scholar_name' => ['required', 'string', 'max:255'],
            'batch_year' => ['nullable', 'integer', 'between:1990,2100'],
            'email' => ['required', 'email', 'max:255'],
            'contact' => ['nullable', 'string', 'max:40'],
            'consent' => ['accepted'],
            'code' => ['required', 'digits:6'],
        ]);
        if (! $codes->verify($data['email'], $data['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Ask for a new one.']);
        }

        unset($data['walk_in']);
        [, $token] = $this->service->file($data, $data['documents'], $data['attachments'] ?? [], null);
        $codes->consume($data['email']);

        return redirect()->route('request-center.public.track', $token)->with('success', 'Request submitted. We emailed you this link.');
    }

    public function track(string $token)
    {
        return Inertia::render('RequestCenter/Public/Track', [
            'request' => $this->presenter->forRequester($this->byToken($token)),
            'token' => $token,
            'claimLocation' => Setting::get('claim_location'),
        ]);
    }

    public function slip(string $token, RequestSlipPdf $pdf)
    {
        return $pdf->response($this->byToken($token));
    }

    public function order(string $token, PaymentOrderPdf $pdf)
    {
        return $pdf->response($this->byToken($token)->paymentOrder ?? abort(404));
    }

    public function survey(string $token)
    {
        return $this->surveyPage($this->byToken($token), route('request-center.public.survey.store', $token), route('request-center.public.track', $token));
    }

    public function answerSurvey(Request $request, string $token)
    {
        return $this->saveSurvey($request, $this->byToken($token));
    }

    public function resubmit(Request $request, string $token)
    {
        $data = $request->validate(array_intersect_key($this->filingRules(), array_flip(['attachments', 'attachments.*.key', 'attachments.*.name', 'attachments.*.data_uri'])));
        $this->service->resubmit($this->byToken($token), $data['attachments'] ?? []);

        return back()->with('success', 'Sent back to the office.');
    }

    public function cancel(string $token)
    {
        $this->service->cancel($this->byToken($token), 'Cancelled by the requester');

        return back()->with('success', 'Request cancelled.');
    }

    public function find()
    {
        return Inertia::render('RequestCenter/Public/Find');
    }

    public function sendLinks(Request $request, Notifier $notifier)
    {
        $email = mb_strtolower($request->validate(['email' => ['required', 'email', 'max:255']])['email']);

        RateLimiter::attempt('rc-find|'.$email, 3, function () use ($email, $notifier) {
            $links = RecordRequest::where('email', $email)->latest('id')->limit(20)->get()->map(function (RecordRequest $r) {
                $token = $this->service->trackingToken($r);
                $r->update(['token_hash' => hash('sha256', $token)]); // unchanged unless the server key changed

                return ['number' => $r->number, 'url' => route('request-center.public.track', $token)];
            });
            if ($links->isNotEmpty()) {
                // After the response, so the reply takes as long for an unknown address.
                dispatch(fn () => $notifier->links($email, $links->all()))->afterResponse();
            }
        }, 600);

        return back()->with('success', 'If we have requests for that address, we have emailed you the links.');
    }

    private function byToken(string $token): RecordRequest
    {
        return RecordRequest::where('token_hash', hash('sha256', $token))->firstOrFail();
    }

    private function ensureOpen(): void
    {
        abort_unless(Setting::get('public_enabled') === '1', 404);
    }
}
