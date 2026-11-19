<?php

namespace Tests\Feature\Mobile;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StudentAssessmentsApiTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private GradingOption $option;
    private GradingCategory $category;
    private User $teacher;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        // Wednesday; week = Mon 2026-12-07 .. Sun 2026-12-13.
        Carbon::setTestNow('2026-12-09 10:00:00');

        $this->sy = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-08-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->option = GradingOption::create(['name' => 'Standard', 'is_active' => true]);
        $this->category = GradingCategory::create([
            'grading_option_id' => $this->option->id, 'name' => 'Written Work', 'code' => 'WW',
            'weight' => 0.5, 'max_assessments' => 5, 'sort_order' => 1,
        ]);
        $this->teacher = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeStudent(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Dela Cruz', 'firstname' => 'Juan', 'sex' => 'M', 'status' => 'active',
        ]);

        return Student::find($id);
    }

    private function tokenFor(Student $student): string
    {
        return $student->createToken('test')->plainTextToken;
    }

    /**
     * Creates a class record (own section/subject), a Q1 quarter, optionally puts
     * $student on its roster, and plots one assessment on $date.
     */
    private function plot(?Student $student, ?string $date, string $title, array $opts = []): ClassRecordAssessment
    {
        $this->seq++;
        $section = Section::create([
            'levelid' => 8, 'sectionname' => 'Sec'.$this->seq, 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUB'.$this->seq,
            'name' => $opts['subject'] ?? 'Subject '.$this->seq,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3,
            'subject_type' => $opts['type'] ?? 'lecture', 'grade_level' => 8,
            'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => 'G-8 Sec'.$this->seq, 'teacher_id' => $this->teacher->id,
            'status' => $opts['status'] ?? 'draft',
        ]);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id,
            'quarter' => 1, 'is_locked' => false,
        ]);
        if ($student) {
            ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
                'family_name' => 'Dela Cruz', 'given_name' => 'Juan', 'sex' => 'M',
                'sequence_number' => 1, 'is_active' => $opts['active'] ?? true,
            ]);
        }

        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_type' => array_key_exists('assessment_type', $opts) ? $opts['assessment_type'] : 'formative', 'is_graded' => true, 'is_major' => $opts['major'] ?? false,
            'assessment_number' => 1, 'title' => $title, 'activity_date' => $date,
            'max_score' => 40, 'sort_order' => 1,
        ]);

        // Multi-date plots: activity_date mirrors the earliest date; every
        // occurrence (primary included) has a class_record_assessment_dates row.
        if (! empty($opts['dates'])) {
            foreach ($opts['dates'] as $i => $d) {
                DB::table('class_record_assessment_dates')->insert([
                    'class_record_assessment_id' => $assessment->id,
                    'activity_date' => $d, 'is_primary' => $i === 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $assessment;
    }

    private function fetch(Student $student)
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->getJson('/api/mobile/student/assessments');
    }

    public function test_returns_this_week_and_upcoming_for_rostered_records(): void
    {
        $student = $this->makeStudent();
        $this->plot($student, '2026-12-10', 'Quiz this week');
        $this->plot($student, '2026-12-14', 'Quiz next Monday');
        $this->plot($student, '2026-12-29', 'Too far out');

        $res = $this->fetch($student)->assertOk();

        $res->assertJsonPath('week.start', '2026-12-07')->assertJsonPath('week.end', '2026-12-13');
        $this->assertSame(['Quiz this week'], array_column($res->json('this_week'), 'title'));
        $this->assertSame(['Quiz next Monday'], array_column($res->json('upcoming'), 'title'));
    }

    public function test_includes_elective_and_science_core_records_outside_homeroom_section(): void
    {
        $student = $this->makeStudent();
        $this->plot($student, '2026-12-10', 'Elective task', ['type' => 'elective', 'subject' => 'Design and Make']);
        $this->plot($student, '2026-12-11', 'Core task', ['type' => 'science_core', 'subject' => 'Science Core']);
        $this->plot($student, '2026-12-12', 'Regular task', ['type' => 'lecture', 'subject' => 'Math 8']);

        $items = collect($this->fetch($student)->assertOk()->json('this_week'))->keyBy('title');

        $this->assertSame('elective', $items['Elective task']['subject_type']);
        $this->assertSame('Design and Make', $items['Elective task']['subject']);
        $this->assertSame('science_core', $items['Core task']['subject_type']);
        $this->assertSame('lecture', $items['Regular task']['subject_type']);
    }

    public function test_excludes_records_the_student_is_not_rostered_on_inactive_rows_archived_records_and_null_dates(): void
    {
        $student = $this->makeStudent();
        $other = $this->makeStudent();
        $this->plot($student, '2026-12-10', 'Mine');
        $this->plot($other, '2026-12-10', 'Someone else');
        $this->plot($student, '2026-12-10', 'Inactive row', ['active' => false]);
        $this->plot($student, '2026-12-10', 'Archived record', ['status' => 'archived']);
        $this->plot($student, null, 'No date');

        $res = $this->fetch($student)->assertOk();

        $this->assertSame(['Mine'], array_column($res->json('this_week'), 'title'));
        $this->assertSame([], $res->json('upcoming'));
    }

    public function test_sunday_belongs_to_the_week_started_previous_monday(): void
    {
        Carbon::setTestNow('2026-12-13 20:00:00'); // Sunday
        $student = $this->makeStudent();
        $this->plot($student, '2026-12-13', 'Sunday task');
        $this->plot($student, '2026-12-14', 'Monday task');

        $res = $this->fetch($student)->assertOk();

        $res->assertJsonPath('week.start', '2026-12-07');
        $this->assertSame(['Sunday task'], array_column($res->json('this_week'), 'title'));
        $this->assertSame(['Monday task'], array_column($res->json('upcoming'), 'title'));
    }

    public function test_student_on_no_roster_returns_empty_lists(): void
    {
        $student = $this->makeStudent();

        $this->fetch($student)->assertOk()->assertJson(['this_week' => [], 'upcoming' => []]);
    }

    public function test_response_has_no_score_fields(): void
    {
        $student = $this->makeStudent();
        $this->plot($student, '2026-12-10', 'Quiz', ['major' => true]);

        $item = $this->fetch($student)->assertOk()->json('this_week.0');

        $keys = array_keys($item);
        sort($keys);
        $expected = ['date', 'id', 'is_graded', 'is_major', 'max_score', 'subject', 'subject_type', 'title', 'type'];
        $this->assertSame($expected, $keys);
        $this->assertTrue($item['is_major']);
        $this->assertSame('2026-12-10', $item['date']);
    }

    public function test_parent_token_is_rejected(): void
    {
        $student = $this->makeStudent();
        $parent = new ParentContact([
            'name' => 'Maria Santos', 'email' => 'maria.assess.parent@gmail.com',
            'password' => Hash::make('password123'), 'status' => 'active',
        ]);
        $parent->id = $student->id;
        $parent->save();
        $token = ParentContact::find($student->id)->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/mobile/student/assessments')
            ->assertForbidden();
    }

    public function test_includes_every_occurrence_date_of_a_multi_date_assessment(): void
    {
        $student = $this->makeStudent();
        // Primary date is last week; the second date falls this week.
        $this->plot($student, '2026-12-03', 'Performance task', ['dates' => ['2026-12-03', '2026-12-08']]);
        // Primary this week, second occurrence in the upcoming window.
        $this->plot($student, '2026-12-07', 'Project', ['dates' => ['2026-12-07', '2026-12-14']]);

        $res = $this->fetch($student)->assertOk();

        $thisWeek = collect($res->json('this_week'))->map(fn ($i) => $i['title'].'@'.$i['date'])->all();
        sort($thisWeek);
        $this->assertSame(['Performance task@2026-12-08', 'Project@2026-12-07'], $thisWeek);
        $this->assertSame(['Project@2026-12-14'], collect($res->json('upcoming'))->map(fn ($i) => $i['title'].'@'.$i['date'])->all());
    }

    public function test_type_falls_back_to_the_category_name_when_assessment_type_is_null(): void
    {
        $student = $this->makeStudent();
        $this->plot($student, '2026-12-10', 'Campus category task', ['assessment_type' => null]);

        $item = $this->fetch($student)->assertOk()->json('this_week.0');

        $this->assertSame('Written Work', $item['type']);
    }
}
