<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\MonthlyReport;
use App\Models\HomeroomAttendance\MonthlyReportLine;
use App\Services\HomeroomAttendance\RosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\SCM\BuildsScmWorld;
use Tests\TestCase;

/**
 * Homeroom rosters and the Record on Attendance and Punctuality list boys then girls, alphabetically —
 * regardless of name casing, stray spaces, or when the student was added to the report.
 */
class RosterOrderTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
    }

    private function enroll(string $last, string $first, string $sex): int
    {
        $id = $this->makeScmStudent($last, $first, $sex);
        $this->enrollScm($id);

        return $id;
    }

    public function test_roster_is_boys_then_girls_and_alphabetical_ignoring_case_spaces_and_accents(): void
    {
        $this->enroll('MARCO', 'Ben', 'Male');
        $this->enroll('Maclang', 'Carl', 'Male');
        $this->enroll('MIOLATA ', 'Dan', 'Male');        // trailing space
        $this->enroll('Nuñez', 'Eli', 'Male');
        $this->enroll('Nava', 'Fred', 'Male');
        $this->enroll('Prieto', 'Gina', 'Female');
        $this->enroll('Pajaron', 'Hana', 'Female');
        $this->enroll('Abad', 'Ivy', 'Female');

        $names = app(RosterService::class)->studentsForSection($this->section->id, $this->sy->id)
            ->map(fn ($s) => trim($s->lastname))->all();

        $this->assertSame(['Maclang', 'MARCO', 'MIOLATA', 'Nava', 'Nuñez', 'Abad', 'Pajaron', 'Prieto'], $names);
    }

    public function test_report_lines_are_listed_in_roster_order_even_when_a_student_was_added_later(): void
    {
        $report = MonthlyReport::create([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'year' => 2026, 'month' => 7, 'status' => 'draft', 'school_days_count' => 10,
        ]);

        // Generated first: Zamora, then a student enrolled afterwards whose line is inserted last.
        $zamora = $this->enroll('Zamora', 'Zed', 'Male');
        $abad = $this->enroll('Abad', 'Al', 'Male');
        $girl = $this->enroll('Cruz', 'Cathy', 'Female');
        foreach ([$zamora, $girl, $abad] as $studentId) {
            MonthlyReportLine::create(['homeroom_monthly_report_id' => $report->id, 'student_id' => $studentId]);
        }

        $order = MonthlyReport::find($report->id)->sortedLines()->pluck('student_id')->all();

        $this->assertSame([$abad, $zamora, $girl], $order);
    }
}
