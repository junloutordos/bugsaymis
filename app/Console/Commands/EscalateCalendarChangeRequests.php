<?php

namespace App\Console\Commands;

use App\Models\Planning\CalendarDateChangeRequest;
use App\Services\Planning\CalendarNotifier;
use Illuminate\Console\Command;

class EscalateCalendarChangeRequests extends Command
{
    protected $signature = 'calendar:escalate-change-requests';

    protected $description = 'Pass date-change requests nobody answered within the response window to the Planning Office';

    public function handle(CalendarNotifier $notifier): int
    {
        $due = CalendarDateChangeRequest::where('status', 'pending')->where('due_at', '<', now())->get();

        foreach ($due as $request) {
            $request->update(['status' => 'escalated']);
            $notifier->escalated($request);
        }

        $this->info("Escalated {$due->count()} request(s).");

        return self::SUCCESS;
    }
}
