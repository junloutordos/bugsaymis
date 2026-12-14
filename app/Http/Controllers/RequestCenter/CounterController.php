<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Services\RequestCenter\QueueDesk;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Mpdf\Mpdf;

class CounterController extends Controller
{
    public function __construct(private QueueDesk $desk) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $windows = Window::where('is_active', true)->orderBy('id')->get();
        $mine = $windows->filter(fn (Window $w) => $this->desk->operates($w, $user))->values();
        $window = $mine->firstWhere('id', (int) $request->query('window')) ?? $mine->first();

        return Inertia::render('RequestCenter/Counter', [
            'windows' => $windows->map->only(['id', 'name', 'prefix']),
            'mine' => $mine->pluck('id'),
            'windowId' => $window?->id,
            'serving' => $window ? $this->present($this->desk->serving($window)) : null,
            'waiting' => $window ? $this->desk->waiting($window)->map(fn ($t) => $this->present($t)) : [],
        ]);
    }

    public function issue(Request $request)
    {
        $data = $request->validate([
            'window_id' => ['required', Rule::exists('rc_windows', 'id')->where('is_active', true)],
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
        $ticket = $this->desk->issue(Window::findOrFail($data['window_id']), (bool) $data['priority'], $record);

        return back()->with('success', "Ticket {$ticket->code} issued.")->with('ticket_id', $ticket->id);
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
            'transfer' => $this->desk->transfer($ticket, Window::findOrFail($request->validate(['window_id' => ['required', 'integer']])['window_id']), $user),
        };

        return back();
    }

    /** A small slip for the client, 80 mm wide. */
    public function print(Ticket $ticket)
    {
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => [80, 90], 'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 6, 'tempDir' => sys_get_temp_dir()]);
        $mpdf->WriteHTML(view('pdf.request-center.ticket', ['ticket' => $ticket->load('window')])->render());

        return response($mpdf->Output('', 'S'), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$ticket->code}.pdf\""]);
    }

    private function present(?Ticket $t): ?array
    {
        return $t ? [
            'id' => $t->id, 'code' => $t->code, 'priority' => $t->priority,
            'request_id' => $t->request_id, 'request_number' => $t->request?->number, 'name' => $t->request?->scholar_name,
        ] : null;
    }
}
