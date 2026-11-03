<?php

namespace App\Jobs\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\Holiday;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Re-derive existing DTR rows for the dates a holiday was added, changed or removed on.
 *
 * Only rows that already exist are regenerated; DTRService::generate() itself leaves
 * locked and manually-edited records alone. Dates in the future are ignored (DTR rows
 * are not created ahead of time).
 */
class RegenerateDtrForHoliday implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Must stay below REDIS_QUEUE_RETRY_AFTER (900s).
    public int $timeout = 600;

    // Regeneration is idempotent, but a retry after a partial run only repeats work.
    public int $tries = 1;

    /**
     * @param  array<int, string>  $dates      Y-m-d
     * @param  array<int, string>  $audiences  Holiday applies_to values touched; 'all' means every employee
     */
    public function __construct(
        public array $dates,
        public string $holidayName,
        public ?int $requestedByUserId = null,
        public array $audiences = [Holiday::AUDIENCE_ALL],
    ) {
        // Loops over every employee's record for each date.
        $this->onQueue('bulk');
    }

    public function handle(DTRService $service): void
    {
        $dates = array_values(array_unique(array_filter(
            $this->dates,
            fn ($d) => $d && $d <= now()->toDateString()
        )));
        if ($dates === []) {
            return;
        }

        $records = DtrRecord::whereIn('work_date', $dates)
            ->where('is_locked', false)
            ->when(! in_array(Holiday::AUDIENCE_ALL, $this->audiences, true), function ($q) {
                $q->whereIn('user_id', User::whereIn('emp_category', $this->audiences)->select('id'));
            })
            ->get(['user_id', 'work_date']);

        $done = 0;
        foreach ($records as $record) {
            $date = $record->work_date->toDateString();
            try {
                $service->generate($record->user_id, $date, $date);
                $done++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        logger()->info('RegenerateDtrForHoliday: complete', ['dates' => $dates, 'records' => $done]);

        $this->notifyRequester("Updated {$done} DTR record(s) for the affected date(s).");
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('RegenerateDtrForHoliday: job FAILED', ['dates' => $this->dates, 'error' => $e->getMessage()]);

        $this->notifyRequester('Updating DTR records failed. Please regenerate the affected dates from the DTR page.');
    }

    private function notifyRequester(string $message): void
    {
        $requester = $this->requestedByUserId ? User::find($this->requestedByUserId) : null;
        if (! $requester) {
            return;
        }

        try {
            NotificationService::notifyUser(
                $requester,
                'Holiday',
                $this->holidayName,
                $message,
                route('hr.holidays.index'),
            );
        } catch (\Throwable $e) {
            logger()->warning('RegenerateDtrForHoliday: requester notification failed', ['error' => $e->getMessage()]);
        }
    }
}
