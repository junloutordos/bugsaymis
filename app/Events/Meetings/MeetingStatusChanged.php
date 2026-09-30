<?php

namespace App\Events\Meetings;

use App\Models\Meetings\Meeting;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class MeetingStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly Meeting $meeting) {}

    /** Status pushes are best-effort UX: a Soketi outage must never fail (or re-run) the pipeline. */
    public static function safely(Meeting $meeting): void
    {
        try {
            static::dispatch($meeting);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("meeting.{$this->meeting->id}")];
    }

    public function broadcastAs(): string
    {
        return 'meeting.status';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->meeting->id, 'status' => $this->meeting->status, 'stage' => $this->meeting->stage];
    }
}
