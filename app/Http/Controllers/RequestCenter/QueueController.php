<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\Attachment;
use App\Models\RequestCenter\Item;
use App\Models\RequestCenter\ItemStep;
use App\Models\RequestCenter\RecordRequest;
use App\Services\RequestCenter\PaymentOrderPdf;
use App\Services\RequestCenter\RequestPresenter;
use App\Services\RequestCenter\RequestService;
use App\Services\RequestCenter\RequestSlipPdf;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Services\RequestCenter\QueueDesk;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/** The offices' work list. */
class QueueController extends Controller
{
    use FilingRules;

    private const OPEN = ['submitted', 'received', 'processing', 'ready'];

    public function __construct(private RequestService $service, private RequestPresenter $presenter) {}

    public function index(Request $request)
    {
        return $this->page($request);
    }

    public function show(Request $request, RecordRequest $rcRequest)
    {
        return $this->page($request, $rcRequest);
    }

    public function walkIn(Request $request)
    {
        $data = $request->validate($this->filingRules() + [
            'series' => ['required', 'in:A,S,I'],
            'requester_kind' => ['nullable', 'in:self,representative,parent_guardian'],
            'requester_name' => ['nullable', 'string', 'max:255'],
            'scholar_name' => ['required', 'string', 'max:255'],
            'batch_year' => ['nullable', 'integer', 'between:1990,2100'],
            'email' => ['nullable', 'email', 'max:255'],
            'contact' => ['nullable', 'string', 'max:40'],
        ]);
        $data['requester_name'] = $data['requester_name'] ?? $data['scholar_name'];
        [$filed] = $this->service->file(['walk_in' => true] + $data, $data['documents'], $data['attachments'] ?? [], $request->user());

        return redirect()->route('request-center.queue.show', $filed)->with('success', "Walk-in request {$filed->number} added.");
    }

    public function verify(Request $request, Attachment $attachment)
    {
        $this->service->verify($attachment, $request->user());

        return back()->with('success', 'Requirement verified.');
    }

    public function attachment(Attachment $attachment)
    {
        abort_unless(Storage::disk('s3')->exists($attachment->s3_path), 404);

        return Storage::disk('s3')->response($attachment->s3_path, $attachment->original_filename, [
            'Content-Type' => $attachment->mime_type, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function slip(RecordRequest $rcRequest, RequestSlipPdf $pdf)
    {
        return $pdf->response($rcRequest);
    }

    /** The requester's reply, taken at the counter (a walk-in may have no email or link). */
    public function resubmit(Request $request, RecordRequest $rcRequest)
    {
        $data = $request->validate(array_intersect_key($this->filingRules(), array_flip(['attachments', 'attachments.*.key', 'attachments.*.name', 'attachments.*.data_uri'])));
        $user = $request->user();
        abort_unless($user->hasPermission('request-center.manage') || $this->service->holds($rcRequest->items()->with('steps')->whereNull('disapproved_at')->get(), $user), 403);
        $this->service->resubmit($rcRequest, $data['attachments'] ?? []);

        return back()->with('success', 'Back in the queue.');
    }

    public function newLink(Request $request, RecordRequest $rcRequest)
    {
        $this->service->replaceLink($rcRequest, $request->user());

        return back()->with('success', 'New link sent. The old one no longer works.');
    }

    public function order(RecordRequest $rcRequest, PaymentOrderPdf $pdf)
    {
        return $pdf->response($rcRequest->paymentOrder ?? abort(404));
    }

    public function receive(Request $request, RecordRequest $rcRequest)
    {
        $this->service->receive($rcRequest, $request->user());

        return back()->with('success', 'Request received.');
    }

    public function completeStep(Request $request, ItemStep $step)
    {
        $data = $request->validate([
            'or_number' => ['nullable', 'string', 'max:60'],
            'amount_paid' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'or_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->completeStep($step, $request->user(), $data);

        return back()->with('success', 'Step completed.');
    }

    public function returnRequest(Request $request, RecordRequest $rcRequest)
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        $this->service->returnToRequester($rcRequest, $request->user(), $reason);

        return back()->with('success', 'Returned to the requester.');
    }

    public function disapprove(Request $request, Item $item)
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        $this->service->disapprove($item, $request->user(), $reason);

        return back()->with('success', 'Document disapproved.');
    }

    public function release(Request $request, RecordRequest $rcRequest)
    {
        $data = $request->validate([
            'claimed_by_name' => ['required', 'string', 'max:255'],
            'id_presented' => ['required', 'string', 'max:255'],
            'ticket_id' => ['nullable', 'integer'],
        ]);
        $ticket = null;
        if ($data['ticket_id'] ?? null) {
            $ticket = app(QueueDesk::class)->claimantTickets($rcRequest, $request->user())->firstWhere('id', (int) $data['ticket_id'])
                ?? throw ValidationException::withMessages(['ticket_id' => 'That queue number cannot be linked. Pick another, or leave it blank.']);
        }
        $this->service->release($rcRequest, $request->user(), $data['claimed_by_name'], $data['id_presented'], $ticket);

        return back()->with('success', 'Released.');
    }

    private function page(Request $request, ?RecordRequest $selected = null)
    {
        $user = $request->user();
        $tab = in_array($request->query('tab'), ['mine', 'ready', 'returned', 'all'], true) ? $request->query('tab') : 'mine';
        $search = trim((string) $request->query('q'));

        $mine = function ($q) use ($user) {
            $q->whereIn('status', self::OPEN);
            if ($user->isSuperAdmin()) {
                return;
            }
            $roles = $user->roles()->pluck('name')->all();
            $q->whereHas('items', fn ($i) => $i->whereNull('disapproved_at')->whereHas('steps', fn ($s) => $s
                ->where(fn ($w) => $w->where('status', 'current')->orWhere(fn ($p) => $p->where('status', 'pending')->where('position', 1)))
                ->where(fn ($w) => $w->where('user_id', $user->id)->orWhereIn('role_name', $roles))));
        };
        $filter = [
            'mine' => $mine,
            'ready' => fn ($q) => $q->where('status', 'ready'),
            'returned' => fn ($q) => $q->where('status', 'returned'),
            'all' => fn () => null,
        ];

        $rows = RecordRequest::with('items.steps')
            ->withMin(['items as earliest_due' => fn ($q) => $q->whereNull('disapproved_at')], 'due_date')
            ->tap($filter[$tab])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")->orWhere('scholar_name', 'like', "%{$search}%")))
            ->orderByRaw('earliest_due is null, earliest_due, id')
            ->paginate(15)->withQueryString()
            ->through(fn (RecordRequest $r) => $this->presenter->summary($r) + ['arta' => $this->presenter->arta($r)]);

        return Inertia::render('RequestCenter/Queue/Index', [
            'rows' => $rows,
            'tab' => $tab,
            'q' => $search,
            'counts' => collect(['mine', 'ready', 'returned'])->mapWithKeys(fn ($t) => [$t => RecordRequest::query()->tap($filter[$t])->count()]),
            'selected' => $selected ? $this->presenter->forStaff($selected, $user) : null,
            'documents' => $this->catalogue('alumni', 'student', 'personnel'),
        ]);
    }
}
