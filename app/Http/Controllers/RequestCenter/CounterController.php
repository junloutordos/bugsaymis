<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Services\RequestCenter\JoinCode;
use App\Services\RequestCenter\Qr;
use App\Services\RequestCenter\QueueDesk;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Mpdf\Mpdf;

class CounterController extends Controller
{
    public function __construct(private QueueDesk $desk) {}

    public function index(Request $request, JoinCode $codes)
    {
        $user = $request->user();
        $windows = Window::with('line')->where('is_active', true)->orderBy('id')->get();
        $mine = $windows->filter(fn (Window $w) => $this->desk->operates($w, $user))->values();
        $window = $mine->firstWhere('id', (int) $request->query('window')) ?? $mine->first();
        $issued = ($id = $request->session()->get('ticket_id')) ? Ticket::find($id) : null;

        return Inertia::render('RequestCenter/Counter', [
            'lines' => Line::where('is_active', true)->orderBy('id')->get(['id', 'name', 'is_open']),
            'windows' => $windows->map->only(['id', 'name', 'line_id']),
            'mine' => $mine->pluck('id'),
            'windowId' => $window?->id,
            'serving' => $window ? $this->present($this->desk->serving($window)) : null,
            'waiting' => $window ? $this->desk->waiting($window->line)->map(fn ($t) => $this->present($t)) : [],
            'stats' => $window ? $this->desk->stats($window->line) : null,
            'join' => ['qr' => Qr::dataUri($codes->url()), 'url' => $codes->url()],
            'issued' => $issued ? ['id' => $issued->id, 'code' => $issued->code, 'qr' => Qr::dataUri(route('request-center.line.ticket', $issued->token))] : null,
        ]);
    }

    public function issue(Request $request)
    {
        $data = $request->validate([
            'line_id' => ['required', Rule::exists('rc_lines', 'id')->where('is_active', true)],
            'priority' => ['required', 'boolean'],
            'request_number' => ['nullable', 'string', 'max:30'],
        ]);
        $record = null;
        if (! empty($data['request_number'])) {
            $record = RecordRequest::where('number', trim($data['request_number']))->first();
            if (! $record) {
                throw ValidationException::withMessages(['request_number' => 'No request has that number.']);
            }
        }
        $ticket = $this->desk->issue(Line::findOrFail($data['line_id']), (bool) $data['priority'], $record);

        return back()->with('success', "Ticket {$ticket->code} issued.")->with('ticket_id', $ticket->id);
    }

    public function next(Request $request, Window $window)
    {
        $ticket = $this->desk->finishAndCall($window, $request->user());

        return back()->with('success', $ticket ? "Now serving {$ticket->code}." : 'No one is waiting.');
    }

    public function priority(Request $request, Ticket $ticket)
    {
        $data = $request->validate(['approve' => ['required', 'boolean']]);
        $this->desk->decidePriority($ticket, (bool) $data['approve'], $request->user());

        return back()->with('success', $data['approve'] ? "{$ticket->code} moved to the priority lane." : "{$ticket->code} stays in the normal line.");
    }

    /** Opens or closes a line to phones. Staff can still give numbers while it is closed. */
    public function line(Request $request, Line $line)
    {
        abort_unless($line->windows->contains(fn (Window $w) => $this->desk->operates($w, $request->user())), 403);
        $data = $request->validate(['is_open' => ['required', 'boolean']]);
        $line->update($data);

        return back()->with('success', $data['is_open'] ? "{$line->name} line opened." : "{$line->name} line closed.");
    }

    public function call(Request $request, Window $window)
    {
        $ticket = $this->desk->callNext($window, $request->user());

        return back()->with('success', $ticket ? "Now serving {$ticket->code}." : 'No one is waiting.');
    }

    public function act(Request $request, Ticket $ticket, string $action)
    {
        $user = $request->user();
        match ($action) {
            'recall' => $this->desk->recall($ticket, $user),
            'done' => $this->desk->finish($ticket, $user),
            'no-show' => $this->desk->noShow($ticket, $user),
            'transfer' => $this->desk->transfer($ticket, Line::findOrFail($request->validate(['line_id' => ['required', 'integer']])['line_id']), $user),
        };

        return back();
    }

    /** A small slip for the client, 80 mm wide. */
    /** The slip's QR opens the client's ticket: only the line's staff print it, never for a phone's own number. */
    public function print(Request $request, Ticket $ticket)
    {
        abort_unless($ticket->line->windows->contains(fn (Window $w) => $this->desk->operates($w, $request->user())), 403);
        abort_if($ticket->source === 'phone', 404);

        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => [80, 130], 'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 6, 'tempDir' => sys_get_temp_dir()]);
        $mpdf->WriteHTML(view('pdf.request-center.ticket', ['ticket' => $ticket->load('line'), 'qr' => Qr::dataUri(route('request-center.line.ticket', $ticket->token))])->render());

        return response($mpdf->Output('', 'S'), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$ticket->code}.pdf\""]);
    }

    private function present(?Ticket $t): ?array
    {
        return $t ? [
            'id' => $t->id, 'code' => $t->code, 'priority' => $t->priority, 'priority_requested' => $t->priority_requested, 'source' => $t->source,
            'waited' => (int) $t->created_at->diffInMinutes(now()), 'acknowledged' => (bool) $t->acknowledged_at,
            'request_id' => $t->request_id, 'request_number' => $t->request?->number, 'name' => $t->request?->scholar_name,
        ] : null;
    }
}
