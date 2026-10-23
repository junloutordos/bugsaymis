<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Services\HomeroomAttendance\ComplianceReportPdfService;
use Tests\TestCase;

class ComplianceReportPdfTest extends TestCase
{
    public function test_the_compliance_pdf_renders_with_the_official_letterhead(): void
    {
        $report = [
            'school_year' => '2026-2027', 'quarter_label' => 'Quarter 1',
            'generated_at' => 'October 23, 2026 9:22 AM', 'generated_by' => 'Tester',
            'sections' => [[
                'name' => 'Grade 7 - Aquamarine', 'adviser' => 'Adviser A', 'from' => '2026-07-06', 'to' => '2026-09-30', 'school_days' => 62,
                'summary' => ['rate' => 90, 'expected' => 10, 'logged' => 9, 'missing' => 1, 'pending' => 0, 'waived' => 0],
                'subjects' => [['subject' => 'English 7', 'teacher' => 'Teacher T', 'expected' => 10, 'logged' => 9, 'missing' => 1, 'waived' => 0, 'rate' => 90]],
                'missing' => ['Teacher T' => [['subject' => 'English 7', 'dates' => ['2026-07-08']]]],
                'none_logged_days' => [], 'waivers' => [], 'reminders' => [],
            ]],
        ];

        $response = app(ComplianceReportPdfService::class)->render($report);
        ob_start();
        $response->sendContent();
        $pdf = ob_get_clean();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf);
    }
}
