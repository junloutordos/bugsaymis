<?php

namespace App\Events\Planning;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * "The Calendar of Activities changed — reload." Deliberately carries no calendar data
 * (budgets must never ride a broadcast); open pages refetch through the normal gated endpoint.
 */
class CalendarUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** Fire once the surrounding transaction commits, so clients never refetch pre-commit data. */
    public static function announce(): void
    {
        DB::afterCommit(fn () => event(new self));
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('planning-calendar')];
    }

    public function broadcastAs(): string
    {
        return 'calendar.updated';
    }

    public function broadcastWith(): array
    {
        return ['at' => now()->toIso8601String()];
    }
}
