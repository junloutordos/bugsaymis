<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingUsageHttpTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function charge(User $u, int $minutes, string $when): void
    {
        Meeting::create(['organizer_id' => $u->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now(),
            'billable_minutes' => $minutes, 'charged_minutes' => $minutes, 'transcribe_started_at' => Carbon::parse($when, 'Asia/Manila')]);
    }

    public function test_only_users_with_a_usage_or_settings_permission_can_open_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('meetings.usage'))->assertForbidden();
        $this->actingAs($this->recorder())->get(route('meetings.usage'))->assertForbidden();
        $this->actingAs($this->userWithPermissions(['meetings.usage.view']))->get(route('meetings.usage'))->assertOk();
    }

    public function test_page_lists_usage_per_user_and_month_with_cost_estimates(): void
    {
        MeetingSetting::current()->update(['campus_monthly_minutes' => 1000]);
        $a = $this->recorder(['name' => 'Ana Reyes']);
        $b = $this->recorder(['name' => 'Ben Cruz']);
        $this->charge($a, 100, now()->startOfMonth()->addDay()->toDateTimeString());
        $this->charge($a, 50, now()->startOfMonth()->addDays(2)->toDateTimeString());
        $this->charge($b, 30, now()->startOfMonth()->addDays(3)->toDateTimeString());
        $this->charge($b, 999, now()->subMonthNoOverflow()->startOfMonth()->addDay()->toDateTimeString());

        $viewer = $this->userWithPermissions(['meetings.usage.view']);
        $this->actingAs($viewer)->get(route('meetings.usage'))->assertInertia(fn ($p) => $p
            ->component('Meetings/Usage')
            ->where('used', 180)->where('cap', 1000)->where('percent', 18)
            ->where('rows.0.name', 'Ana Reyes')->where('rows.0.minutes', 150)->where('rows.0.meetings', 2)
            ->where('rows.0.cost_php', (int) round(150 * 0.024 * 58))
            ->where('rows.1.minutes', 30)
            ->where('can_manage', false)->where('settings', null)
            ->has('history', 6)->where('history.5.minutes', 180)->where('history.4.minutes', 999));
    }

    public function test_budget_managers_see_and_can_save_settings(): void
    {
        $admin = $this->budgetAdmin();
        $this->actingAs($admin)->get(route('meetings.usage'))->assertInertia(fn ($p) => $p->where('can_manage', true)->where('settings.campus_monthly_minutes', 3000));

        $this->actingAs($admin)->patch(route('meetings.settings.update'), [
            'campus_monthly_minutes' => 5000, 'user_monthly_minutes' => 800, 'per_meeting_max_minutes' => 120,
            'auto_transcribe_max_minutes' => 45, 'pending_purge_days' => 7, 'idle_minutes' => 10,
        ])->assertRedirect();

        $s = MeetingSetting::current();
        $this->assertSame([5000, 800, 120, 45, 7, 10], [$s->campus_monthly_minutes, $s->user_monthly_minutes, $s->per_meeting_max_minutes, $s->auto_transcribe_max_minutes, $s->pending_purge_days, $s->idle_minutes]);
    }

    public function test_settings_are_validated_and_protected(): void
    {
        $ok = ['campus_monthly_minutes' => 3000, 'user_monthly_minutes' => 600, 'per_meeting_max_minutes' => 180, 'auto_transcribe_max_minutes' => 60, 'pending_purge_days' => 14, 'idle_minutes' => 15];
        $viewer = $this->userWithPermissions(['meetings.usage.view']);
        $this->actingAs($viewer)->patch(route('meetings.settings.update'), $ok)->assertForbidden();

        $admin = $this->budgetAdmin();
        $this->actingAs($admin)->patch(route('meetings.settings.update'), array_merge($ok, ['per_meeting_max_minutes' => 300]))->assertSessionHasErrors('per_meeting_max_minutes');
        $this->actingAs($admin)->patch(route('meetings.settings.update'), array_merge($ok, ['auto_transcribe_max_minutes' => 200]))->assertSessionHasErrors('auto_transcribe_max_minutes');
        $this->actingAs($admin)->patch(route('meetings.settings.update'), array_merge($ok, ['campus_monthly_minutes' => 5]))->assertSessionHasErrors('campus_monthly_minutes');
        $this->assertSame(3000, MeetingSetting::current()->campus_monthly_minutes);
    }
}
