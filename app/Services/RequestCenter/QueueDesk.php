<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Walk-in tickets. Numbers belong to a window and a day (Asia/Manila). */
class QueueDesk
{
    public function operates(Window $window, User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('request-center.manage') || $user->hasRole($window->role_name);
    }

    public function issue(Window $window, bool $priority = false, ?RecordRequest $request = null): Ticket
    {
        return $this->onWindow($window, function () use ($window, $priority, $request) {
            $seq = (int) Ticket::where('day', $this->today())->where('prefix', $window->prefix)->max('seq') + 1;

            return Ticket::create([
                'window_id' => $window->id, 'day' => $this->today(), 'prefix' => $window->prefix, 'seq' => $seq,
                'priority' => $priority, 'request_id' => $request?->id, 'status' => 'waiting',
            ]);
        });
    }

    /** Senior citizens, persons with disability and pregnant clients first, then by arrival. */
    public function waiting(Window $window)
    {
        return Ticket::where('window_id', $window->id)->where('day', $this->today())->where('status', 'waiting')
            ->orderByDesc('priority')->orderBy('created_at')->orderBy('id')->get();
    }

    public function serving(Window $window): ?Ticket
    {
        return Ticket::where('window_id', $window->id)->where('day', $this->today())->where('status', 'serving')->first();
    }

    public function callNext(Window $window, User $user): ?Ticket
    {
        abort_unless($this->operates($window, $user), 403);

        return $this->onWindow($window, function () use ($window, $user) {
            abort_if($this->serving($window), 409, 'Finish the current ticket first.');
            $next = $this->waiting($window)->first();
            $next?->update(['status' => 'serving', 'called_at' => now(), 'served_by' => $user->id]);

            return $next;
        });
    }

    public function recall(Ticket $ticket, User $user): void
    {
        $this->whileServing($ticket, $user, ['called_at' => now()]);
    }

    public function finish(Ticket $ticket, User $user): void
    {
        $this->whileServing($ticket, $user, ['status' => 'done', 'done_at' => now()]);
    }

    public function noShow(Ticket $ticket, User $user): void
    {
        $this->whileServing($ticket, $user, ['status' => 'no_show', 'done_at' => now()]);
    }

    /** Sends the client on, keeping their number and priority. */
    public function transfer(Ticket $ticket, Window $to, User $user): void
    {
        abort_unless($to->is_active, 409, 'That window is closed.');
        $this->whileServing($ticket, $user, ['window_id' => $to->id, 'status' => 'waiting', 'called_at' => null, 'served_by' => null]);
    }

    private function whileServing(Ticket $ticket, User $user, array $change): void
    {
        abort_unless($this->operates($ticket->window, $user), 403);
        $this->onWindow($ticket->window, function () use ($ticket, $change) {
            $fresh = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            abort_unless($fresh->status === 'serving', 409, 'That ticket is not being served.');
            $fresh->update($change);
        });
    }

    private function onWindow(Window $window, callable $work): mixed
    {
        return DB::transaction(function () use ($window, $work) {
            Window::whereKey($window->id)->lockForUpdate()->firstOrFail();

            return $work();
        });
    }

    private function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }
}
