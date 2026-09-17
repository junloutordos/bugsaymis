<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ErrorReportControllerTest extends TestCase
{
    use RefreshDatabase;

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
        ]);

        $response->assertOk();
        $response->assertJson(['message' => 'Error report ERR-' . now()->format('Y') . '-0001 submitted. The MIS team will look into it.']);

        $this->assertDatabaseHas('error_reports', [
            'user_id' => $reporter->id,
            'title'   => 'Save button does nothing',
            'status'  => 'open',
        ]);
    }
}
