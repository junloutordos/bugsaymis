<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\Division;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaStudentScope;
use App\Services\Atlas\Dyna\Tools\GetClassRecordsTool;
use App\Services\Atlas\Dyna\Tools\GetFacultyLoadsTool;
use App\Services\Atlas\Dyna\Tools\GetStudentAttendanceTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AcademicToolsTest extends TestCase
{
    use RefreshDatabase;

    private Division $cid;
    private Division $other;
    private GradingOption $option;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->other = Division::create(['division_name' => 'Admin Division', 'status' => 'active']);
        $this->option = GradingOption::create(['name' => 'Standard']);
    }

    private function person(string $name, ?Division $div = null, string $role = 'Staff'): User
    {
        $u = User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee', 'division_id' => $div?->id]);
        $u->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => $role])->id]);

        return $u->fresh();
    }

    private function record(User $teacher, string $subject, string $section, string $status = 'submitted'): ClassRecord
    {
        return ClassRecord::create(['teacher_id' => $teacher->id, 'grading_option_id' => $this->option->id, 'school_year' => '2026-2027', 'status' => $status, 'subject_name' => $subject, 'year_level_section' => $section]);
    }

    /** One quarter with students; returns [quarter, students]. */
    private function roster(ClassRecord $cr, array $students): array
    {
        $q = ClassRecordQuarter::create(['class_record_id' => $cr->id, 'grading_option_id' => $this->option->id, 'quarter' => 1]);
        $rows = [];
        foreach ($students as $i => [$family, $given]) {
            $rows[] = ClassRecordStudent::create(['class_record_quarter_id' => $q->id, 'student_id' => 1000 + $i + $cr->id * 10, 'family_name' => $family, 'given_name' => $given, 'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => 1]);
        }

        return [$q, $rows];
    }

    private function mark(ClassRecordQuarter $q, ClassRecordStudent $s, string $date, string $status): void
    {
        $dateId = DB::table('class_record_attendance_dates')->where('class_record_quarter_id', $q->id)->where('date', $date)->value('id')
            ?? DB::table('class_record_attendance_dates')->insertGetId(['class_record_quarter_id' => $q->id, 'subject_id' => null, 'date' => $date, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('class_record_attendance_records')->insert(['class_record_attendance_date_id' => $dateId, 'class_record_student_id' => $s->id, 'status' => $status, 'excused_status' => 'n_a', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function rows(array $out, int $i = 0): array
    {
        return collect($out['ui'] ?? [])->where('type', 'table')->values()->get($i)['rows'] ?? [];
    }

    public function test_the_student_scope_follows_the_role(): void
    {
        $scope = app(DynaStudentScope::class);
        $teacher = $this->person('Teacher One', $this->cid);
        $colleague = $this->person('Teacher Two', $this->other);
        $mine = $this->record($teacher, 'Math', 'G7-A');
        $theirs = $this->record($colleague, 'Science', 'G8-B');
        $chief = $this->person('Chief', $this->cid, 'DivisionChief');
        $this->cid->update(['division_chief_id' => $chief->id]);

        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], $scope->classRecordIds($this->person('Admin', null, 'Administrator'))->all());
        $this->assertSame([$mine->id], $scope->classRecordIds($teacher)->all());
        $this->assertSame([$mine->id], $scope->classRecordIds($chief)->all());
        $this->assertSame([], $scope->classRecordIds($this->person('Nobody'))->all());
    }

    public function test_class_records_list_status_and_student_counts_within_scope(): void
    {
        $teacher = $this->person('Teacher One', $this->cid);
        $colleague = $this->person('Teacher Two', $this->other);
        $a = $this->record($teacher, 'Math', 'G7-A', 'checked');
        $b = $this->record($colleague, 'Science', 'G8-B', 'draft');
        $this->roster($a, [['Cruz', 'Juan'], ['Reyes', 'Ana']]);

        $mine = app(GetClassRecordsTool::class)->execute($teacher, []);
        $this->assertCount(1, $this->rows($mine));
        $this->assertSame(2, $this->rows($mine)[0]['students']);
        $this->assertStringNotContainsString('Science', json_encode($mine));

        $all = app(GetClassRecordsTool::class)->execute($this->person('Admin', null, 'Administrator'), ['status' => 'draft']);
        $this->assertCount(1, $this->rows($all));
        $this->assertSame(['checked' => 1, 'draft' => 1], app(GetClassRecordsTool::class)->execute($this->person('Admin2', null, 'Administrator'), [])['count_by_status']);
    }

    public function test_student_attendance_gives_spoken_safe_counts_and_keeps_names_private_on_screen(): void
    {
        $teacher = $this->person('Teacher One', $this->cid);
        $cr = $this->record($teacher, 'Math', 'G7-A');
        [$q, $students] = $this->roster($cr, [['Cruz', 'Juan'], ['Reyes', 'Ana']]);
        $d = now()->toDateString();
        $this->mark($q, $students[0], $d, 'absent');
        $this->mark($q, $students[1], $d, 'present');

        $out = app(GetStudentAttendanceTool::class)->execute($teacher, ['days' => 7]);

        $this->assertSame(1, $out['summary']['absent']);
        $this->assertSame(1, $out['summary']['present']);
        $this->assertStringNotContainsString('Cruz', json_encode(array_diff_key($out, ['ui' => 1]))); // names only in the card or pii
        $this->assertContains('Juan Cruz', (new \App\Services\Atlas\Dyna\DynaPrivacy())->collect($out, $out['ui']));
        $columns = collect($out['ui'])->where('type', 'table')->first()['columns'];
        $this->assertTrue(collect($columns)->firstWhere('key', 'student')['private']);
    }

    public function test_a_teacher_cannot_see_another_teachers_students_and_a_single_student_can_be_found_by_name(): void
    {
        $teacher = $this->person('Teacher One', $this->cid);
        $colleague = $this->person('Teacher Two', $this->other);
        $mine = $this->record($teacher, 'Math', 'G7-A');
        $theirs = $this->record($colleague, 'Science', 'G8-B');
        [$q1, $s1] = $this->roster($mine, [['Cruz', 'Juan']]);
        [$q2, $s2] = $this->roster($theirs, [['Lim', 'Bea']]);
        $d = now()->toDateString();
        $this->mark($q1, $s1[0], $d, 'late');
        $this->mark($q2, $s2[0], $d, 'absent');

        $out = app(GetStudentAttendanceTool::class)->execute($teacher, []);
        $this->assertStringNotContainsString('Bea', json_encode($out));

        $one = app(GetStudentAttendanceTool::class)->execute($teacher, ['student' => 'Juan Cruz']);
        $this->assertCount(1, $this->rows($one));
        $this->assertSame('none', app(GetStudentAttendanceTool::class)->execute($teacher, ['student' => 'Bea Lim'])['match'] ?? 'none');
    }

    public function test_faculty_loads_follow_the_role_scope_and_find_a_teacher_by_name(): void
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]);
        $term = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => '1st Semester']);
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->other);
        FacultyLoad::create(['user_id' => $a->id, 'school_year_id' => $sy->id, 'academic_term_id' => $term->id, 'load_status' => 'overload', 'total_units' => 22, 'teaching_units' => 18]);
        FacultyLoad::create(['user_id' => $b->id, 'school_year_id' => $sy->id, 'academic_term_id' => $term->id, 'load_status' => 'underload', 'total_units' => 9, 'teaching_units' => 9]);
        $chief = $this->person('Chief', $this->cid, 'DivisionChief');
        $this->cid->update(['division_chief_id' => $chief->id]);

        $all = app(GetFacultyLoadsTool::class)->execute($this->person('Admin', null, 'Administrator'), []);
        $this->assertCount(2, $this->rows($all));

        $div = app(GetFacultyLoadsTool::class)->execute($chief, []);
        $this->assertCount(1, $this->rows($div));
        $this->assertStringNotContainsString('Ben Cruz', json_encode($div));

        $byName = app(GetFacultyLoadsTool::class)->execute($this->person('Admin2', null, 'Administrator'), ['employee' => 'Reyes, Ana']);
        $this->assertCount(1, $this->rows($byName));
        $this->assertSame(1, app(GetFacultyLoadsTool::class)->execute($this->person('Admin3', null, 'Administrator'), ['load_status' => 'overload'])['count_by_status']['overload']);
    }
}
