<?php

namespace App\Jobs\HomeroomAttendance;

use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\QuarterService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Closes every still-pending Class Admission Slip item of one quarter, for the given sections, without issuing
 * slips (the Registrar issued them manually on paper). Loops over every pending item of the campus, so it runs
 * on the 'bulk' queue and notifies the requester when it finishes.
 */
class CloseAdmissionSlipItems implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    /**
     * @param array<int> $sectionIds
     * @param array{excused_status:string, reason_code:string, reason_other?:?string, remarks?:?string} $defaults
     */
    public function __construct(
        public array $sectionIds,
        public int $schoolYearId,
        public int $quarter,
        public array $defaults,
        public int $closedBy,
        public string $batch,
    ) {
        $this->onQueue('bulk');
    }

    public function handle(AdmissionSlipService $slips, QuarterService $quarters): void
    {
        $ranges = $quarters->ranges($this->schoolYearId);

        $items = $slips->pendingForSections($this->sectionIds)
            ->filter(fn (array $item) => $quarters->bucket($ranges, $item['date']) === $this->quarter)
            ->map(fn (array $item) => [
                'student_id' => $item['student_id'],
                'section_id' => $item['section_id'],
                'infraction_date' => $item['date'],
                'infraction_type' => $item['infraction_type'],
            ])
            ->values()
            ->all();

        $result = $slips->closeMany($items, $this->defaults, $this->closedBy, $this->batch);

        $this->notifyRequester(
            'Closed '.$result['closed'].' item(s)',
            $result['skipped'] ? $result['skipped'].' were already resolved and skipped.' : null,
        );
    }

    public function failed(\Throwable $e): void
    {
        logger()->error('CloseAdmissionSlipItems: job FAILED', [
            'batch' => $this->batch,
            'quarter' => $this->quarter,
            'error' => $e->getMessage(),
        ]);

        $this->notifyRequester('Failed', 'The bulk close stopped with an error. Some items may already be closed; run it again to finish.');
    }

    private function notifyRequester(string $status, ?string $remarks): void
    {
        $user = User::find($this->closedBy);
        if (! $user) {
            return;
        }

        try {
            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip',
                referenceNo: 'Bulk close '.($this->quarter ? 'Q'.$this->quarter : 'unassigned dates'),
                newStatus: $status,
                url: route('homeroom-attendance.admission-slips.index', ['quarter' => $this->quarter, 'tab' => 'closed']),
                remarks: $remarks,
            );
        } catch (\Throwable $e) {
            logger()->warning('CloseAdmissionSlipItems: notify failed', ['batch' => $this->batch, 'error' => $e->getMessage()]);
        }
    }
}
