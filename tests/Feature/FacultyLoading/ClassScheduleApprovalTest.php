<?php

namespace Tests\Feature\FacultyLoading;

use App\Jobs\SyncComputerLabBookings;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\ClassScheduleSwapRequest;
use App\Models\FacultyLoading\Classroom;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\FacultyLoading\ClassScheduleApprovalService;
use App\Services\FacultyLoading\ClassScheduleSwapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClassScheduleApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Computer lab bookings are their own feature, with their own tests.
        Bus::fake([SyncComputerLabBookings::class]);
    }

    public function test_cid_submission_is_locked_and_ocd_approval_activates_tentative_rows(): void
    {
        $cid = User::factory()->create([
            'electronic_signature' => 'signatures/cid.png',
            'signature_pin' => '1234',
        ]);
        $ocd = User::factory()->create([
            'electronic_signature' => 'signatures/ocd.png',
            'signature_pin' => '5678',
        ]);
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-08-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $term = AcademicTerm::create([
            'school_year_id' => $schoolYear->id, 'name' => '1st Semester',
            'term_type' => '1st_semester', 'is_current' => true,
        ]);
        $subject = Subject::create(['school_year_id' => $schoolYear->id,
            'code' => 'MATH8', 'name' => 'Mathematics 8', 'credit_units' => 1,
            'lecture_hours' => 1, 'load_units' => 1, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 1, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $room = Classroom::create(['school_year_id' => $schoolYear->id,
            'name' => 'Room 1', 'code' => 'R1', 'classroom_type' => 'lecture',
            'capacity' => 30, 'is_available' => true,
        ]);
        $schedule = ClassSchedule::create([
            'user_id' => $cid->id, 'subject_id' => $subject->id, 'section_id' => $this->section('Anthurium', $schoolYear->id),
            'classroom_id' => $room->id, 'school_year_id' => $schoolYear->id,
            'academic_term_id' => $term->id, 'day_of_week' => 'Monday',
            'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'tentative',
        ]);

        $service = new ClassScheduleApprovalService(app(DigitalSignatureService::class));
        $batch = $service->submit($term, $cid, '1234');

        $this->assertSame('pending_ocd', $batch->status);
        $this->assertTrue(ClassScheduleApprovalService::termIsLocked($term->id));
        $this->assertDatabaseHas('digital_signatures', ['signable_id' => $batch->id, 'signer_id' => $cid->id]);

        $service->approve($batch, $ocd, '5678');

        $this->assertSame('approved', $batch->fresh()->status);
        $this->assertSame('active', $schedule->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', ['signable_id' => $batch->id, 'signer_id' => $ocd->id]);
    }

    public function test_incorrect_signature_pin_does_not_create_submission(): void
    {
        $user = User::factory()->create([
            'electronic_signature' => 'signatures/cid.png',
            'signature_pin' => '1234',
        ]);
        $schoolYear = SchoolYear::create([
            'name' => '2027-2028', 'start_date' => '2027-08-01', 'end_date' => '2028-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $term = AcademicTerm::create([
            'school_year_id' => $schoolYear->id, 'name' => '1st Semester',
            'term_type' => '1st_semester', 'is_current' => true,
        ]);

        $this->expectException(ValidationException::class);
        (new ClassScheduleApprovalService(app(DigitalSignatureService::class)))->submit($term, $user, '9999');
    }

    public function test_swap_finder_excludes_both_rows_and_returns_an_exact_swap(): void
    {
        $facultyA = User::factory()->create();
        $facultyB = User::factory()->create();
        $schoolYear = SchoolYear::create([
            'name' => '2028-2029', 'start_date' => '2028-08-01', 'end_date' => '2029-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $term = AcademicTerm::create([
            'school_year_id' => $schoolYear->id, 'name' => '1st Semester',
            'term_type' => '1st_semester', 'is_current' => true,
        ]);
        $subjectA = Subject::create(['school_year_id' => $schoolYear->id,
            'code' => 'MATH8', 'name' => 'Mathematics 8', 'load_units' => 1,
            'subject_type' => 'lecture', 'grade_level' => 8, 'is_active' => true,
        ]);
        $subjectB = Subject::create(['school_year_id' => $schoolYear->id,
            'code' => 'ENG8', 'name' => 'English 8', 'load_units' => 1,
            'subject_type' => 'lecture', 'grade_level' => 8, 'is_active' => true,
        ]);
        $roomA = Classroom::create(['school_year_id' => $schoolYear->id, 'name' => 'Room A', 'code' => 'RA', 'classroom_type' => 'lecture', 'capacity' => 30, 'is_available' => true]);
        $roomB = Classroom::create(['school_year_id' => $schoolYear->id, 'name' => 'Room B', 'code' => 'RB', 'classroom_type' => 'lecture', 'capacity' => 30, 'is_available' => true]);
        $sectionA = $this->section('Anthurium', $schoolYear->id);
        $sectionB = $this->section('Carnation', $schoolYear->id);
        $source = ClassSchedule::create([
            'user_id' => $facultyA->id, 'subject_id' => $subjectA->id, 'section_id' => $sectionA,
            'classroom_id' => $roomA->id, 'school_year_id' => $schoolYear->id, 'academic_term_id' => $term->id,
            'day_of_week' => 'Monday', 'start_time' => '10:00', 'end_time' => '10:50', 'status' => 'active',
        ]);
        $partner = ClassSchedule::create([
            'user_id' => $facultyB->id, 'subject_id' => $subjectB->id, 'section_id' => $sectionB,
            'classroom_id' => $roomB->id, 'school_year_id' => $schoolYear->id, 'academic_term_id' => $term->id,
            'day_of_week' => 'Tuesday', 'start_time' => '07:30', 'end_time' => '08:20', 'status' => 'active',
        ]);
        $request = ClassScheduleSwapRequest::create([
            'academic_term_id' => $term->id, 'source_schedule_id' => $source->id,
            'requested_by' => $facultyA->id, 'reason' => 'Faculty availability changed.',
        ]);

        $service = app(ClassScheduleSwapService::class);
        $candidates = $service->candidates($request);

        $exact = collect($candidates)->first(fn ($candidate) => $candidate['type'] === 'swap'
            && $candidate['target_schedule_id'] === $partner->id);
        $this->assertNotNull($exact);
        $this->assertSame('Tuesday', $exact['source_new']['day_of_week']);
        $this->assertSame('Monday', $exact['target_new']['day_of_week']);

        $service->apply($request, $exact['id'], $facultyA, null);

        $this->assertSame('Tuesday', $source->fresh()->day_of_week);
        $this->assertSame('Monday', $partner->fresh()->day_of_week);
        $this->assertSame('applied', $request->fresh()->status);
    }

    public function test_approved_swap_is_applied_only_after_ocd_approves_the_amendment(): void
    {
        $cid = User::factory()->create(['electronic_signature' => 'cid.png', 'signature_pin' => '1234']);
        $ocd = User::factory()->create(['electronic_signature' => 'ocd.png', 'signature_pin' => '5678']);
        $schoolYear = SchoolYear::create([
            'name' => '2029-2030', 'start_date' => '2029-08-01', 'end_date' => '2030-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $term = AcademicTerm::create([
            'school_year_id' => $schoolYear->id, 'name' => '1st Semester',
            'term_type' => '1st_semester', 'is_current' => true,
        ]);
        $subject = Subject::create(['school_year_id' => $schoolYear->id,
            'code' => 'BIO8', 'name' => 'Biology 8', 'load_units' => 1,
            'subject_type' => 'lecture', 'grade_level' => 8, 'is_active' => true,
        ]);
        $room = Classroom::create(['school_year_id' => $schoolYear->id,
            'name' => 'Room 1', 'code' => 'R1', 'classroom_type' => 'lecture',
            'capacity' => 30, 'is_available' => true,
        ]);
        $schedule = ClassSchedule::create([
            'user_id' => $cid->id, 'subject_id' => $subject->id, 'section_id' => $this->section('Anthurium', $schoolYear->id),
            'classroom_id' => $room->id, 'school_year_id' => $schoolYear->id,
            'academic_term_id' => $term->id, 'day_of_week' => 'Monday',
            'start_time' => '10:00', 'end_time' => '10:50', 'status' => 'tentative',
        ]);
        $service = app(ClassScheduleApprovalService::class);
        $original = $service->submit($term, $cid, '1234');
        $service->approve($original, $ocd, '5678');
        $swapRequest = ClassScheduleSwapRequest::create([
            'academic_term_id' => $term->id, 'source_schedule_id' => $schedule->id,
            'requested_by' => $cid->id, 'reason' => 'Move to Tuesday.',
        ]);

        $amendment = $service->submitSwapAmendment($term, $cid, '1234', [[
            'schedule_id' => $schedule->id,
            'attributes' => ['day_of_week' => 'Tuesday', 'start_time' => '07:30', 'end_time' => '08:20', 'classroom_id' => $room->id],
        ]], $swapRequest);

        $this->assertSame('Monday', $schedule->fresh()->day_of_week);
        $this->assertSame('pending_ocd', $amendment->status);

        $service->approve($amendment, $ocd, '5678');

        $this->assertSame('Tuesday', $schedule->fresh()->day_of_week);
        $this->assertSame('superseded', $original->fresh()->status);
        $this->assertSame('applied', $swapRequest->fresh()->status);
    }

    private function section(string $name, int $schoolYearId): int
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => $name, 'syid' => $schoolYearId, 'school_year_id' => $schoolYearId, 'is_active' => true,
        ])->id;
    }
}
