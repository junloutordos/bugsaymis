<?php

namespace App\Jobs\ErrorReports;

use App\Models\ErrorReport;
use App\Services\ErrorReports\ErrorTriageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class TriageErrorReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    // Kept below the queue's retry_after (90s) so a slow Bedrock call is never re-reserved by a second worker.
    public int $timeout = 80;
    public int $backoff = 30;

    public function __construct(public int $reportId) {}

    public function handle(ErrorTriageService $triage): void
    {
        $report = ErrorReport::find($this->reportId);
        if ($report) {
            $triage->run($report);
        }
    }

    public function failed(\Throwable $e): void
    {
        ErrorReport::whereKey($this->reportId)->update([
            'triage_status' => 'failed',
            'triage_error'  => mb_substr($e->getMessage(), 0, 500),
        ]);
    }
}
