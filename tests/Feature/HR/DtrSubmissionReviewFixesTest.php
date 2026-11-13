<?php

namespace Tests\Feature\HR;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DtrSubmissionMonitor;
use App\Services\HR\DtrSubmissionReminderService;
use App\Services\HR\DtrSubmissionService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Findings from the whole-branch review of the DTR period submission feature. */
class DtrSubmissionReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function emp(string $cat, array $over = []): User
    {
        return User::factory()->create($over + ['emp_category' => $cat, 'status' => 'active']);
    }

    private function hr(): User
    {
        $p = Permission::firstOrCreate(['name' => 'hr.dtr.manage'], ['module' => 'DTR', 'description' => 'm']);
        $role = Role::create(['name' => 'HR_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function sub(User $u, string $from, string $to, string $status, array $o = []): DtrSubmission
    {
        return DtrSubmission::create($o + [
            'user_id' => $u->id, 'group' => str_starts_with($u->emp_category, 'COS') ? 'non_plantilla' : 'plantilla',
            'date_from' => $from, 'date_to' => $to, 'status' => $status,
        ]);
    }

    // 2. An older period that HR returned can be resubmitted even though later periods are covered.
    public function test_returned_older_period_becomes_the_next_period_and_can_be_resubmitted(): void
    {
        Carbon::setTestNow('2027-01-05 09:00:00');
        $e = $this->emp('Plantilla Non-Teaching');
        $this->sub($e, '2026-11-01', '2026-11-30', 'approved');
        $this->sub($e, '2026-12-01', '2026-12-31', 'submitted');
        $nov = DtrSubmission::where('date_from', '2026-11-01')->first();
        app(DtrSubmissionService::class)->unlock($nov, $this->hr(), 'Missed a leave filing');

        $svc = app(DtrSubmissionService::class);
        $this->assertSame('2026-11-01', $svc->nextPeriod($e)['from']->toDateString());
        $this->assertSame('2026-11-30', $svc->nextPeriod($e)['to']->toDateString());

        $row = app(DtrSubmissionMonitor::class)->rowsFor(collect([$e]), null, Carbon::parse('2027-01-05'))->first();
        $this->assertSame('returned', $row['state']);

        $sub = $svc->submit($e, null, null);
        $this->assertSame($nov->id, $sub->id);
        $this->assertSame('submitted', $sub->status);
    }

    // 3. A plantilla month cannot be submitted until it has ended.
    public function test_plantilla_cannot_submit_on_the_last_day_of_the_month(): void
    {
        $e = $this->emp('Plantilla Non-Teaching');

        Carbon::setTestNow('2026-11-30 09:00:00');
        try {
            app(DtrSubmissionService::class)->submit($e, null, null);
            $this->fail('Expected the month to be refused before it ends');
        } catch (ValidationException $ex) {
            $this->assertArrayHasKey('date_to', $ex->errors());
        }

        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->assertSame('submitted', app(DtrSubmissionService::class)->submit($e, null, null)->status);
    }

    // 4. A late hire is never held to periods before they were hired.
    public function test_new_hire_period_starts_at_their_appointment(): void
    {
        Carbon::setTestNow('2027-01-12 09:00:00');
        $plantilla = $this->emp('Plantilla Teaching');
        $cos = $this->emp('COS Non Teaching');
        foreach ([$plantilla, $cos] as $u) {
            DB::table('employee_profiles')->insert([
                'user_id' => $u->id, 'employment_type' => 'permanent', 'original_appointment_date' => '2027-01-10',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $svc = app(DtrSubmissionService::class);

        $this->assertSame('2027-01-01', $svc->nextPeriod($plantilla->fresh())['from']->toDateString());
        $this->assertSame('2027-01-10', $svc->nextPeriod($cos->fresh())['from']->toDateString());

        $row = app(DtrSubmissionMonitor::class)->rowsFor(collect([$plantilla->fresh()]), null, Carbon::parse('2027-01-12'))->first();
        $this->assertSame('not_due', $row['state']);
    }

    // 5. Escalation goes only to heads who can actually open the page, and the page includes unit-less teachers they are resolved for.
    public function test_unit_head_scope_includes_teachers_resolved_to_them_without_an_explicit_unit(): void
    {
        $head = User::factory()->create(['status' => 'active']);
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $head->id, 'is_active' => true]);
        $teacher = $this->emp('COS Teaching'); // no academic_unit_id

        $this->partialMock(IPCRWorkflowService::class, fn ($m) => $m->shouldReceive('academicUnitHeadFor')->andReturn($head));

        $ids = app(DtrSubmissionMonitor::class)->rows($head, null, Carbon::parse('2026-12-02'))->pluck('user_id');
        $this->assertTrue($ids->contains($teacher->id));
    }

    public function test_escalation_skips_a_resolved_head_who_could_not_open_the_page(): void
    {
        Mail::fake();
        $notHead = User::factory()->create(['status' => 'active']); // heads no current academic unit
        $teacher = $this->emp('COS Teaching');
        $this->partialMock(IPCRWorkflowService::class, fn ($m) => $m->shouldReceive('academicUnitHeadFor')->andReturn($notHead));

        app(DtrSubmissionReminderService::class)->run(Carbon::parse('2026-11-23 07:00:00'));

        $this->assertSame(0, $notHead->notifications()->count());
        $this->assertSame(1, $teacher->notifications()->count());
    }

    // 6. Auto-lock reuses a returned COS row instead of creating a second one for the same start date.
    public function test_auto_lock_reuses_returned_row_with_same_start_date(): void
    {
        $e = $this->emp('COS Non Teaching');
        $returned = $this->sub($e, '2026-11-01', '2026-11-20', 'returned', ['unlocked_at' => '2026-11-21 10:00:00']);

        Carbon::setTestNow('2026-12-20 07:00:00'); // far past the cycle's lock date and the unlock grace
        Artisan::call('dtr:submissions:auto-lock');

        $this->assertSame(1, DtrSubmission::where('user_id', $e->id)->count());
        $this->assertNotNull($returned->fresh()->locked_at);
    }

    // Returning a DTR must tell the employee why.
    public function test_unlock_notifies_the_employee_with_the_reason(): void
    {
        Mail::fake();
        $e = $this->emp('Plantilla Non-Teaching');
        $s = $this->sub($e, '2026-11-01', '2026-11-30', 'submitted');

        app(DtrSubmissionService::class)->unlock($s, $this->hr(), 'Please add your travel order');

        $note = $e->notifications()->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Please add your travel order', json_encode($note->data));
    }
}
