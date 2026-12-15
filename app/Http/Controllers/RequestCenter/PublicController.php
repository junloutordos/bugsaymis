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
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Alumni, former students and their representatives. No account: an email code to file, a private link to track. */
class PublicController extends Controller
{
    use AnswersSurvey, FilingRules;

    public function __construct(private RequestService $service, private RequestPresenter $presenter) {}

    public function create()
    {
        $this->ensureOpen();

        return Inertia::render('RequestCenter/Public/Create', [
            'documents' => $this->catalogue('alumni'),
            'privacyNotice' => Setting::get('privacy_notice'),
            'publishedPolicyUrl' => app(PolicyService::class)->latest('privacy_notice') ? route('privacy.public') : null,
        ]);
    }

    public function code(Request $request, EmailCode $codes)
    {
        $this->ensureOpen();
        $sent = $codes->send($request->validate(['email' => ['required', 'email', 'max:255']], $this->messages())['email']);

        return back()->with('success', $sent
            ? 'Check your email for the 6-digit code.'
            : 'We already sent 3 codes to this address. Use the latest one, or wait 10 minutes for a new one.');
    }

    public function store(Request $request, EmailCode $codes)
    {
        $this->ensureOpen();
        $data = $request->validate($this->filingRules() + [
            'website' => ['prohibited'],
            'series' => ['required', 'in:A'], // current students file in the Student Portal
            'requester_kind' => ['required', 'in:self,representative,parent_guardian'],
            'scholar_last' => ['required', 'string', 'max:80'],
            'scholar_first' => ['required', 'string', 'max:80'],
            'scholar_middle' => ['nullable', 'string', 'max:60'],
            'scholar_ext' => ['nullable', 'string', 'max:20'],
            'requester_last' => ['exclude_if:requester_kind,self', 'required', 'string', 'max:80'],
            'requester_first' => ['exclude_if:requester_kind,self', 'required', 'string', 'max:80'],
            'requester_middle' => ['exclude_if:requester_kind,self', 'nullable', 'string', 'max:60'],
            'requester_ext' => ['exclude_if:requester_kind,self', 'nullable', 'string', 'max:20'],
            'batch_year' => ['required', 'integer', 'between:1990,2100'],
            'email' => ['required', 'email', 'max:255'],
            'contact' => ['required', 'string', 'max:40', 'regex:/^\+?[0-9][0-9 ()-]{6,}$/'],
            'consent' => ['accepted'],
            'code' => ['required', 'digits:6'],
        ], $this->messages());
        $data['scholar_name'] = $this->fullName($data, 'scholar');
        $data['requester_name'] = $data['requester_kind'] === 'self' ? $data['scholar_name'] : $this->fullName($data, 'requester');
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

    public function rate(RecordRequest $rcRequest)
    {
        $signed = URL::temporarySignedRoute('request-center.public.rate.store', now()->addDay(), $rcRequest, false);

        return $this->surveyPage($rcRequest, $signed, null);
    }

    public function answerRate(Request $request, RecordRequest $rcRequest)
    {
        return $this->saveSurvey($request, $rcRequest);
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

    private function fullName(array $data, string $who): string
    {
        $parts = array_map(fn ($part) => trim((string) ($data["{$who}_{$part}"] ?? '')), ['first', 'middle', 'last', 'ext']);

        return implode(' ', array_filter($parts, fn ($p) => $p !== ''));
    }

    private function messages(): array
    {
        return [
            'series.*' => 'This form is for alumni and former students. Current students file in the Student Portal.',
            'scholar_last.required' => 'Enter the last name.',
            'scholar_first.required' => 'Enter the first name.',
            'requester_last.required' => 'Enter your last name.',
            'requester_first.required' => 'Enter your first name.',
            'batch_year.required' => 'Enter the year graduated or last attended.',
            'batch_year.*' => 'Enter a year between 1990 and 2100.',
            'email.required' => 'Enter your email address.',
            'email.email' => 'Enter a complete email address, like name@example.com.',
            'contact.required' => 'Enter a contact number.',
            'contact.regex' => 'Enter a number we can call or text.',
            'documents.required' => 'Choose at least one document.',
            'purpose.required' => 'Say what the documents are for.',
            'consent.accepted' => 'Agree to the privacy notice to continue.',
            'code.required' => 'Enter the 6-digit code from your email.',
            'code.digits' => 'The code has 6 digits.',
            'pages.*.*' => 'Enter a number of pages from 1 to 200.',
        ];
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
