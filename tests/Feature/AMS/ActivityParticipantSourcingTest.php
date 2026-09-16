<?php

namespace Tests\Feature\AMS;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class ActivityParticipantSourcingTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_page_only_lists_sections_from_the_current_school_year(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $currentSY = SchoolYear::factory()->create(['is_current' => true]);
        $otherSY = SchoolYear::factory()->create(['is_current' => false]);

        $currentSection = Section::factory()->create(['school_year_id' => $currentSY->id, 'sectionname' => 'Current Section']);
        Section::factory()->create(['school_year_id' => $otherSY->id, 'sectionname' => 'Old Section']);

        $this->actingAs($owner)
            ->get(route('ams.activities.show', $activity))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('sections', 1)
                ->where('sections.0.id', $currentSection->id)
            );
    }

    public function test_show_page_lists_currently_enrolled_students_with_id_number_for_search(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $currentSY = SchoolYear::factory()->create(['is_current' => true]);
        $otherSY = SchoolYear::factory()->create(['is_current' => false]);
        $section = Section::factory()->create(['school_year_id' => $currentSY->id]);

        // `students` is a legacy MyISAM table (non-transactional) — never
        // hardcode a fixed id, and clean up manually since RefreshDatabase's
        // transaction rollback does not cover it.
        $student = Student::forceCreate(['firstname' => 'Juan', 'lastname' => 'Cruz', 'pisaysystemID' => 'PS000000001']);
        $oldStudent = Student::forceCreate(['firstname' => 'Maria', 'lastname' => 'Santos', 'pisaysystemID' => 'PS000000002']);

        try {
            StudentEnrollment::create([
                'student_id' => $student->id, 'school_year_id' => $currentSY->id,
                'section_id' => $section->id, 'grade_level' => 7,
                'status' => 'enrolled', 'enrollment_date' => '2026-06-01',
            ]);
            StudentEnrollment::create([
                'student_id' => $oldStudent->id, 'school_year_id' => $otherSY->id,
                'section_id' => $section->id, 'grade_level' => 7,
                'status' => 'enrolled', 'enrollment_date' => '2020-06-01',
            ]);

            $this->actingAs($owner)
                ->get(route('ams.activities.show', $activity))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->has('students', 1)
                    ->where('students.0.id', $student->id)
                    ->where('students.0.id_number', 'PS000000001')
                );
        } finally {
            $student->delete();
            $oldStudent->delete();
        }
    }

    public function test_adding_an_individual_student_creates_participant_and_attendance_row_and_invites_via_calendar(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $student = Student::forceCreate([
            'firstname' => 'Juan', 'lastname' => 'Cruz',
            'pisaysystemID' => 'PS000000003', 'student_email' => 'juan.cruz@crc.pshs.edu.ph',
        ]);

        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('addAttendees')->once()
            ->with(Mockery::on(fn ($a) => $a->id === $activity->id), ['juan.cruz@crc.pshs.edu.ph']);
        $this->app->instance(GoogleCalendarService::class, $calendar);

        try {
            $this->actingAs($owner)
                ->post(route('ams.activities.participants.add', $activity), [
                    'student_ids' => [$student->id],
                ])
                ->assertRedirect();

            $this->assertDatabaseHas('ams_activity_participants', [
                'activity_id' => $activity->id,
                'participant_id' => $student->id,
                'participant_type' => 'student',
            ]);
            $this->assertDatabaseHas('ams_activity_student_attendance', [
                'activity_id' => $activity->id,
                'participant_id' => $student->id,
            ]);
        } finally {
            $student->delete();
        }
    }

    public function test_adding_a_section_batches_all_its_students_into_a_single_calendar_call(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $currentSY = SchoolYear::factory()->create(['is_current' => true]);
        $section = Section::factory()->create(['school_year_id' => $currentSY->id]);

        $studentA = Student::forceCreate(['firstname' => 'A', 'lastname' => 'One', 'pisaysystemID' => 'PS000000004', 'student_email' => 'a@crc.pshs.edu.ph']);
        $studentB = Student::forceCreate(['firstname' => 'B', 'lastname' => 'Two', 'pisaysystemID' => 'PS000000005', 'student_email' => 'b@crc.pshs.edu.ph']);
        DB::table('section_students')->insert([
            ['sectionid' => $section->id, 'studentid' => $studentA->id],
            ['sectionid' => $section->id, 'studentid' => $studentB->id],
        ]);

        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('addAttendees')->once()
            ->with(Mockery::on(fn ($a) => $a->id === $activity->id), Mockery::on(function ($emails) {
                sort($emails);
                return $emails === ['a@crc.pshs.edu.ph', 'b@crc.pshs.edu.ph'];
            }));
        $this->app->instance(GoogleCalendarService::class, $calendar);

        try {
            $this->actingAs($owner)
                ->post(route('ams.activities.participants.add', $activity), [
                    'section_ids' => [$section->id],
                ])
                ->assertRedirect();
        } finally {
            DB::table('section_students')->whereIn('studentid', [$studentA->id, $studentB->id])->delete();
            $studentA->delete();
            $studentB->delete();
        }
    }

    public function test_adding_an_employee_invites_via_calendar(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $employee = User::factory()->create(['email' => 'employee@crc.pshs.edu.ph']);

        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('addAttendees')->once()
            ->with(Mockery::on(fn ($a) => $a->id === $activity->id), ['employee@crc.pshs.edu.ph']);
        $this->app->instance(GoogleCalendarService::class, $calendar);

        $this->actingAs($owner)
            ->post(route('ams.activities.participants.add', $activity), [
                'employee_ids' => [$employee->id],
            ])
            ->assertRedirect();
    }

    public function test_removing_an_individual_student_deletes_attendance_row_and_calls_remove_attendees(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $student = Student::forceCreate([
            'firstname' => 'Juan', 'lastname' => 'Cruz',
            'pisaysystemID' => 'PS000000006', 'student_email' => 'juan2@crc.pshs.edu.ph',
        ]);
        $participant = ActivityParticipant::create([
            'activity_id' => $activity->id, 'participant_id' => $student->id, 'participant_type' => 'student',
        ]);
        ActivityStudentAttendance::create([
            'activity_id' => $activity->id, 'participant_id' => $student->id,
        ]);

        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('removeAttendees')->once()
            ->with(Mockery::on(fn ($a) => $a->id === $activity->id), ['juan2@crc.pshs.edu.ph']);
        $this->app->instance(GoogleCalendarService::class, $calendar);

        try {
            $this->actingAs($owner)
                ->delete(route('ams.activities.participants.remove', [$activity, $participant]))
                ->assertRedirect();

            $this->assertDatabaseMissing('ams_activity_participants', ['id' => $participant->id]);
            $this->assertDatabaseMissing('ams_activity_student_attendance', [
                'activity_id' => $activity->id, 'participant_id' => $student->id,
            ]);
        } finally {
            $student->delete();
        }
    }

    public function test_show_page_renders_an_individually_added_student_as_its_own_row(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $student = Student::forceCreate([
            'firstname' => 'Juan', 'lastname' => 'Cruz', 'pisaysystemID' => 'PS000000007',
        ]);
        ActivityParticipant::create([
            'activity_id' => $activity->id, 'participant_id' => $student->id, 'participant_type' => 'student',
        ]);
        ActivityStudentAttendance::create([
            'activity_id' => $activity->id, 'participant_id' => $student->id,
            'attended' => 'yes', 'hours_attended' => 4,
        ]);

        try {
            $this->actingAs($owner)
                ->get(route('ams.activities.show', $activity))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->has('participants', 1)
                    ->where('participants.0.type', 'student')
                    ->where('participants.0.label', 'Cruz, Juan')
                    ->where('participants.0.attended', 'yes')
                    ->where('participants.0.hours_attended', '4.00')
                );
        } finally {
            $student->delete();
        }
    }

    public function test_owner_can_save_attendance_for_an_individually_added_student(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);
        $student = Student::forceCreate(['firstname' => 'Juan', 'lastname' => 'Cruz', 'pisaysystemID' => 'PS000000008']);
        $participant = ActivityParticipant::create([
            'activity_id' => $activity->id, 'participant_id' => $student->id, 'participant_type' => 'student',
        ]);
        $attendance = ActivityStudentAttendance::create([
            'activity_id' => $activity->id, 'participant_id' => $student->id, 'attended' => 'no', 'hours_attended' => 0,
        ]);

        try {
            $this->actingAs($owner)
                ->post(route('ams.activities.participants.save-student-attendance', [$activity, $participant]), [
                    'attended' => 'yes',
                    'hours_attended' => 6,
                ])
                ->assertRedirect();

            $attendance->refresh();
            $this->assertSame('yes', $attendance->attended);
            $this->assertSame('6.00', $attendance->hours_attended);
        } finally {
            $student->delete();
        }
    }

    private function makeActivity(User $owner, array $overrides = []): Activity
    {
        return Activity::create(array_merge([
            'user_id' => $owner->id,
            'title' => 'Original Activity',
            'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => '2026-08-10',
            'start_time' => '08:00:00',
            'end_date' => '2026-08-10',
            'end_time' => '17:00:00',
            'total_hours' => '8 hours',
            'venue' => 'Training Hall',
            'resource_person' => 'Facilitator',
            'what_to_bring' => 'Laptop',
        ], $overrides));
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Activities', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'AMS Sourcing Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
