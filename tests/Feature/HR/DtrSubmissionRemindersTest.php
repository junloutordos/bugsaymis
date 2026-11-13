<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\HR\DtrSubmissionReminder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DtrSubmissionReminderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DtrSubmissionRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chief(): array
    {
        $chief = User::factory()->create(['status' => 'active']);
        $div = Division::factory()->create(['division_chief_id' => $chief->id]);

        return [$chief, $div];
    }

    private function emp(string $cat, ?Division $div = null, array $over = []): User
    {
        return User::factory()->create($over + ['emp_category' => $cat, 'status' => 'active', 'division_id' => $div?->id]);
    }

    private function remind(string $now, bool $dry = false): array
    {
        return app(DtrSubmissionReminderService::class)->run(Carbon::parse($now), $dry);
    }

    private function notes(User $u): int
    {
        return $u->notifications()->count();
    }

    public function test_due_minus_two_is_sent_once_and_is_idempotent(): void
    {
        [, $div] = $this->chief();
        $e = $this->emp('Plantilla Non-Teaching', $div);

        $first = $this->remind('2026-12-03 07:00:00');
        $this->assertSame(1, $first['sent']['due_minus_2'] ?? 0);
        $this->assertSame(1, $this->notes($e));

        $second = $this->remind('2026-12-03 07:30:00');
        $this->assertSame(0, array_sum($second['sent']));
        $this->assertSame(1, $this->notes($e));
    }

    public function test_overdue_reminder_then_escalation_to_chief_at_three_days(): void
    {
        [$chief, $div] = $this->chief();
        $e = $this->emp('Plantilla Non-Teaching', $div);

        $this->remind('2026-12-06 07:00:00'); // 1 day overdue
        $this->assertSame(1, $this->notes($e));
        $this->assertSame(0, $this->notes($chief));

        $this->remind('2026-12-08 07:00:00'); // 3 days overdue: escalate
        $this->assertSame(1, $this->notes($chief));
        $this->remind('2026-12-09 07:00:00');
        $this->assertSame(1, $this->notes($chief), 'escalation is once per period');
    }

    public function test_cos_teaching_escalates_to_chief_and_unit_head(): void
    {
        [$chief, $div] = $this->chief();
        $head = User::factory()->create(['status' => 'active']);
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $head->id, 'is_active' => true]);
        $e = $this->emp('COS Teaching', $div, ['academic_unit_id' => $unit->id]); // cycle end 11-15, due 11-20

        $this->remind('2026-11-23 07:00:00'); // 3 days overdue

        $this->assertSame(1, $this->notes($chief));
        $this->assertSame(1, $this->notes($head));
    }

    public function test_employee_without_chief_or_head_does_not_error(): void
    {
        $e = $this->emp('COS Teaching');
        $r = $this->remind('2026-11-23 07:00:00');

        $this->assertSame(1, $this->notes($e));
        $this->assertIsArray($r['lines']);
    }

    public function test_submitted_employee_is_skipped_and_dry_run_writes_nothing(): void
    {
        [, $div] = $this->chief();
        $done = $this->emp('Plantilla Non-Teaching', $div);
        DtrSubmission::create(['user_id' => $done->id, 'group' => 'plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'status' => 'submitted']);
        $this->emp('Plantilla Teaching', $div);

        $dry = $this->remind('2026-12-06 07:00:00', true);
        $this->assertSame(0, DtrSubmissionReminder::count());
        $this->assertNotEmpty($dry['lines']);

        $this->remind('2026-12-06 07:00:00');
        $this->assertSame(0, $this->notes($done));
    }

    public function test_auto_lock_boundary_idempotence_and_dry_run(): void
    {
        $e = $this->emp('Plantilla Non-Teaching');
        Carbon::setTestNow('2026-12-09 07:00:00');
        Artisan::call('dtr:submissions:auto-lock');
        $this->assertSame(0, DtrSubmission::count());

        Carbon::setTestNow('2026-12-10 07:00:00');
        Artisan::call('dtr:submissions:auto-lock', ['--dry-run' => true]);
        $this->assertSame(0, DtrSubmission::count());

        Artisan::call('dtr:submissions:auto-lock');
        Artisan::call('dtr:submissions:auto-lock');
        $row = DtrSubmission::where('user_id', $e->id)->get();
        $this->assertCount(1, $row);
        $this->assertNotNull($row[0]->locked_at);
        $this->assertSame('auto', $row[0]->lock_source);
        $this->assertSame('2026-11-30', $row[0]->date_to->toDateString());
    }

    public function test_auto_lock_gives_grace_after_hr_unlock_and_skips_submitted(): void
    {
        $unlocked = $this->emp('Plantilla Non-Teaching');
        DtrSubmission::create(['user_id' => $unlocked->id, 'group' => 'plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30',
            'status' => 'open', 'unlocked_at' => '2026-12-09 10:00:00']);
        $done = $this->emp('Plantilla Teaching');
        DtrSubmission::create(['user_id' => $done->id, 'group' => 'plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'status' => 'submitted']);

        Carbon::setTestNow('2026-12-10 07:00:00');
        Artisan::call('dtr:submissions:auto-lock');

        $this->assertSame(0, DtrSubmission::whereNotNull('locked_at')->count());
    }

    public function test_hr_manual_remind_is_limited_to_once_per_day(): void
    {
        Carbon::setTestNow('2026-12-06 09:00:00');
        $p = Permission::firstOrCreate(['name' => 'hr.dtr.manage'], ['module' => 'DTR', 'description' => 'm']);
        $role = Role::create(['name' => 'HR_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $hr = User::factory()->create();
        $hr->roles()->attach($role->id);
        $e = $this->emp('Plantilla Non-Teaching');

        $this->actingAs($hr->fresh())->post(route('hr.dtr-submissions.remind'), ['user_id' => $e->id])->assertRedirect();
        $this->actingAs($hr->fresh())->post(route('hr.dtr-submissions.remind'), ['user_id' => $e->id])->assertRedirect();

        $this->assertSame(1, $this->notes($e));
    }
}
