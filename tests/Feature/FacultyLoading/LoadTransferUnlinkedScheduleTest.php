<?php

namespace Tests\Feature\FacultyLoading;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\Classroom;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use App\Services\FacultyLoading\LoadBalancingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ERR-2026-0191: a class_schedules row with no load_assignment_id stayed with
 * the old teacher after a load transfer, so the new teacher's schedule lacked it.
 */
class LoadTransferUnlinkedScheduleTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Classroom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->room = Classroom::create(['school_year_id' => $this->sy->id, 'name' => 'Room 1', 'code' => 'R1', 'classroom_type' => 'lecture', 'capacity' => 40, 'is_available' => true]);
    }

    private function faculty(): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $load = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'teaching_units' => 0, 'total_units' => 0, 'full_load_threshold' => 18, 'load_status' => 'underload',
        ]);

        return [$user, $load];
    }

    private function subject(string $code): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => $code, 'name' => $code, 'credit_units' => 3,
            'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 10,
            'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function section(string $name): Section
    {
        return Section::create(['levelid' => 10, 'sectionname' => $name, 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true]);
    }

    private function assignment(User $user, FacultyLoad $load, Subject $subject, Section $section): LoadAssignment
    {
        return LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3,
        ]);
    }

    private function slot(User $user, Subject $subject, Section $section, string $day, string $start, ?int $assignmentId): ClassSchedule
    {
        return ClassSchedule::create([
            'load_assignment_id' => $assignmentId, 'user_id' => $user->id, 'subject_id' => $subject->id, 'section_id' => $section->id,
            'classroom_id' => $this->room->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'entry_type' => 'class', 'session_type' => 'regular', 'status' => 'active',
            'day_of_week' => $day, 'start_time' => $start, 'end_time' => date('H:i:s', strtotime($start) + 3000),
        ]);
    }

    public function test_transfer_moves_an_unlinked_slot_and_links_it_to_the_assignment(): void
    {
        [$from, $fromLoad] = $this->faculty();
        [$to] = $this->faculty();
        $subject = $this->subject('PHY2');
        $section = $this->section('Electron');
        $assignment = $this->assignment($from, $fromLoad, $subject, $section);
        $linked = $this->slot($from, $subject, $section, 'Monday', '15:10:00', $assignment->id);
        $unlinked = $this->slot($from, $subject, $section, 'Tuesday', '13:50:00', null);

        app(LoadBalancingService::class)->applyTransfer($assignment->id, $to->id);

        $this->assertSame($to->id, $linked->fresh()->user_id);
        $this->assertSame($to->id, $unlinked->fresh()->user_id);
        $this->assertSame($assignment->id, $unlinked->fresh()->load_assignment_id);
    }

    public function test_transfer_leaves_unrelated_unlinked_slots_alone(): void
    {
        [$from, $fromLoad] = $this->faculty();
        [$to] = $this->faculty();
        $subject = $this->subject('PHY2');
        $otherSubject = $this->subject('CHEM2');
        $section = $this->section('Electron');
        $otherSection = $this->section('Proton');
        $assignment = $this->assignment($from, $fromLoad, $subject, $section);
        $this->slot($from, $subject, $section, 'Monday', '15:10:00', $assignment->id);
        $otherSubjectSlot = $this->slot($from, $otherSubject, $section, 'Tuesday', '13:50:00', null);
        $otherSectionSlot = $this->slot($from, $subject, $otherSection, 'Wednesday', '13:50:00', null);

        app(LoadBalancingService::class)->applyTransfer($assignment->id, $to->id);

        $this->assertSame($from->id, $otherSubjectSlot->fresh()->user_id);
        $this->assertSame($from->id, $otherSectionSlot->fresh()->user_id);
        $this->assertNull($otherSubjectSlot->fresh()->load_assignment_id);
    }

    public function test_transfer_does_not_take_another_teachers_unlinked_slot(): void
    {
        [$from, $fromLoad] = $this->faculty();
        [$to] = $this->faculty();
        [$third] = $this->faculty();
        $subject = $this->subject('PHY2');
        $section = $this->section('Electron');
        $assignment = $this->assignment($from, $fromLoad, $subject, $section);
        $thirdsSlot = $this->slot($third, $subject, $section, 'Tuesday', '13:50:00', null);

        app(LoadBalancingService::class)->applyTransfer($assignment->id, $to->id);

        $this->assertSame($third->id, $thirdsSlot->fresh()->user_id);
    }

    public function test_swap_moves_unlinked_slots_each_way(): void
    {
        [$a, $loadA] = $this->faculty();
        [$b, $loadB] = $this->faculty();
        $subjectA = $this->subject('PHY2');
        $subjectB = $this->subject('CHEM2');
        $sectionA = $this->section('Electron');
        $sectionB = $this->section('Proton');
        $asgA = $this->assignment($a, $loadA, $subjectA, $sectionA);
        $asgB = $this->assignment($b, $loadB, $subjectB, $sectionB);
        $slotA = $this->slot($a, $subjectA, $sectionA, 'Tuesday', '13:50:00', null);
        $slotB = $this->slot($b, $subjectB, $sectionB, 'Wednesday', '09:30:00', null);

        app(LoadBalancingService::class)->applySwap($asgA->id, $asgB->id);

        $this->assertSame($b->id, $slotA->fresh()->user_id);
        $this->assertSame($asgA->id, $slotA->fresh()->load_assignment_id);
        $this->assertSame($a->id, $slotB->fresh()->user_id);
        $this->assertSame($asgB->id, $slotB->fresh()->load_assignment_id);
    }
}
