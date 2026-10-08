<?php

namespace Tests\Feature\SoftwareRequests;

use App\Models\SoftwareRequest;
use App\Models\SoftwareRequestAttachment;
use App\Models\SoftwareRequestEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_round_trips_attachments_events_and_triage_json(): void
    {
        $user = User::factory()->create();

        $r = SoftwareRequest::create([
            'request_no'  => 'SWR-2026-0001',
            'user_id'     => $user->id,
            'type'        => 'new_module',
            'title'       => 'Visitor logbook',
            'description' => 'We need a digital visitor logbook for the guard house.',
            'triage'      => ['summary' => 'x', 'effort' => 'M'],
        ]);

        $r->attachments()->create([
            'kind' => 'flowchart', 'original_name' => 'flow.png', 'mime' => 'image/png', 'size' => 10, 's3_key' => 'k',
        ]);
        $r->events()->create(['type' => 'submitted', 'user_id' => $user->id]);

        $r = $r->fresh();
        $this->assertSame('submitted', $r->status);
        $this->assertSame('pending', $r->triage_status);
        $this->assertSame('normal', $r->urgency);
        $this->assertSame('M', $r->triage['effort']);
        $this->assertInstanceOf(SoftwareRequestAttachment::class, $r->attachments->first());
        $this->assertInstanceOf(SoftwareRequestEvent::class, $r->events->first());
        $this->assertTrue($r->reporter->is($user));
        $this->assertContains('submitted', SoftwareRequest::DECIDABLE);
        $this->assertNotContains('approved', SoftwareRequest::DECIDABLE);
    }
}
