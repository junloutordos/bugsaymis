<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Models\Meetings\MeetingMinutes;
use App\Models\User;
use App\Services\Meetings\MeetingPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingExportTest extends TestCase
{
    use RefreshDatabase;

    private function build(string $status = 'approved', string $summary = 'Budget reviewed.'): array
    {
        $org = User::factory()->create(['name' => 'Maria Santos']);
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'Budget Review', 'venue' => 'Conference Room', 'status' => 'ready', 'started_at' => now()]);
        $m->participants()->create(['user_id' => $org->id]);
        $m->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 65000, 'end_ms' => 70000, 'text' => 'Please prepare the report.']);
        $min = MeetingMinutes::create(['meeting_id' => $m->id, 'revision' => 1, 'status' => $status, 'generated_by' => 'ai',
            'approved_by' => $status === 'approved' ? $org->id : null, 'approved_at' => $status === 'approved' ? now() : null,
            'content' => ['summary' => $summary, 'agenda_items' => [['title' => 'Budget', 'discussion' => 'Talked.']],
                'decisions' => [['text' => 'Approve budget', 'source_ms' => 1000]], 'next_meeting' => null]]);
        $min->actionItems()->create(['meeting_id' => $m->id, 'task' => 'Prepare report', 'owner_id' => $org->id, 'due_date' => '2026-10-10']);

        return [$org, $m, $min];
    }

    public function test_pdf_is_generated(): void
    {
        [, $m, $min] = $this->build();
        $pdf = app(MeetingPdfService::class)->render($m, $min, true);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2000, strlen($pdf));
    }

    public function test_view_escapes_hostile_text_and_marks_drafts(): void
    {
        [, $m, $min] = $this->build('draft', '<script>alert(1)</script> & "quotes"');
        $html = view('meetings.minutes-pdf', app(MeetingPdfService::class)->viewData($m, $min, true))->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('DRAFT', $html);
        $this->assertStringContainsString('Maria Santos', $html);
        $this->assertStringContainsString('Prepare report', $html);
        $this->assertStringContainsString('October 10, 2026', $html);
    }

    public function test_pdf_endpoint_requires_view_access_and_logs_the_export(): void
    {
        [$org, $m] = $this->build();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('meetings.export.pdf', $m->id))->assertForbidden();
        $r = $this->actingAs($org)->get(route('meetings.export.pdf', $m->id));
        $r->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertSame(1, MeetingAccessLog::where('meeting_id', $m->id)->where('action', 'export')->count());
    }

    public function test_export_404s_without_minutes(): void
    {
        $org = User::factory()->create();
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now()]);
        $this->actingAs($org)->get(route('meetings.export.pdf', $m->id))->assertNotFound();
    }
}
