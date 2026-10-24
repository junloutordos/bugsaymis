<?php

namespace Tests\Feature;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityCoProponent;
use App\Models\AMS\ActivityParticipant;
use App\Models\ComputerLabBooking;
use App\Models\FacilityRequest;
use App\Models\HR\LeaveApplication;
use App\Models\ITJobRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\PersonalDashboardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonalDashboardServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_online_punch_is_true_for_a_user_with_the_permission(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.online-punch.record'],
            ['module' => 'HR', 'description' => 'Record online time punch'],
        );
        $role = Role::create(['name' => 'OnlinePunchUser_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $payload = app(PersonalDashboardService::class)->payload($user->fresh());

        $this->assertTrue($payload['canOnlinePunch']);
    }

    public function test_can_online_punch_is_false_for_a_user_without_the_permission(): void
    {
        $user = User::factory()->create();

        $payload = app(PersonalDashboardService::class)->payload($user);

        $this->assertFalse($payload['canOnlinePunch']);
    }

    // ── Calendar ──────────────────────────────────────────────────────────

    private function calendar(User $user, string $from = '2026-10-01', string $to = '2026-10-31'): \Illuminate\Support\Collection
    {
        Carbon::setTestNow('2026-10-24 10:00:00');

        return collect(app(PersonalDashboardService::class)
            ->calendarEvents($user, Carbon::parse($from), Carbon::parse($to)));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_calendar_only_returns_events_inside_the_requested_range(): void
    {
        $user = User::factory()->create();
        LeaveApplication::factory()->create(['user_id' => $user->id, 'date_from' => '2026-08-04', 'date_to' => '2026-08-04', 'status' => 'approved']);
        LeaveApplication::factory()->create(['user_id' => $user->id, 'date_from' => '2026-10-05', 'date_to' => '2026-10-05', 'status' => 'approved']);

        $this->assertCount(1, $this->calendar($user, '2026-10-01', '2026-10-31')->where('type', 'leave'));
        $this->assertCount(1, $this->calendar($user, '2026-08-01', '2026-08-31')->where('type', 'leave'));
    }

    public function test_calendar_includes_early_in_month_events_on_initial_payload(): void
    {
        Carbon::setTestNow('2026-10-24 10:00:00');
        $user = User::factory()->create();
        LeaveApplication::factory()->create(['user_id' => $user->id, 'date_from' => '2026-10-02', 'date_to' => '2026-10-02', 'status' => 'approved']);

        $payload = app(PersonalDashboardService::class)->payload($user);

        $this->assertCount(1, collect($payload['calendarEvents'])->where('type', 'leave'));
        $this->assertSame('2026-09-24', $payload['calendarRange']['start']);
    }

    public function test_leave_includes_auh_verified_and_mutes_rejected_and_cancelled(): void
    {
        $user = User::factory()->create();
        foreach (['auh_verified' => '2026-10-05', 'rejected' => '2026-10-06', 'cancelled' => '2026-10-07'] as $status => $date) {
            LeaveApplication::factory()->create(['user_id' => $user->id, 'date_from' => $date, 'date_to' => $date, 'status' => $status]);
        }
        // someone else's leave must never show
        LeaveApplication::factory()->create(['date_from' => '2026-10-08', 'date_to' => '2026-10-08', 'status' => 'approved']);

        $events = $this->calendar($user)->where('type', 'leave')->sortBy('start')->values();

        $this->assertCount(3, $events);
        $this->assertFalse($events[0]['muted']);
        $this->assertTrue($events[1]['muted']);
        $this->assertTrue($events[2]['muted']);
        $this->assertStringContainsString('(Rejected)', $events[1]['title']);
        $this->assertContains('dash-calendar-muted', $events[2]['className']);
    }

    public function test_activities_include_creator_co_proponent_and_participant_and_mute_cancelled(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $make = fn (array $attrs) => Activity::create(array_merge([
            'user_id' => $other->id, 'title' => 'Act', 'start_date' => '2026-10-10', 'end_date' => '2026-10-11', 'status' => 'scheduled',
        ], $attrs));

        $created = $make(['user_id' => $user->id, 'title' => 'Created']);
        $co = $make(['title' => 'CoProp']);
        ActivityCoProponent::create(['activity_id' => $co->id, 'employee_id' => $user->id]);
        $part = $make(['title' => 'Attending', 'status' => 'cancelled']);
        ActivityParticipant::create(['activity_id' => $part->id, 'participant_id' => $user->id, 'participant_type' => 'employee']);
        $make(['title' => 'Not mine']);

        $events = $this->calendar($user)->where('type', 'activity')->keyBy('id');

        $this->assertCount(3, $events);
        $this->assertFalse($events['activity-'.$created->id]['muted']);
        $this->assertFalse($events['activity-'.$co->id]['muted']);
        $this->assertTrue($events['activity-'.$part->id]['muted']);
        $this->assertStringEndsWith('(Cancelled)', $events['activity-'.$part->id]['title']);
        $this->assertSame('2026-10-12', $events['activity-'.$created->id]['end']);
    }

    public function test_facility_requests_mute_declined_and_cancelled_but_keep_live_ones(): void
    {
        $user = User::factory()->create();
        $base = ['requestor_id' => $user->id, 'activity' => 'Event', 'date_start' => '2026-10-12', 'date_end' => '2026-10-12'];
        FacilityRequest::create($base + ['status' => 'OCD Approved']);
        FacilityRequest::create($base + ['status' => 'Declined']);
        FacilityRequest::create($base + ['status' => 'Pending', 'cancelled_at' => now()]);

        $events = $this->calendar($user)->where('type', 'facility');

        $this->assertCount(3, $events);
        $this->assertCount(1, $events->where('muted', false));
        $this->assertCount(2, $events->where('muted', true));
    }

    public function test_vehicle_request_with_multiple_dates_is_split_into_runs(): void
    {
        $user = User::factory()->create();
        VehicleRequest::factory()->create([
            'requestor_id' => $user->id,
            'date_needed' => '2026-10-05',
            'date_needed_multiple' => ['2026-10-05', '2026-10-06', '2026-10-09'],
            'status' => 'OCD Approved',
        ]);

        $events = $this->calendar($user)->where('type', 'vehicle')->sortBy('start')->values();

        $this->assertCount(2, $events);
        $this->assertSame(['2026-10-05', '2026-10-07'], [$events[0]['start'], $events[0]['end']]);
        $this->assertSame(['2026-10-09', null], [$events[1]['start'], $events[1]['end']]);
    }

    public function test_it_job_request_school_calendar_and_lab_booking_appear(): void
    {
        $user = User::factory()->create();
        ITJobRequest::create([
            'itjr_no' => 'ITJR-TEST-1', 'user_id' => $user->id, 'divisionchief_id' => $user->id, 'category' => 'Technical Assistance on Events',
            'event_date' => '2026-10-14', 'title' => 'Orientation', 'description' => 'x', 'status' => 'In Progress',
        ]);
        ITJobRequest::create([
            'itjr_no' => 'ITJR-TEST-2', 'user_id' => $user->id, 'divisionchief_id' => $user->id, 'category' => 'Technical Assistance on Events',
            'event_date' => '2026-10-15', 'title' => 'Rejected one', 'description' => 'x', 'status' => 'Rejected by Division Chief',
        ]);
        SchoolCalendarEvent::create(['date' => '2026-10-20', 'event_type' => 'holiday', 'title' => 'Holiday X', 'created_by' => $user->id]);
        $room = \App\Models\Room::query()->first() ?? \App\Models\Room::create(['name' => 'Lab 1']);
        ComputerLabBooking::create([
            'room_id' => $room->id, 'booking_date' => '2026-10-21', 'start_time' => '09:00', 'end_time' => '10:00',
            'booking_type' => 'other', 'title' => 'Workshop', 'requested_by' => $user->id, 'status' => 'approved',
        ]);

        $events = $this->calendar($user);

        $this->assertCount(2, $events->where('type', 'itjr'));
        $this->assertCount(1, $events->where('type', 'itjr')->where('muted', true));
        $holiday = $events->firstWhere('type', 'holiday');
        $this->assertSame('Holiday X', $holiday['title']);
        $this->assertNull($holiday['url']);
        $this->assertCount(1, $events->where('type', 'lab'));
    }

    public function test_calendar_endpoint_returns_events_for_the_requested_range_and_validates_input(): void
    {
        $user = User::factory()->create();
        LeaveApplication::factory()->create(['user_id' => $user->id, 'date_from' => '2026-08-04', 'date_to' => '2026-08-04', 'status' => 'approved']);

        $this->actingAs($user)
            ->getJson(route('dashboard.calendar-events', ['start' => '2026-07-27', 'end' => '2026-09-07']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.type', 'leave');

        $this->actingAs($user)
            ->getJson(route('dashboard.calendar-events', ['start' => '2026-09-07', 'end' => '2026-07-27']))
            ->assertStatus(422);
    }
}
