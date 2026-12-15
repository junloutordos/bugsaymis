<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Walk-in tickets. Numbers belong to a line and a day (Asia/Manila); any window of the line calls the next one. */
class QueueDesk
{
    public const ESTIMATE_AFTER = 3;

    public function __construct(private QueuePush $push) {}

    public function operates(Window $window, User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('request-center.manage') || $user->hasRole($window->role_name);
    }

    public function issue(Line $line, bool $priority = false, ?RecordRequest $request = null, string $source = 'counter'): Ticket
    {
        return $this->onLine($line->id, function () use ($line, $priority, $request, $source) {
            $seq = (int) Ticket::where('day', $this->today())->where('prefix', $line->prefix)->max('seq') + 1;

            return Ticket::create([
                'line_id' => $line->id, 'token' => Str::random(48), 'source' => $source,
                'day' => $this->today(), 'prefix' => $line->prefix, 'seq' => $seq,
                // A phone is anonymous, so its priority counts only after staff see the client.
                'priority' => $priority && $source !== 'phone', 'priority_requested' => $priority && $source === 'phone',
                'request_id' => $request?->id, 'status' => 'waiting',
            ]);
        });
    }

    /**
     * Today's numbers that could belong to the person claiming this request: already tied to it, or
     * called at a window this user operates. Anyone else's number could put a stranger's rating on it.
     */
    public function claimantTickets(RecordRequest $request, User $user)
    {
        return Ticket::with('window')->where('day', $this->today())->whereIn('status', ['serving', 'done'])
            ->where(fn ($q) => $q->whereNull('request_id')->orWhere('request_id', $request->id))
            ->orderByDesc('called_at')->get()
            ->filter(fn (Ticket $t) => $t->request_id === $request->id || ($t->window && $this->operates($t->window, $user)))
            ->values();
    }

    public function decidePriority(Ticket $ticket, bool $approve, User $user): void
    {
        abort_unless($ticket->line->windows->contains(fn (Window $w) => $this->operates($w, $user)), 403);
        Ticket::whereKey($ticket->id)->where('priority_requested', true)->update(['priority_requested' => false, 'priority' => $approve]);
    }

    /** Senior citizens, persons with disability and pregnant clients first, then by arrival. */
    public function waiting(Line $line)
    {
        return Ticket::where('line_id', $line->id)->where('day', $this->today())->where('status', 'waiting')
            ->orderByDesc('priority')->orderBy('created_at')->orderBy('id')->get();
    }

    public function serving(Window $window): ?Ticket
    {
        return Ticket::where('window_id', $window->id)->where('day', $this->today())->where('status', 'serving')->first();
    }

    public function callNext(Window $window, User $user): ?Ticket
    {
        abort_unless($this->operates($window, $user), 403);

        $next = $this->onLine($window->line_id, function () use ($window, $user) {
            abort_if($this->serving($window), 409, 'Finish the current ticket first.');
            $next = $this->waiting($window->line)->first();
            $next?->update(['status' => 'serving', 'window_id' => $window->id, 'called_at' => now(), 'acknowledged_at' => null, 'served_by' => $user->id]);

            return $next;
        });
        if ($next) {
            $this->announce($next, $window);
        }

        return $next;
    }

    /** One button for the clerk: close the ticket at this window and call the next. */
    public function finishAndCall(Window $window, User $user): ?Ticket
    {
        if ($current = $this->serving($window)) {
            $this->finish($current, $user);
        }

        return $this->callNext($window, $user);
    }

    public function recall(Ticket $ticket, User $user): void
    {
        $this->whileServing($ticket, $user, ['called_at' => now()]);
        $this->announce($ticket->fresh(), $ticket->window);
    }

    public function finish(Ticket $ticket, User $user): void
    {
        $this->whileServing($ticket, $user, ['status' => 'done', 'done_at' => now(), 'push_subscription' => null]);
    }

