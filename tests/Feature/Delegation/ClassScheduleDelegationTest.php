<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassScheduleApprovalBatch;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Role;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

/** A delegate covering the Campus Director returns the class schedule to the CID Chief. */
class ClassScheduleDelegationTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    private User $ocd;
    private ClassScheduleApprovalBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['class_schedules']]);
        $sy = SchoolYear::create(['name' => '2098-2099', 'start_date' => '2098-06-01', 'end_date' => '2099-03-31', 'is_current' => true, 'status' => 'active']);
        $term = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Full Term', 'term_type' => '1st_semester', 'start_date' => '2098-06-01', 'end_date' => '2099-03-31', 'is_current' => true]);
        $this->ocd = $this->emp();
        $this->ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $this->batch = ClassScheduleApprovalBatch::create([
            'academic_term_id' => $term->id, 'status' => 'pending_ocd', 'approval_type' => 'full', 'schedule_snapshot' => [], 'schedule_hash' => str_repeat('a', 64),
            'submitted_by' => $this->emp()->id, 'submitted_at' => now(),
        ]);
    }

    public function test_delegate_returns_the_schedule_as_themselves_and_a_stranger_cannot(): void
    {
        $delegate = $this->emp();
        $r = $this->acceptedRequest($this->ocd->fresh(), $delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);

        $this->actingAs($this->emp())->postJson("/inbox/class_schedules/{$this->batch->id}/decline", ['reason' => 'Recheck Grade 8'])->assertForbidden();
        $this->assertSame('pending_ocd', $this->batch->fresh()->status);

        $this->actingAs($delegate)->postJson("/inbox/class_schedules/{$this->batch->id}/decline", ['reason' => 'Recheck Grade 8']);

        $this->assertSame('returned', $this->batch->fresh()->status);
        $this->assertSame($delegate->id, (int) $this->batch->fresh()->returned_by);
        $this->assertSame(1, DelegationAction::where('delegate_id', $delegate->id)->count());
    }
}
