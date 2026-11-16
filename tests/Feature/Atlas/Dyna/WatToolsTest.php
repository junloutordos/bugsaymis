<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\Division;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\GetMyWatTool;
use App\Services\Atlas\Dyna\Tools\GetWatPlottingMonitorTool;
use App\Services\Atlas\Dyna\Tools\GetWatStatusTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WatToolsTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private GradingOption $option;
    private GradingCategory $category;
    private Subject $subject;
    private Division $cid;
    private Division $other;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => 'Full', 'term_type' => 'full_term', 'start_date' => '2025-08-01', 'end_date' => '2026-05-15', 'is_current' => true]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->category = GradingCategory::create(['grading_option_id' => $this->option->id, 'name' => 'Formative', 'code' => 'FA', 'weight' => 1.0, 'max_assessments' => 20, 'sort_order' => 1]);
        $this->subject = Subject::create(['school_year_id' => $this->sy->id, 'code' => 'MATH8', 'name' => 'Mathematics 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true]);
        $this->cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->other = Division::create(['division_name' => 'Admin Division', 'status' => 'active']);
        $this->travelTo(\Carbon\Carbon::parse('2025-12-10 09:00', 'Asia/Manila'));
    }

    private function person(string $name, ?Division $div = null, string $role = 'Staff', array $perms = []): User
    {
        $u = User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee', 'division_id' => $div?->id]);
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($perms as $p) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'Class Records', 'description' => $p])->id]);
        }
        $u->roles()->syncWithoutDetaching([$r->id]);

        return $u->fresh();
    }

    private function section(string $name): Section
    {
        return Section::create(['levelid' => 8, 'sectionname' => $name, 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true]);
    }

    private function quarterFor(User $teacher, Section $section): ClassRecordQuarter
    {
        $record = ClassRecord::create(['subject_id' => $this->subject->id, 'section_id' => $section->id, 'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $this->subject->name, 'year_level_section' => "G-8 {$section->sectionname}", 'teacher_id' => $teacher->id, 'status' => 'draft']);

        return ClassRecordQuarter::create(['class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1]);
    }

    private function plot(ClassRecordQuarter $q, string $date, ?string $plottedAt, string $title = 'Quiz'): ClassRecordAssessment
    {
        $a = ClassRecordAssessment::create(['class_record_quarter_id' => $q->id, 'grading_category_id' => $this->category->id, 'assessment_number' => ++$this->seq, 'title' => $title,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false, 'max_score' => 20, 'sort_order' => $this->seq, 'activity_date' => $date, 'plotted_at' => $plottedAt]);
        $a->dates()->create(['activity_date' => $date, 'plotted_at' => $plottedAt, 'plotted_override' => null, 'is_primary' => true]);

        return $a;
    }

    private function rows(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table')['rows'] ?? [];
    }

    public function test_the_plotting_monitor_matches_the_pages_rules_for_a_class_records_administrator(): void
    {
        $admin = $this->person('Admin Person', null, 'CRAdmin', ['class-records.admin']);
        $punctual = $this->person('Ana Reyes', $this->cid);
        $slow = $this->person('Ben Cruz', $this->other);
        $q1 = $this->quarterFor($punctual, $this->section('Ruby'));
        $q2 = $this->quarterFor($slow, $this->section('Jade'));
        // Week of Mon 2025-12-08: deadline Wed 2025-12-03 12:00 Manila.
        $this->plot($q1, '2025-12-08', '2025-11-20 09:00:00');
        $this->plot($q2, '2025-12-08', '2025-12-05 09:00:00');

        $out = app(GetWatPlottingMonitorTool::class)->execute($admin, ['type' => 'range', 'from' => '2025-12-01', 'to' => '2025-12-31']);

        $this->assertSame('all sections', $out['showing_for']);
        $this->assertSame(2, $out['kpis']['plots']);
        $rows = collect($this->rows($out));
        $this->assertEquals(100.0, $rows->first(fn ($r) => stripos($r['teacher'], 'Reyes') !== false)['advance_pct']);
        $this->assertEquals(100.0, $rows->first(fn ($r) => stripos($r['teacher'], 'Cruz') !== false)['late_pct']);
    }

    public function test_ocd_sees_everything_a_division_chief_only_their_divisions_teachers_and_staff_nothing(): void
    {
        $ocd = $this->person('OCD Person', null, 'OCD');
        $chief = $this->person('Chief Person', $this->cid, 'DivisionChief');
        $this->cid->update(['division_chief_id' => $chief->id]);
        $mine = $this->person('Ana Reyes', $this->cid);
        $theirs = $this->person('Ben Cruz', $this->other);
        $this->plot($this->quarterFor($mine, $this->section('Ruby')), '2025-12-08', '2025-11-20 09:00:00');
        $this->plot($this->quarterFor($theirs, $this->section('Jade')), '2025-12-08', '2025-12-05 09:00:00');
        $period = ['type' => 'range', 'from' => '2025-12-01', 'to' => '2025-12-31'];

        $this->assertCount(2, $this->rows(app(GetWatPlottingMonitorTool::class)->execute($ocd, $period)));

        $forChief = app(GetWatPlottingMonitorTool::class)->execute($chief, $period);
        $this->assertCount(1, $this->rows($forChief));
        $this->assertStringNotContainsStringIgnoringCase('Cruz', json_encode($forChief));
        $this->assertSame('CID', $forChief['showing_for']);

        $this->assertArrayHasKey('error', app(GetWatPlottingMonitorTool::class)->execute($this->person('Plain Staff'), $period));
    }

    public function test_the_monitor_can_narrow_to_one_teacher_and_refuses_a_bad_period(): void
    {
        $admin = $this->person('Admin Person', null, 'CRAdmin', ['class-records.admin']);
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->other);
        $this->plot($this->quarterFor($a, $this->section('Ruby')), '2025-12-08', '2025-11-20 09:00:00');
        $this->plot($this->quarterFor($b, $this->section('Jade')), '2025-12-08', '2025-12-05 09:00:00');

        $one = app(GetWatPlottingMonitorTool::class)->execute($admin, ['type' => 'range', 'from' => '2025-12-01', 'to' => '2025-12-31', 'teacher' => 'Cruz, Ben']);
        $this->assertCount(1, $this->rows($one));
        $this->assertArrayHasKey('error', app(GetWatPlottingMonitorTool::class)->execute($admin, ['type' => 'range', 'from' => '2025-12-31', 'to' => '2025-12-01']));
    }

    public function test_the_status_tool_lists_reviews_by_scope(): void
    {
        $admin = $this->person('Admin Person', null, 'Administrator');
        $coord = $this->person('Coord One', $this->cid);
        $coord2 = $this->person('Coord Two', $this->other);
        $s1 = $this->section('Ruby');
        $s2 = $this->section('Jade');
        foreach ([[$s1, $coord, 'submitted'], [$s2, $coord2, 'draft']] as [$sec, $c, $st]) {
            DB::table('wat_reviews')->insert(['section_id' => $sec->id, 'school_year_id' => $this->sy->id, 'week_start' => '2025-12-08', 'status' => $st, 'cycle' => 1, 'coordinator_user_id' => $c->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        $all = app(GetWatStatusTool::class)->execute($admin, []);
        $this->assertCount(2, $this->rows($all));
        $this->assertSame(['submitted' => 1, 'draft' => 1], $all['count_by_status']);

        $mine = app(GetWatStatusTool::class)->execute($coord, []);
        $this->assertCount(1, $this->rows($mine));
        $this->assertStringNotContainsString('Jade', json_encode($mine));

        $this->assertCount(1, $this->rows(app(GetWatStatusTool::class)->execute($admin, ['status' => 'draft'])));
    }

    public function test_my_wat_shows_my_plots_and_what_is_not_plotted_yet(): void
    {
        $me = $this->person('Ana Reyes', $this->cid);
        $other = $this->person('Ben Cruz', $this->other);
        $q = $this->quarterFor($me, $this->section('Ruby'));
        $this->plot($q, '2025-12-08', '2025-12-02 10:00:00', 'Quiz 1');
        $this->plot($q, '2025-12-09', null, 'Quiz 2 unplotted');
        $this->plot($this->quarterFor($other, $this->section('Jade')), '2025-12-08', '2025-12-02 10:00:00', 'Not mine');

        $out = app(GetMyWatTool::class)->execute($me, ['type' => 'range', 'from' => '2025-12-01', 'to' => '2025-12-31']);

        $this->assertSame(1, $out['plotted']);
        $this->assertSame(1, $out['not_plotted']);
        $this->assertStringContainsString('Quiz 2 unplotted', json_encode($out));
        $this->assertStringNotContainsString('Not mine', json_encode($out));
    }
}
