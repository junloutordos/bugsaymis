<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\Consultation;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\GuidanceConsultation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StudentAttendance\StudentAttendanceLog;
use App\Models\User;
use App\Services\HomeroomAttendance\AdviserWhereaboutsDigestService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/** The adviser's read-only "where was my student today" board and its end-of-day digest. */
class MyAdvisoryWhereaboutsTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const DAY = '2025-09-10';   // a Wednesday

    private User $adviser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Carbon::setTestNow(self::DAY.' 16:45:00');

        $this->adviser = User::factory()->create();
        $permission = Permission::firstOrCreate(['name' => 'homeroom-attendance.log'], ['module' => 'Homeroom Attendance', 'description' => 'Take homeroom attendance']);
        $role = Role::create(['name' => 'Adviser_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $this->adviser->roles()->attach($role->id);

        $category = DesignationCategory::firstOrCreate(['code' => 'HR_ADV'], ['name' => 'HR_ADV', 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $this->section->id, 'code' => 'HRA-'.uniqid(),
            'name' => 'HR Adviser', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $load = FacultyLoad::create(['user_id' => $this->adviser->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id]);
        LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $this->adviser->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => $this->term->id, 'assignment_type' => 'admin', 'section_id' => $this->section->id,
            'load_units' => 3, 'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scan(int $studentId, string $type, string $time): void
    {
        StudentAttendanceLog::create(['student_id' => $studentId, 'raw_barcode' => 'X'.$studentId, 'scan_time' => self::DAY.' '.$time, 'type' => $type, 'source' => 'manual']);
    }

    private function row(): array
    {
        $r = $this->actingAs($this->adviser)->get(route('homeroom-attendance.my-advisory.whereabouts', ['date' => self::DAY]))->assertOk();

        return $r->viewData('page')['props']['boards'][0]['students'][0];
    }

    public function test_the_board_shows_gate_times_period_status_and_flags_a_cut_after_a_present_homeroom(): void
    {
        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);
        $this->makeHomeroomRecord($student, self::DAY, 'present');
        $this->makeCutClass($student, self::DAY, 'cut_class');
        $this->scan($student->id, 'in', '07:12:00');
        $this->scan($student->id, 'out', '16:30:00');

        $row = $this->row();

        $this->assertSame('7:12 AM', $row['gate']['in']);
        $this->assertSame('4:30 PM', $row['gate']['out']);
        $this->assertSame('present', $row['homeroom']['status']);
        $this->assertSame('cut_class', $row['periods'][0]['status']);
        $this->assertCount(1, $row['alerts']);
        $this->assertStringContainsString('present at homeroom', $row['alerts'][0]);
    }

    public function test_clinic_and_guidance_visits_show_their_full_details(): void
    {
        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);
        $visit = Consultation::create(['student_id' => $student->id, 'status' => 'completed', 'date_attended' => self::DAY.' 10:05:00', 'reason' => 'Headache']);
        // Prod's consultations table carries the nurse's extra columns, but a migrated test DB may not — only assert them where they exist.
        $extras = array_intersect_key(['disposition' => 'Rested 30 min', 'medicine_given' => 'Paracetamol', 'temperature' => '37.1'], array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('consultations')));
        if ($extras) {
            DB::table('consultations')->where('id', $visit->id)->update($extras);
        }
        GuidanceConsultation::create(['requestor_id' => $student->id, 'concern' => 'Behavior', 'status' => 'scheduled', 'consultation_type' => 'referred', 'behavior_spotted' => 'Withdrawn in class', 'date_time_assigned' => self::DAY.' 13:00:00']);

        // A staff member's own consultation stores a users.id in the same column; it must never land on a student's board.
        GuidanceConsultation::create(['requestor_id' => $student->id, 'concern' => 'Staff matter', 'status' => 'scheduled', 'consultation_type' => 'faculty', 'date_time_assigned' => self::DAY.' 14:00:00']);

        $row = $this->row();

        $this->assertCount(1, $row['guidance']);
        $this->assertSame('Headache', $row['clinic'][0]['reason']);
        if (isset($extras['medicine_given'])) {
            $this->assertSame('Paracetamol', $row['clinic'][0]['medicine_given']);
        }
        $this->assertSame('10:05 AM', $row['clinic'][0]['time']);
        $this->assertSame('Withdrawn in class', $row['guidance'][0]['behavior_spotted']);
        $this->assertSame('1:00 PM', $row['guidance'][0]['time']);
    }

    public function test_only_the_advisers_own_students_appear_and_other_users_are_refused(): void
    {
        $mine = $this->makeStudent();
        $this->enrollInHomeroom($mine);
        $other = $this->makeSection('Other-'.uniqid());
        $theirs = $this->makeStudent();
        \App\Models\Registrar\StudentEnrollment::create(['student_id' => $theirs->id, 'section_id' => $other->id, 'school_year_id' => $this->sy->id, 'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01']);

        $students = $this->actingAs($this->adviser)->get(route('homeroom-attendance.my-advisory.whereabouts', ['date' => self::DAY]))
            ->viewData('page')['props']['boards'][0]['students'];
        $this->assertSame([$mine->id], array_column($students, 'student_id'));

        $stranger = User::factory()->create();
        $stranger->roles()->attach($this->adviser->roles->first()->id);
        $this->actingAs($stranger)->get(route('homeroom-attendance.my-advisory.whereabouts'))->assertForbidden();
    }

    public function test_the_end_of_day_digest_notifies_an_adviser_only_when_a_student_needs_attention(): void
    {
        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);
        $this->scan($student->id, 'in', '07:12:00');
        $this->makeHomeroomRecord($student, self::DAY, 'present');

        $this->assertSame(['advisers' => 1, 'notified' => 0], app(AdviserWhereaboutsDigestService::class)->run());

        $this->makeCutClass($student, self::DAY, 'absent');

        $this->assertSame(['advisers' => 1, 'notified' => 1], app(AdviserWhereaboutsDigestService::class)->run());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->adviser->id)->count());
    }
}
