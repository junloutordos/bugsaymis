<?php

namespace Tests\Feature\ClassRecord;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalMonitorTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        Carbon::setTestNow('2026-10-01 08:00:00');
        $this->svc = app(QuarterApprovalService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A teaching assignment + class record for $teacher, so the monitor has a row for them. */
    private function teachingRecord(User $teacher)
    {
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $term = AcademicTerm::where('school_year_id', $this->sy->id)->first();
        $load = FacultyLoad::create(['user_id' => $teacher->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $teacher->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => $term->id, 'assignment_type' => 'teaching', 'subject_id' => $subject->id,
            'section_id' => $section->id, 'load_units' => 3,
        ]);

        return $this->makeRecord($teacher, $section, $subject);
    }

    private function rows(User $viewer): array
    {
        $rows = [];
        $this->actingAs($viewer)->get(route('class-records.monitor.index'))->assertOk()
            ->assertInertia(function ($page) use (&$rows) {
                $rows = $page->toArray()['props']['rows'];
            });

        return $rows;
    }

    public function test_rows_carry_each_quarters_state(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $record = $this->teachingRecord($teacher);
        $this->svc->submit($record, 1, $teacher, null);

        $row = $this->rows($this->cidChief())[0];

        $this->assertSame('awaiting_auh', $row['quarters'][1]);
        $this->assertSame('draft', $row['quarters'][2]);
        $this->assertFalse($row['overdue']);
        $this->assertFalse($row['stranded']);
    }

    public function test_an_approval_stuck_for_five_days_marks_the_row_overdue(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $this->svc->submit($this->teachingRecord($teacher), 1, $teacher, null);

        Carbon::setTestNow('2026-10-07 09:00:00');

        $this->assertTrue($this->rows($this->cidChief())[0]['overdue']);
    }

    public function test_a_stage_with_nobody_to_act_is_flagged_stranded(): void
    {
        $teacher = User::factory()->create();             // no unit head anywhere
        $this->svc->submit($this->teachingRecord($teacher), 1, $teacher, null);

        $this->assertTrue($this->rows($this->cidChief())[0]['stranded']);
    }

    public function test_the_page_reports_when_the_reminders_last_ran(): void
    {
        Cache::forever('class-records.reminders.last-run', '2026-10-01T06:45:00+00:00');
        $last = null;

        $this->actingAs($this->cidChief())->get(route('class-records.monitor.index'))->assertOk()
            ->assertInertia(function ($page) use (&$last) {
                $last = $page->toArray()['props']['remindersLastRun'];
            });

        $this->assertSame('2026-10-01T06:45:00+00:00', $last);
    }
}
