<?php

namespace App\Services\Status;

/**
 * Publishes incidents.json to the independent status bucket. The real implementation is Task 11;
 * controllers depend on this seam and tests mock it.
 */
class StatusPublisher
{
    public function publish(): void
    {
        // Implemented in Task 11 (test-first).
    }
}
