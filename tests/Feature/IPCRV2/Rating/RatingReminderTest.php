<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Mail\IpcrV2RowsToRateMail;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2ReminderService;
use Carbon\Carbon;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RatingReminderTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private User $rater;
    private IpcrV2Record $record;
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app(IpcrV2PermissionSeeder::class)->run();
        $this->rater = $this->person('Rater');
        $this->record = $this->record($this->person('Ratee'));
        $this->record->update(['submitted_for_rating_at' => Carbon::parse('2026-03-02 09:00')]);
        foreach ([1, 2] as $n) {
            $this->items[] = $this->support($this->record, ['rater_id' => $this->rater->id]);
        }
    }

    private function remind(string $day): int
    {
        return app(IpcrV2ReminderService::class)->remindRaters(Carbon::parse($day), false)['sent'];
    }

    public function test_one_reminder_per_rater_after_the_interval_and_again_one_interval_later(): void
    {
        $this->assertSame(0, $this->remind('2026-03-04'));
        $this->assertSame(1, $this->remind('2026-03-05'));
        $this->assertStringContainsString('2 rows', Mail::queued(IpcrV2RowsToRateMail::class)->first()->headline);
        $this->assertSame(0, $this->remind('2026-03-07'));
        $this->assertSame(1, $this->remind('2026-03-08'));
    }

    public function test_two_raters_on_one_record_are_both_reminded(): void
    {
        $this->support($this->record, ['rater_id' => $this->person('Second')->id]);

        $this->assertSame(2, $this->remind('2026-03-05'));
    }

    public function test_nothing_for_resolved_rows_closed_periods_or_when_switched_off(): void
    {
        $this->enableRowRaters(['ipcr.rating_reminder_days' => 0]);
        $this->assertSame(0, $this->remind('2026-03-10'));

        $this->enableRowRaters(['ipcr.rating_reminder_days' => 3]);
        foreach ($this->items as $item) {
            $item->update(['quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4]);
        }
        $this->assertSame(0, $this->remind('2026-03-10'));

        $this->items[0]->update(['row_average' => null, 'quality_rating' => null]);
        $this->record->period->update(['status' => 'closed']);
        $this->assertSame(0, $this->remind('2026-03-10'));
    }

    public function test_the_daily_command_sends_them(): void
    {
        $this->travelTo(Carbon::parse('2026-03-09 08:15'));

        $this->artisan('ipcr-v2:progress-reminders')->assertSuccessful();

        Mail::assertQueued(IpcrV2RowsToRateMail::class, 1);
    }

    public function test_the_supervisor_can_remind_once_a_day(): void
    {
        $admin = $this->withRole($this->person('Root', ['email' => 'root@crc.pshs.edu.ph']), 'Administrator');
        \App\Models\Role::where('name', 'Administrator')->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));
        $press = fn () => $this->actingAs($admin->fresh())->post(route('ipcr-v2.rating.remind', ['support', $this->items[0]->id]));

        $press()->assertSessionHasNoErrors();
        $press()->assertSessionHasErrors('remind');

        Mail::assertQueued(IpcrV2RowsToRateMail::class, 1);
    }

    public function test_reminding_a_departed_rater_says_to_reassign(): void
    {
        $admin = $this->withRole($this->person('Root', ['email' => 'root@crc.pshs.edu.ph']), 'Administrator');
        \App\Models\Role::where('name', 'Administrator')->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));
        $this->rater->update(['status' => 'inactive']);

        $this->actingAs($admin->fresh())->post(route('ipcr-v2.rating.remind', ['support', $this->items[0]->id]))->assertSessionHasErrors('remind');

        $this->assertStringContainsString('Reassign the row', session('errors')->first('remind'));
    }
}
