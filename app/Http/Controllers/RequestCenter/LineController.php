<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\Ticket;
use App\Services\RequestCenter\JoinCode;
use App\Services\RequestCenter\QueueDesk;
use App\Services\RequestCenter\QueuePush;
use App\Services\RequestCenter\SurveyRecorder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** The client's phone: join a line with the code on the screen, then watch the ticket. No account, no name. */
class LineController extends Controller
{
    private const COOKIE = 'rc_ticket';

    public function __construct(private QueueDesk $desk, private JoinCode $codes, private SurveyRecorder $surveys) {}

    public function join(Request $request, string $code)
    {
        if ($mine = $this->activeTicket($request)) {
            return redirect()->route('request-center.line.ticket', $mine->token);
        }

        return Inertia::render('RequestCenter/Queue/Join', [
            'code' => $code,
            'expired' => ! $this->codes->valid($code),
            'lines' => Line::where('is_active', true)->orderBy('id')->get()->map(fn (Line $l) => [
                'id' => $l->id, 'name' => $l->name, 'description' => $l->description, 'open' => $l->is_open,
                'waiting' => $this->desk->waiting($l)->count(),
            ]),
        ]);
    }

    public function store(Request $request, string $code)
    {
        $data = $request->validate(['line_id' => ['required', 'integer'], 'priority' => ['required', 'boolean']]);
        if ($mine = $this->activeTicket($request)) {
            return redirect()->route('request-center.line.ticket', $mine->token);
        }
        if (! $this->codes->valid($code)) {
            $this->refuse('This code has expired. Scan the code on the screen again.');
        }
        $line = Line::where('is_active', true)->where('is_open', true)->find($data['line_id']) ?? $this->refuse('That line is closed.');
        $ticket = $this->desk->issue($line, (bool) $data['priority'], null, 'phone');

        return redirect()->route('request-center.line.ticket', $ticket->token)
            ->withCookie(cookie(self::COOKIE, $ticket->token, (int) ceil(now('Asia/Manila')->diffInMinutes(now('Asia/Manila')->endOfDay()))));
    }

    public function show(string $token)
    {
        $ticket = $this->find($token);

        return Inertia::render('RequestCenter/Queue/Ticket', [
            'token' => $token,
            'initial' => $this->state($ticket),
            'pushKey' => env('VAPID_PUBLIC_KEY'),
        ]);
    }

    public function data(string $token)
    {
        return response()->json($this->state($this->find($token)));
    }

    /** Lets "Add to Home Screen" reopen this ticket as its own app, which iPhones need for alerts. */
    public function manifest(string $token)
    {
        $ticket = $this->find($token);
        $url = route('request-center.line.ticket', $token, false);

        return response()->json([
            'name' => "Queue number {$ticket->code}", 'short_name' => $ticket->code,
            'id' => $url, 'start_url' => $url, 'scope' => '/requests/queue/', 'display' => 'standalone',
            'background_color' => '#FFFFFF', 'theme_color' => '#0088F0',
            'icons' => [['src' => '/apple-touch-icon.png?v=3', 'sizes' => '180x180', 'type' => 'image/png']],
        ])->header('Content-Type', 'application/manifest+json');
    }

    public function survey(string $token)
    {
        $ticket = $this->find($token);
        abort_unless($ticket->status === 'done', 409, 'The survey opens once your visit is finished.');

        return Inertia::render('RequestCenter/Public/Survey', [
            'subject' => "Visit {$ticket->code}",
            'internal' => false,
            'answered' => $this->surveys->answered($this->surveys->subjectOfVisit($ticket)),
            'submitUrl' => route('request-center.line.survey.store', $token),
            'backUrl' => route('request-center.line.ticket', $token),
        ]);
    }

    public function answerSurvey(Request $request, string $token)
    {
        $this->surveys->recordVisit($this->find($token), $request->validate(SurveyRecorder::rules()));

        return back()->with('success', 'Thank you for your feedback.');
    }

    public function acknowledge(string $token)
    {
        $this->desk->acknowledge($this->find($token));

        return back();
    }

    public function leave(string $token)
    {
        $this->desk->leave($this->find($token));

        return back();
    }

    public function notify(Request $request, string $token)
    {
        $ticket = $this->find($token);
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:500', fn ($a, $v, $fail) => QueuePush::allowed($v) ?: $fail('This browser cannot receive alerts.')],
            'keys.p256dh' => ['required', 'string', 'max:200'],
            'keys.auth' => ['required', 'string', 'max:100'],
        ]);
        abort_unless(in_array($ticket->status, ['waiting', 'serving'], true), 409);
        $ticket->update(['push_subscription' => ['endpoint' => $data['endpoint'], 'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth']]]);

        return response()->json(['ok' => true]);
    }

    private function state(Ticket $t): array
    {
        $today = $t->day->toDateString() === now('Asia/Manila')->toDateString();
        $waiting = $today && $t->status === 'waiting';

        return [
            'code' => $t->code,
            'line' => $t->line->name,
            'status' => $today ? $t->status : 'expired',
            'priority' => $t->priority,
            'priority_requested' => $t->priority_requested,
            'window' => $t->window?->name,
            'ahead' => $waiting ? $this->desk->ahead($t) : null,
            'minutes' => $waiting ? $this->desk->minutesFor($t) : null,
            'now_serving' => Ticket::where('line_id', $t->line_id)->where('day', $t->day->toDateString())->where('status', 'serving')->orderByDesc('called_at')->first()?->code,
            'called_at' => $t->called_at?->toIso8601String(),
            'acknowledged' => (bool) $t->acknowledged_at,
            'moved' => $t->line->prefix !== $t->prefix,
            'can_rate' => $this->surveys->canRateVisit($t),
            'rated' => $t->status === 'done' && ! $this->surveys->canRateVisit($t),
        ];
    }

    private function find(string $token): Ticket
    {
        return Ticket::with(['line', 'window'])->where('token', $token)->firstOrFail();
    }

    private function activeTicket(Request $request): ?Ticket
    {
        $token = $request->cookie(self::COOKIE);

        return is_string($token) && $token !== ''
            ? Ticket::where('token', $token)->where('day', now('Asia/Manila')->toDateString())->whereIn('status', ['waiting', 'serving'])->first()
            : null;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['line_id' => $message]);
    }
}
