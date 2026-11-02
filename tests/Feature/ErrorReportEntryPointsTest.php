<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\ErrorReportEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ErrorReportEntryPointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_my_reports_exposes_timeline_events_kind_resolution_and_affected_count(): void
    {
        $user = User::factory()->create();
        $r = ErrorReport::create([
            'report_no' => 'ERR-2026-0001', 'user_id' => $user->id, 'title' => 'How do I file leave', 'description' => 'I cannot find the leave form anywhere',
            'status' => 'resolved', 'priority' => 'low', 'kind' => 'help_request', 'resolution' => 'guidance', 'affected_count' => 1,
        ]);
        ErrorReportEvent::create(['error_report_id' => $r->id, 'type' => 'received', 'created_at' => now()->subMinute()]);
        ErrorReportEvent::create(['error_report_id' => $r->id, 'type' => 'guidance_sent', 'created_at' => now()]);

        $this->actingAs($user)->get(route('error-reports.my'))->assertInertia(fn (Assert $page) => $page
            ->component('ErrorReports/My')
            ->has('reports', 1)
            ->where('reports.0.kind', 'help_request')
            ->where('reports.0.resolution', 'guidance')
            ->where('reports.0.affected_count', 1)
            ->has('reports.0.events', 2)
            ->where('reports.0.events.0.type', 'received')
            ->where('reports.0.events.1.type', 'guidance_sent'));
    }

    public function test_my_reports_does_not_leak_other_users_reports(): void
    {
        $mine = User::factory()->create();
        ErrorReport::create(['report_no' => 'ERR-2026-0002', 'user_id' => User::factory()->create()->id, 'title' => 't',
            'description' => 'someone else report text', 'status' => 'open', 'priority' => 'low']);

        $this->actingAs($mine)->get(route('error-reports.my'))->assertInertia(fn (Assert $page) => $page->has('reports', 0));
    }
}
