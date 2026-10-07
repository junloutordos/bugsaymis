<?php

namespace App\Jobs\SoftwareRequests;

use App\Models\SoftwareRequest;
use App\Services\SoftwareRequests\TriageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class TriageSoftwareRequestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    // Kept below the queue's retry_after (90s) so a slow Bedrock call is never re-reserved by a second worker.
    public int $timeout = 80;
    public int $backoff = 30;

    public function __construct(public int $requestId) {}

    public function handle(TriageService $triage): void
    {
        $request = SoftwareRequest::find($this->requestId);
        if (! $request) {
            return;
        }

        $triage->run($request);
    }

    public function failed(\Throwable $e): void
    {
        SoftwareRequest::whereKey($this->requestId)->update([
            'triage_status' => 'failed',
            'triage_error'  => mb_substr($e->getMessage(), 0, 500),
        ]);
    }
}
