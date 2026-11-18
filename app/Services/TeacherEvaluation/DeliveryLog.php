<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Delivery;

/** The one place release-notice deliveries are written (teacher and unit-head jobs both use it). */
class DeliveryLog
{
    public function record(int $periodId, int $recipientId, string $kind, int $version, string $status, ?string $error = null): Delivery
    {
        return Delivery::updateOrCreate(
            ['period_id' => $periodId, 'recipient_id' => $recipientId, 'kind' => $kind, 'version' => $version],
            [
                'email_status' => $status,
                'error' => $error === null ? null : mb_substr($error, 0, 500),
                'sent_at' => $status === 'sent' ? now() : null,
            ],
        );
    }

    /** The next notice number for this recipient in this period (notices are numbered per release, not per result). */
    public function nextVersion(int $periodId, int $recipientId, string $kind): int
    {
        return (int) Delivery::where(['period_id' => $periodId, 'recipient_id' => $recipientId, 'kind' => $kind])->max('version') + 1;
    }

    /** Reserve the next notice number and show it as queued right away, so even a job that dies leaves a visible row. */
    public function queue(int $periodId, int $recipientId, string $kind): Delivery
    {
        return $this->record($periodId, $recipientId, $kind, $this->nextVersion($periodId, $recipientId, $kind), 'queued');
    }

    public function isSent(int $periodId, int $recipientId, string $kind, int $version): bool
    {
        return Delivery::where(['period_id' => $periodId, 'recipient_id' => $recipientId, 'kind' => $kind, 'version' => $version, 'email_status' => 'sent'])->exists();
    }
}
