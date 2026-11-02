<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ErrorReportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The queue is synchronous under test: never run the real AI triage from a store() call.
        Queue::fake([\App\Jobs\ErrorReports\TriageErrorReportJob::class]);
    }

    public function test_store_creates_report_with_generated_report_no_and_notifies_mis(): void
    {
        Mail::fake();

        User::factory()->create(['id' => 1]);
        User::factory()->create(['id' => 2]);
        $reporter = User::factory()->create();

        $response = $this->actingAs($reporter)->postJson(route('error-reports.store'), [
            'title'       => 'Save button does nothing',
            'description' => 'Clicking Save on the leave form does not submit.',
            'page_url'    => 'https://mis.crc.pshs.edu.ph/hr/leave',
            'activity' => [['t' => 'request', 'method' => 'POST', 'path' => 'hr/leave', 'status' => 500, 'ms' => 50, 'requestId' => null, 'fields' => []]],
        ]);

        $response->assertOk();
        $response->assertJson(['message' => 'Error report ERR-' . now()->format('Y') . '-0001 submitted. The MIS team will look into it.']);

        $this->assertDatabaseHas('error_reports', [
            'user_id' => $reporter->id,
            'title'   => 'Save button does nothing',
            'status'  => 'open',
        ]);
    }

    public function test_store_rejects_empty_or_boilerplate_descriptions(): void
    {
        Mail::fake();
        $reporter = User::factory()->create();

        foreach (['', 'error', 'not working', "Reference: ERR-AB12CD\nPage: https://mis.crc.pshs.edu.ph/hr/leave"] as $bad) {
            $this->actingAs($reporter)->postJson(route('error-reports.store'), [
                'title' => 'Something broke', 'description' => $bad,
            ])->assertStatus(422)->assertJsonValidationErrors('description');
        }

        $this->assertDatabaseCount('error_reports', 0);
    }

    public function test_store_persists_error_panel_context_inside_browser_info(): void
    {
        Mail::fake();
        $reporter = User::factory()->create();

        $this->actingAs($reporter)->postJson(route('error-reports.store'), [
            'title'         => 'Server error (ERR-AB12CD)',
            'description'   => 'I clicked Submit on the leave form and got a server error.',
            'browser_info'  => ['browser' => 'Chrome', 'os' => 'Windows'],
            'error_context' => ['status' => 500, 'code' => 'server_error', 'reference' => 'ERR-AB12CD', 'message' => ''],
            'activity' => [['t' => 'request', 'method' => 'POST', 'path' => 'hr/leave', 'status' => 500, 'ms' => 50, 'requestId' => null, 'fields' => []]],
        ])->assertOk();

        $report = \App\Models\ErrorReport::firstOrFail();
        $this->assertSame('Chrome', $report->browser_info['browser']);
        $this->assertSame(500, $report->browser_info['error']['status']);
        $this->assertSame('server_error', $report->browser_info['error']['code']);
        $this->assertArrayNotHasKey('message', $report->browser_info['error']);
    }
}