    public function noShow(Ticket $ticket, User $user): void
    {
        $this->whileServing($ticket, $user, ['status' => 'no_show', 'done_at' => now(), 'push_subscription' => null]);
    }

    /** Sends the client to another line, keeping their number, priority and place by arrival. */
    public function transfer(Ticket $ticket, Line $to, User $user): void
    {
        abort_unless($to->is_active, 409, 'That line is closed.');
        $this->whileServing($ticket, $user, [
            'line_id' => $to->id, 'window_id' => null, 'status' => 'waiting',
            'called_at' => null, 'acknowledged_at' => null, 'served_by' => null, 'notified_near' => false,
        ]);
    }

    /** The client gives up their place. */
    public function leave(Ticket $ticket): void
    {
        Ticket::whereKey($ticket->id)->where('status', 'waiting')->update(['status' => 'left', 'done_at' => now(), 'push_subscription' => null]);
    }

    public function acknowledge(Ticket $ticket): void
    {
        Ticket::whereKey($ticket->id)->where('status', 'serving')->update(['acknowledged_at' => now()]);
    }

    public function ahead(Ticket $ticket): int
    {
        $position = $this->waiting($ticket->line)->search(fn (Ticket $t) => $t->id === $ticket->id);

        return $position === false ? 0 : $position;
    }

    /** Rough minutes until this ticket's turn; null until enough clients were served today to tell. */
    public function minutesFor(Ticket $ticket): ?int
    {
        $done = $this->doneToday($ticket->line);
        if ($done->count() < self::ESTIMATE_AFTER) {
            return null;
        }
        $windows = max(1, $done->pluck('window_id')->unique()->count());

        return (int) ceil($this->averageMinutes($done) * ($this->ahead($ticket) + 1) / $windows);
    }

    /** @return array{served:int,average:?int,longest:?int} today's figures for one line */
    public function stats(Line $line): array
    {
        $done = $this->doneToday($line);
        $oldest = $this->waiting($line)->min('created_at');

        return [
            'served' => $done->count(),
            'average' => $done->count() ? (int) round($this->averageMinutes($done)) : null,
            'longest' => $oldest ? (int) $oldest->diffInMinutes(now()) : null,
        ];
    }

    private function doneToday(Line $line)
    {
        return Ticket::where('line_id', $line->id)->where('day', $this->today())->where('status', 'done')->whereNotNull('called_at')->get();
    }

    private function averageMinutes($done): float
    {
        return $done->avg(fn (Ticket $t) => $t->called_at->diffInSeconds($t->done_at)) / 60;
    }

    /** Tells the called phone it is its turn, and the next two that they are almost up. */
    private function announce(Ticket $called, Window $window): void
    {
        $near = $this->waiting($window->line)->take(2)->filter(fn (Ticket $t) => $t->push_subscription && ! $t->notified_near)->values();
        Ticket::whereIn('id', $near->pluck('id'))->update(['notified_near' => true]);

        // After the response, so a slow push service never holds up the clerk.
        app()->terminating(function () use ($called, $window, $near) {
            $this->push->send($called, 'It is your turn', "{$called->code}, please go to {$window->name}.");
            foreach ($near as $t) {
                $this->push->send($t, 'Almost your turn', "{$t->code}, please stay near the {$window->line->name} windows.");
            }
        });
    }

    private function whileServing(Ticket $ticket, User $user, array $change): void
    {
        abort_unless($ticket->window && $this->operates($ticket->window, $user), 403);
        $this->onLine($ticket->line_id, function () use ($ticket, $change) {
            $fresh = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            abort_unless($fresh->status === 'serving', 409, 'That ticket is not being served.');
            $fresh->update($change);
        });
    }

    private function onLine(int $lineId, callable $work): mixed
    {
        return DB::transaction(function () use ($lineId, $work) {
            Line::whereKey($lineId)->lockForUpdate()->firstOrFail();

            return $work();
        });
    }

    private function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }
}
