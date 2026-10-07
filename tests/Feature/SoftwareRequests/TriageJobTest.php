<?php

namespace Tests\Feature\SoftwareRequests;

use App\Jobs\SoftwareRequests\TriageSoftwareRequestJob;
use App\Models\SoftwareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TriageJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_hook_marks_the_request_triage_failed_but_leaves_it_decidable(): void
    {
        $r = SoftwareRequest::create([
            'request_no' => 'SWR-2026-0001', 'user_id' => User::factory()->create()->id, 'type' => 'enhancement',
            'title' => 'Faster leave form', 'description' => 'The leave form needs to autosave drafts for users.',
        ]);

        (new TriageSoftwareRequestJob($r->id))->failed(new \RuntimeException('queue timeout'));

        $r->refresh();
        $this->assertSame('failed', $r->triage_status);
        $this->assertSame('queue timeout', $r->triage_error);
        $this->assertContains($r->status, SoftwareRequest::DECIDABLE);
    }
}
