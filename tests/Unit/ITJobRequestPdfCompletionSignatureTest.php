<?php

namespace Tests\Unit;

use App\Models\ITJobRequest;
use App\Services\ITJobRequestPdfService;
use PHPUnit\Framework\TestCase;

class ITJobRequestPdfCompletionSignatureTest extends TestCase
{
    private function confirmed(array $attrs): bool
    {
        return (new ITJobRequestPdfService)->isConfirmedByUser(new ITJobRequest($attrs));
    }

    public function test_mis_completion_date_alone_does_not_count_as_user_confirmation(): void
    {
        $this->assertFalse($this->confirmed([
            'status' => 'Acted by MIS',
            'completed_at' => '2026-11-12',
            'action_taken' => 'Replaced the keyboard',
        ]));
    }

    public function test_rating_counts_as_user_confirmation(): void
    {
        $this->assertTrue($this->confirmed(['status' => 'Request Completed', 'rated_at' => '2026-11-13 09:00:00', 'completed_at' => '2026-11-12']));
    }

    public function test_completed_status_without_rated_at_still_counts(): void
    {
        $this->assertTrue($this->confirmed(['status' => 'Request Completed']));
    }
}
