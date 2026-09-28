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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityRosterWithdrawnStudentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_withdrawn_student_does_not_appear_in_the_activity_roster(): void
    {
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $section = Section::create([
            'levelid' => 7, 'sectionname' => 'Lithium', 'syid' => 2026,
            'school_year_id' => $schoolYear->id, 'capacity' => 30, 'is_active' => true,
        ]);

        $activeId = DB::table('students')->insertGetId(['lastname' => 'Cruz', 'firstname' => 'Ben', 'sex' => 'Male', 'status' => 'active']);
        $withdrawnId = DB::table('students')->insertGetId(['lastname' => 'Reyes', 'firstname' => 'Ana', 'sex' => 'Female', 'status' => 'Withdrawn']);

        DB::table('section_students')->insert([
            ['studentid' => $activeId, 'sectionid' => $section->id, 'levelid' => 7, 'syid' => 2026],
            ['studentid' => $withdrawnId, 'sectionid' => $section->id, 'levelid' => 7, 'syid' => 2026],
        ]);

        StudentEnrollment::create([
            'student_id' => $activeId, 'school_year_id' => $schoolYear->id, 'section_id' => $section->id,
            'grade_level' => 7, 'enrollment_type' => 'returning', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
        StudentEnrollment::create([
            'student_id' => $withdrawnId, 'school_year_id' => $schoolYear->id, 'section_id' => $section->id,
            'grade_level' => 7, 'enrollment_type' => 'returning', 'status' => 'withdrawn', 'enrollment_date' => '2026-07-20',
        ]);

        $owner = $this->userWithPermission('activities.manage');

        $activity = Activity::create([
            'user_id' => $owner->id,
            'title' => 'Science Fair',
            'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => '2026-09-01',
            'start_time' => '08:00:00',
            'end_date' => '2026-09-01',
            'end_time' => '17:00:00',
            'total_hours' => '8 hours',
            'venue' => 'Gymnasium',
            'resource_person' => 'Facilitator',
            'what_to_bring' => 'Project materials',
        ]);
        $participant = ActivityParticipant::create([
            'activity_id' => $activity->id, 'participant_id' => $section->id, 'participant_type' => 'section',
        ]);
        // Normally seeded by ActivityController::addParticipants() when a section
        // is added as a participant — created directly here since this test only
        // needs the roster-viewing endpoint, not the full add-participant flow.
        ActivityStudentAttendance::create(['activity_id' => $activity->id, 'participant_id' => $activeId]);
        ActivityStudentAttendance::create(['activity_id' => $activity->id, 'participant_id' => $withdrawnId]);

        $response = $this->actingAs($owner)
            ->getJson(route('ams.activities.participants.students', [$activity->id, $participant->id]));

        $response->assertOk();
        $ids = collect($response->json())->pluck('id');
        $this->assertTrue($ids->contains($activeId));
        $this->assertFalse($ids->contains($withdrawnId));
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Activities', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'AMS Withdrawal Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
