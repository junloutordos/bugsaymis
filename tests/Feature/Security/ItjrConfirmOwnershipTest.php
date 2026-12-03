<?php

namespace Tests\Feature\Security;

use App\Models\ITJobRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Security assessment 2026-12-02: any employee could close and rate someone else's IT job request. */
class ItjrConfirmOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_requestor_can_confirm_completion(): void
    {
        $owner = User::factory()->create();
        $job = ITJobRequest::create(['itjr_no' => 'ITJR-T1', 'user_id' => $owner->id, 'category' => 'Hardware', 'title' => 'T', 'description' => 'D', 'status' => 'Pending', 'divisionchief_id' => User::factory()->create()->id]);

        $this->actingAs(User::factory()->create())
            ->postJson("/it-job-requests/{$job->id}/confirm", ['rating' => 1])
            ->assertForbidden();

        $this->assertSame('Pending', $job->fresh()->status);
    }
}
