<?php

namespace App\Jobs\HR;

use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Regenerate DTR records for many employees over a date range (HR > DTR > Generate).
 *
 * Done on the queue because looping every employee for a month takes longer than the
 * load balancer's request timeout. DTRService::generate() leaves locked and
 * manually-edited records alone, as it always has.
 */
class RegenerateDtrForRange implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Must stay below REDIS_QUEUE_RETRY_AFTER (900s).
    public int $timeout = 600;

    // Idempotent, but a retry after a partial run would only repeat the work.
    public int $tries = 1;

    /**
     * @param  array<int, int>  $userIds   employees to regenerate
     * @param  string           $lockKey   cache lock held by the controller while this runs
     * @param  string           $lockOwner owner token so the job can release that lock
     */
    public function __construct(
        public array $userIds,
        public string $dateFrom,
        public string $dateTo,
        public ?int $requestedByUserId,
        public string $lockKey,
        public string $lockOwner,
    ) {
        // Loops over every employee, each with several queries per day.
        $this->onQueue('bulk');
    }

    public function handle(DTRService $service): void
    {
        $done = 0;
        $failed = 0;

        try {
            foreach ($this->userIds as $userId) {
                try {
                    $service->generate($userId, $this->dateFrom, $this->dateTo);
                    $done++;
                } catch (\Throwable $e) {
                    $failed++;
                    report($e);
                }
            }
        } finally {
            $this->releaseLock();
        }

        logger()->info('RegenerateDtrForRange: complete', [
            'from' => $this->dateFrom, 'to' => $this->dateTo, 'employees' => $done, 'failed' => $failed,
        ]);

        $message = "DTR regenerated for {$done} employee(s).";
        if ($failed) {
            $message .= " {$failed} could not be processed; please try those employees again.";
        }
        $this->notifyRequester($message);
    }

    public function failed(\Throwable $e): void
    {
        $this->releaseLock();

        logger()->error('RegenerateDtrForRange: job FAILED', [
            'from' => $this->dateFrom, 'to' => $this->dateTo, 'error' => $e->getMessage(),
        ]);

        $this->notifyRequester('DTR regeneration failed unexpectedly. Please try again or contact ICT.');
    }

    private function releaseLock(): void
    {
        try {
            Cache::restoreLock($this->lockKey, $this->lockOwner)->release();
        } catch (\Throwable $e) {
            // The lock also expires on its own.
        }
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
                'DTR',
                "{$this->dateFrom} to {$this->dateTo}",
                $message,
                route('hr.dtr.index'),
            );
        } catch (\Throwable $e) {
            logger()->warning('RegenerateDtrForRange: requester notification failed', ['error' => $e->getMessage()]);
        }
    }
}
