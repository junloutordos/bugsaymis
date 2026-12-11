<?php

namespace Tests\Feature\HR;

use App\Mail\GatePassReturnReminderMail;
use App\Mail\GatePassReturnSummaryMail;
use App\Models\HR\GatePassReturnReminder;
use App\Services\HR\GatePassReturnSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

class GatePassReturnReminderTest extends GatePassReturnTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function remind($hr, array $userIds)
    {
        return $this->actingAs($hr)->post(route('gatepass.returns.remind'), ['user_ids' => $userIds, 'from' => '2026-11-01', 'to' => '2026-12-31']);
    }

    private function turnOn(array $values): void
    {
        app(GatePassReturnSettings::class)->save($values + ['tracking_from' => '2026-11-01'], $this->employee()->id);
    }

    public function test_one_message_lists_every_overdue_pass_and_only_once_a_day(): void
    {
        $user = $this->employee();
        $this->pass($user, '2026-11-05');
        $this->pass($user, '2026-11-12');
        $this->pass($user, '2026-12-10'); // still within grace
        $hr = $this->hr();

        $this->remind($hr, [$user->id])->assertRedirect()->assertSessionHas('success');
        $this->remind($hr, [$user->id]);

        Mail::assertQueued(GatePassReturnReminderMail::class, 1);
        Mail::assertQueued(GatePassReturnReminderMail::class, fn ($m) => $m->hasTo($user->email) && count($m->passes) === 2);
        $this->assertSame(1, GatePassReturnReminder::count());
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_the_mail_renders(): void
    {
        $user = $this->employee(['name' => 'Ana Reyes']);
        $gp = $this->pass($user, '2026-11-05');
        $passes = app(\App\Services\HR\GatePassReturnService::class)->outstanding('2026-11-01', '2026-11-30')->all();

        $html = (new GatePassReturnReminderMail($user, $passes))->render();

        $this->assertStringContainsString($gp->controlno, $html);
        $this->assertStringContainsString('Ana Reyes', $html);
    }

    public function test_the_daily_command_waits_three_days_between_reminders(): void
    {
        $user = $this->employee();
        $this->pass($user, '2026-11-05');

        $this->artisan('gatepass:return-reminders')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->turnOn(['auto_reminders' => true]);
        $this->artisan('gatepass:return-reminders');
        Carbon::setTestNow('2026-12-13 07:15:00');
        $this->artisan('gatepass:return-reminders');
        Mail::assertQueued(GatePassReturnReminderMail::class, 1);

        Carbon::setTestNow('2026-12-14 07:15:00');
        $this->artisan('gatepass:return-reminders');
        Mail::assertQueued(GatePassReturnReminderMail::class, 2);
    }

    public function test_the_month_end_summary_goes_to_hr_on_the_first_only(): void
    {
        $this->pass($this->employee(), '2026-11-05');
        $hr = $this->hr();
        // HR staff who are also Administrators still get it; a plain Administrator does not.
        $admin = \App\Models\Role::firstOrCreate(['name' => 'Administrator']);
        $admin->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'hr.gatepass.returns.manage')->pluck('id'));
        $hr->roles()->attach($admin);
        $this->employee()->roles()->attach($admin);
        $this->turnOn(['month_end_summary' => true]);

        $this->artisan('gatepass:return-reminders');
        Mail::assertNotQueued(GatePassReturnSummaryMail::class);

        Carbon::setTestNow('2026-12-01 07:15:00');
        $this->artisan('gatepass:return-reminders');

        Mail::assertQueued(GatePassReturnSummaryMail::class, 1);
        Mail::assertQueued(GatePassReturnSummaryMail::class, fn ($m) => $m->hasTo($hr->email) && $m->stats['passes'] === 1);
        $this->assertStringContainsString('November 2026', (new GatePassReturnSummaryMail($hr, 'November 2026', ['passes' => 1, 'employees' => 1, 'over_seven' => 1, 'return_rate' => 0.0], '/x'))->render());
    }

    public function test_the_report_exports_to_excel_and_pdf(): void
    {
        $this->pass($this->employee(), '2026-11-05');
        $hr = $this->hr();
        $query = ['from' => '2026-11-01', 'to' => '2026-11-30'];

        $xlsx = $this->actingAs($hr)->get(route('gatepass.returns.export', ['format' => 'xlsx'] + $query))->assertOk();
        $pdf = $this->actingAs($hr)->get(route('gatepass.returns.export', ['format' => 'pdf'] + $query))->assertOk();

        $this->assertStringContainsString('spreadsheetml', $xlsx->headers->get('content-type'));
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $this->actingAs($this->employee())->get(route('gatepass.returns.export', ['format' => 'pdf'] + $query))->assertForbidden();
    }
}
