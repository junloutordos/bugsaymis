<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ClassRecord\WatPlottingMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WatPlottingMonitorTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private GradingOption $option;
    private GradingCategory $category;
    private Subject $subject;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => 'Full', 'term_type' => 'full_term', 'start_date' => '2025-08-01', 'end_date' => '2026-05-15', 'is_current' => true]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->category = GradingCategory::create(['grading_option_id' => $this->option->id, 'name' => 'Formative', 'code' => 'FA', 'weight' => 1.0, 'max_assessments' => 20, 'sort_order' => 1]);
        $this->subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'MATH8', 'name' => 'Mathematics 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3,
            'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function section(string $name): Section
    {
        return Section::create(['levelid' => 8, 'sectionname' => $name, 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true]);
    }

    private function quarterFor(User $teacher, Section $section): ClassRecordQuarter
    {
        $record = ClassRecord::create([
            'subject_id' => $this->subject->id, 'section_id' => $section->id, 'grading_option_id' => $this->option->id,
            'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name, 'subject_name' => $this->subject->name,
            'year_level_section' => "G-8 {$section->sectionname}", 'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);

        return ClassRecordQuarter::create(['class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1]);
    }

    /** Plot one assessment on $date, stamped as plotted at $plottedAt. */
    private function plot(ClassRecordQuarter $quarter, string $date, string $plottedAt, ?bool $override = null, string $title = 'Quiz'): ClassRecordAssessment
    {
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id, 'assessment_number' => ++$this->seq,
            'title' => $title, 'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'max_score' => 20, 'sort_order' => $this->seq, 'activity_date' => $date, 'plotted_at' => $plottedAt,
        ]);
        $assessment->dates()->create(['activity_date' => $date, 'plotted_at' => $plottedAt, 'plotted_override' => $override, 'is_primary' => true]);

        return $assessment;
    }

    private function admin(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'class-records.admin'], ['module' => 'Class Records', 'description' => 'Admin']);
        $role = Role::create(['name' => 'CRAdmin_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function report(?array $sections = null): array
    {
        $svc = app(WatPlottingMonitorService::class);
        $period = $svc->resolvePeriod($this->sy, ['type' => 'range', 'from' => '2025-12-01', 'to' => '2025-12-31']);

        return $svc->report($this->sy, $period, $sections);
    }

    public function test_status_is_judged_against_the_wednesday_noon_deadline(): void
    {
        // Week of Mon 2025-12-08 → deadline Wed 2025-12-03 12:00 (Manila).
        $teacher = User::factory()->create();
        $q = $this->quarterFor($teacher, $this->section('Ruby'));
        $this->plot($q, '2025-12-08', '2025-11-20 09:00:00');             // 13 days early
        $this->plot($q, '2025-12-08', '2025-12-02 10:00:00');             // day before
        $this->plot($q, '2025-12-08', '2025-12-03 12:00:00');             // exactly on the deadline
        $this->plot($q, '2025-12-08', '2025-12-03 12:01:00');             // one minute late
        $this->plot($q, '2025-12-15', '2025-12-10 08:00:00');             // next week, deadline Dec 10 12:00 → advance? no: 4h before = on time

        $byStatus = $this->report()['plots']->countBy('status')->all();

        $this->assertSame(1, $byStatus['advance'] ?? 0);
        $this->assertSame(3, $byStatus['on_time'] ?? 0);
        $this->assertSame(1, $byStatus['late'] ?? 0);
    }

    public function test_admin_and_revision_window_plots_are_excused_not_late(): void
    {
        $teacher = User::factory()->create();
        $q = $this->quarterFor($teacher, $this->section('Ruby'));
        $this->plot($q, '2025-12-08', '2025-12-05 09:00:00', true);   // admin / revision entry, after the deadline
        $this->plot($q, '2025-12-08', '2025-12-05 09:00:00', false);  // ordinary late entry

        $report = $this->report();

        $this->assertSame(['excused' => 1, 'late' => 1], $report['plots']->countBy('status')->sortKeys()->all());
        $this->assertSame(100.0, (float) $report['teachers'][0]['late_pct']); // the excused plot is not in the denominator
    }

    public function test_several_dates_of_one_assessment_in_a_week_count_once(): void
    {
        $teacher = User::factory()->create();
        $q = $this->quarterFor($teacher, $this->section('Ruby'));
        $assessment = $this->plot($q, '2025-12-08', '2025-11-20 09:00:00');
        $assessment->dates()->create(['activity_date' => '2025-12-10', 'plotted_at' => '2025-11-20 09:00:00', 'is_primary' => false]);

        $this->assertCount(1, $this->report()['plots']);
    }

    public function test_habit_labels_need_enough_plots_and_use_the_fifty_percent_rule(): void
    {
        $late = User::factory()->create();
        $early = User::factory()->create();
        $few = User::factory()->create();
        $lateQ = $this->quarterFor($late, $this->section('Ruby'));
        $earlyQ = $this->quarterFor($early, $this->section('Opal'));
        $fewQ = $this->quarterFor($few, $this->section('Jade'));

        foreach (range(1, 6) as $i) {
            $this->plot($lateQ, '2025-12-08', $i <= 4 ? '2025-12-04 09:00:00' : '2025-11-20 09:00:00');   // 4 of 6 late
            $this->plot($earlyQ, '2025-12-08', '2025-11-20 09:00:00');
        }
        $this->plot($fewQ, '2025-12-08', '2025-12-04 09:00:00');

        $habits = collect($this->report()['teachers'])->pluck('habit', 'teacher_id');

        $this->assertSame('usually_late', $habits[$late->id]);
        $this->assertSame('consistently_early', $habits[$early->id]);
        $this->assertSame('not_enough_data', $habits[$few->id]);
    }

    public function test_coverage_flags_a_section_the_teacher_did_not_plot(): void
    {
        $teacher = User::factory()->create();
        $plotted = $this->quarterFor($teacher, $this->section('Ruby'));
        $this->quarterFor($teacher, $this->section('Opal')); // handled, never plotted
        $this->plot($plotted, '2025-12-08', '2025-11-20 09:00:00');

        $coverage = $this->report()['teachers'][0]['coverage'];

        $this->assertFalse($coverage['complete']);
        $this->assertSame(1, $coverage['sections_plotted']);
        $this->assertSame(2, $coverage['sections_total']);
        $this->assertSame(['G8 Opal'], $coverage['subjects'][0]['missing_sections']);
    }

    public function test_coverage_is_complete_when_every_section_has_the_same_assessment_day(): void
    {
        $teacher = User::factory()->create();
        $a = $this->quarterFor($teacher, $this->section('Ruby'));
        $b = $this->quarterFor($teacher, $this->section('Opal'));
        $this->plot($a, '2025-12-08', '2025-11-20 09:00:00');
        $this->plot($b, '2025-12-08', '2025-11-20 09:00:00');

        $this->assertTrue($this->report()['teachers'][0]['coverage']['complete']);
    }

    public function test_period_resolution_covers_week_month_semester_and_year(): void
    {
        $svc = app(WatPlottingMonitorService::class);

        $week = $svc->resolvePeriod($this->sy, ['type' => 'week', 'week' => '2025-12-10']);
        $this->assertSame(['2025-12-08', '2025-12-14'], [$week['from'], $week['to']]);

        $month = $svc->resolvePeriod($this->sy, ['type' => 'month', 'month' => '2025-12']);
        $this->assertSame(['2025-12-01', '2025-12-31'], [$month['from'], $month['to']]);

        $year = $svc->resolvePeriod($this->sy, ['type' => 'year']);
        $this->assertSame(['2025-08-01', '2026-05-15'], [$year['from'], $year['to']]);

        $first = $svc->resolvePeriod($this->sy, ['type' => 'semester', 'semester' => 1]);
        $second = $svc->resolvePeriod($this->sy, ['type' => 'semester', 'semester' => 2]);
        $this->assertSame('2025-08-01', $first['from']);
        $this->assertSame('2026-05-15', $second['to']);
        $this->assertLessThan($second['from'], $first['to']);
    }

    public function test_an_admin_plot_is_recorded_as_an_override_with_the_plotter(): void
    {
        $admin = $this->admin();
        $q = $this->quarterFor($admin, $this->section('Ruby'));
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $q->id, 'grading_category_id' => $this->category->id, 'assessment_number' => 1, 'title' => 'Quiz',
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false, 'max_score' => 20, 'sort_order' => 1,
        ]);

        $this->actingAs($admin);
        $assessment->syncActivityDates(['2025-12-08']);

        $date = $assessment->dates()->first();
        $this->assertTrue($date->plotted_override);
        $this->assertSame($admin->id, (int) $date->plotted_by_id);
    }

    public function test_only_admins_acidaa_and_coordinators_can_open_the_page_and_exports(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher)->get(route('class-records.wat.monitoring'))->assertForbidden();
        $this->actingAs($teacher)->get(route('class-records.wat.monitoring.pdf'))->assertForbidden();

        $admin = $this->admin();
        $q = $this->quarterFor($teacher, $this->section('Ruby'));
        $this->plot($q, '2025-12-08', '2025-11-20 09:00:00');
        $query = ['type' => 'range', 'from' => '2025-12-01', 'to' => '2025-12-31'];

        $this->actingAs($admin)->get(route('class-records.wat.monitoring', $query))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('ClassRecord/Wat/Monitoring')
                ->where('report.kpis.countable', 1)->where('viewerRole', 'acidaa'));

        $pdf = $this->actingAs($admin)->get(route('class-records.wat.monitoring.pdf', $query));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        $this->actingAs($admin)->get(route('class-records.wat.monitoring.xlsx', $query))->assertOk();

        $this->actingAs($admin)->getJson(route('class-records.wat.monitoring.teacher', ['teacher' => $teacher->id] + $query))
            ->assertOk()->assertJsonCount(1, 'plots')->assertJsonPath('plots.0.status', 'advance');
    }
}
