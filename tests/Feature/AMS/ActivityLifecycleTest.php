<?php

namespace Tests\Feature\AMS;

use App\Models\AMS\Activity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ActivityLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_move_a_scheduled_activity_and_calendar_is_resynced(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);

        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('syncSchedule')->once()
            ->with(Mockery::on(fn ($a) => $a->id === $activity->id));
        $this->app->instance(GoogleCalendarService::class, $calendar);

        $this->actingAs($owner)
            ->post(route('ams.activities.move', $activity), [
                'start_date' => '2026-09-20',
                'start_time' => '09:00:00',
                'end_date' => '2026-09-20',
                'end_time' => '15:00:00',
                'venue' => 'New Venue',
                'reason' => 'Original venue double-booked',
            ])
            ->assertRedirect();

        $activity->refresh();
        $this->assertSame('2026-09-20', $activity->start_date->toDateString());
        $this->assertSame('New Venue', $activity->venue);
        $this->assertSame('Original venue double-booked', $activity->status_reason);
        $this->assertSame($owner->id, $activity->status_changed_by);
        $this->assertNotNull($activity->status_changed_at);
        $this->assertSame(Activity::STATUS_SCHEDULED, $activity->status);
    }

    public function test_cannot_move_a_cancelled_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner, ['status' => Activity::STATUS_CANCELLED]);

        $this->actingAs($owner)
            ->post(route('ams.activities.move', $activity), [
                'start_date' => '2026-09-20',
                'start_time' => '09:00:00',
                'end_date' => '2026-09-20',
                'end_time' => '15:00:00',
                'venue' => 'New Venue',
            ])
            ->assertForbidden();
    }

    public function test_non_owner_cannot_move_an_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $viewer = $this->userWithPermission('activities.view_all');
        $activity = $this->makeActivity($owner);

        $this->actingAs($viewer)
            ->post(route('ams.activities.move', $activity), [
                'start_date' => '2026-09-20',
                'start_time' => '09:00:00',
                'end_date' => '2026-09-20',
                'end_time' => '15:00:00',
                'venue' => 'New Venue',
            ])
            ->assertForbidden();
    }

    public function test_owner_can_cancel_a_scheduled_activity_and_calendar_event_is_cancelled(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);

        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('cancelEvent')->once()
            ->with(Mockery::on(fn ($a) => $a->id === $activity->id));
        $this->app->instance(GoogleCalendarService::class, $calendar);

        $this->actingAs($owner)
            ->post(route('ams.activities.cancel', $activity), [
                'reason' => 'Not being pursued this quarter',
            ])
            ->assertRedirect();

        $activity->refresh();
        $this->assertSame(Activity::STATUS_CANCELLED, $activity->status);
        $this->assertSame('Not being pursued this quarter', $activity->status_reason);
        $this->assertSame($owner->id, $activity->status_changed_by);
        $this->assertNotNull($activity->status_changed_at);
    }

    public function test_cancelling_is_soft_and_keeps_the_activity_record(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner);

        $this->actingAs($owner)
            ->post(route('ams.activities.cancel', $activity), [])
            ->assertRedirect();

        $this->assertDatabaseHas('ams_activities', ['id' => $activity->id, 'status' => Activity::STATUS_CANCELLED]);
    }

    public function test_cannot_cancel_an_already_cancelled_activity(): void
    {
        $owner = $this->userWithPermission('activities.manage');
        $activity = $this->makeActivity($owner, ['status' => Activity::STATUS_CANCELLED]);

        $this->actingAs($owner)
            ->post(route('ams.activities.cancel', $activity), [])
            ->assertSessionHasErrors();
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
        $role = Role::create(['name' => 'AMS Lifecycle Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
