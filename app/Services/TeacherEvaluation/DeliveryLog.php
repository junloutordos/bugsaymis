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
}
