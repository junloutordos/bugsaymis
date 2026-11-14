<?php

namespace Tests\Feature\Calendar;

use App\Jobs\Calendar\DeleteGoogleEventJob;
use App\Jobs\Calendar\PushEventToGoogleJob;
use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\GoogleCalendarConnection;
use App\Models\User;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\Exceptions\GoogleNotFoundException;
use App\Services\Calendar\Exceptions\GooglePreconditionFailedException;
use App\Services\Calendar\GoogleCalendarGateway;
use App\Services\Calendar\GoogleConnectionService;
use App\Services\Calendar\GoogleEventMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class GooglePushTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_calendar.enabled' => true]);
        $this->user = User::factory()->create(['account_type' => 'employee', 'email' => 'jane@crc.pshs.edu.ph']);
    }

    private function connect(string $status = 'connected'): GoogleCalendarConnection
    {
        return GoogleCalendarConnection::create([
            'user_id' => $this->user->id, 'google_email' => 'jane@crc.pshs.edu.ph',
            'refresh_token' => 'r', 'access_token' => 'a', 'expires_at' => now()->addHour(), 'status' => $status,
        ]);
    }

    private function event(array $attrs = []): CalendarEvent
    {
        return CalendarEvent::create($attrs + [
            'user_id' => $this->user->id, 'title' => 'Budget', 'description' => 'Bring PPMP', 'location' => 'Room 1',
            'starts_at' => '2026-12-01 09:00:00', 'ends_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function payload(): array
    {
        return [
            'title' => 'Budget', 'starts_at' => '2026-12-01T09:00:00+08:00', 'ends_at' => '2026-12-01T10:00:00+08:00',
            'all_day' => false, 'color' => 'indigo',
        ];
    }

    public function test_create_dispatches_push_when_connected(): void
    {
        Queue::fake();
        $this->connect();

        $this->actingAs($this->user)->postJson(route('calendar.events.store'), $this->payload())->assertCreated();

        Queue::assertPushed(PushEventToGoogleJob::class, 1);
        $this->assertSame('pending', CalendarEvent::firstOrFail()->sync_status);
    }

    public function test_no_dispatch_when_disconnected_or_flag_off(): void
    {
        Queue::fake();
        $this->connect('disconnected');
        $this->actingAs($this->user)->postJson(route('calendar.events.store'), $this->payload())->assertCreated();

        $this->user->calendarConnection->update(['status' => 'connected']);
        config(['services.google_calendar.enabled' => false]);
        $this->actingAs($this->user)->postJson(route('calendar.events.store'), $this->payload())->assertCreated();

        Queue::assertNothingPushed();
    }

    public function test_push_job_inserts_and_stores_google_id(): void
    {
        $this->connect();
        $event = $this->event();
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('insert')->once()
                ->withArgs(fn ($c, array $g) => $g['summary'] === 'Budget' && $g['location'] === 'Room 1'
                    && $g['start']['dateTime'] === '2026-12-01T09:00:00+08:00' && $g['start']['timeZone'] === 'Asia/Manila')
                ->andReturn(['id' => 'gid1', 'etag' => '"e1"', 'updated' => '2026-12-01T01:00:00.000Z']);
        });

        (new PushEventToGoogleJob($event->id))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $event->refresh();
        $this->assertSame('gid1', $event->google_event_id);
        $this->assertSame('"e1"', $event->google_etag);
        $this->assertSame('synced', $event->sync_status);
    }

    public function test_push_job_patches_with_etag_when_linked(): void
    {
        $this->connect();
        $event = $this->event(['google_event_id' => 'gid1', 'google_etag' => '"old"', 'sync_status' => 'pending']);
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('patch')->once()->with(\Mockery::any(), 'gid1', \Mockery::type('array'), '"old"')
                ->andReturn(['id' => 'gid1', 'etag' => '"new"', 'updated' => '2026-12-01T02:00:00.000Z']);
        });

        (new PushEventToGoogleJob($event->id))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $this->assertSame('"new"', $event->fresh()->google_etag);
    }

    public function test_etag_conflict_retries_once_without_etag(): void
    {
        $this->connect();
        $event = $this->event(['google_event_id' => 'gid1', 'google_etag' => '"stale"']);
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('patch')->once()->with(\Mockery::any(), 'gid1', \Mockery::type('array'), '"stale"')
                ->andThrow(new GooglePreconditionFailedException('412'));
            $m->shouldReceive('patch')->once()->with(\Mockery::any(), 'gid1', \Mockery::type('array'), null)
                ->andReturn(['id' => 'gid1', 'etag' => '"fresh"', 'updated' => '2026-12-01T02:00:00.000Z']);
        });

        (new PushEventToGoogleJob($event->id))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $this->assertSame('synced', $event->fresh()->sync_status);
    }

    public function test_patch_of_an_event_deleted_in_google_reinserts_it(): void
    {
        $this->connect();
        $event = $this->event(['google_event_id' => 'gone', 'google_etag' => '"x"']);
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('patch')->once()->andThrow(new \App\Services\Calendar\Exceptions\GoogleNotFoundException('404'));
            $m->shouldReceive('insert')->once()->andReturn(['id' => 'newid', 'etag' => '"n"', 'updated' => '2026-12-01T02:00:00.000Z']);
        });

        (new PushEventToGoogleJob($event->id))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $this->assertSame('newid', $event->fresh()->google_event_id);
    }

    public function test_reconnect_relinks_events_kept_from_before_a_disconnect(): void
    {
        Queue::fake();
        $kept = $this->event(['google_event_id' => 'old-gid', 'sync_status' => 'local_only', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('exchangeCode')->andReturn([
            'refresh_token' => 'r', 'access_token' => 'a', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/calendar.events', 'email' => 'jane@crc.pshs.edu.ph',
        ]));

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 's'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 's']))->assertRedirect();

        Queue::assertPushed(PushEventToGoogleJob::class, fn ($j) => $j->eventId === $kept->id);
        $this->assertSame('old-gid', $kept->fresh()->google_event_id); // kept, so the push patches instead of duplicating
    }

    public function test_all_day_event_maps_to_date_fields(): void
    {
        $event = $this->event(['all_day' => true, 'starts_at' => '2026-12-05 00:00:00', 'ends_at' => '2026-12-06 00:00:00']);

        $g = (new GoogleEventMapper())->toGoogle($event);

        $this->assertSame('2026-12-05', $g['start']['date']);
        $this->assertSame('2026-12-06', $g['end']['date']);
        $this->assertArrayNotHasKey('dateTime', $g['start']);
    }

    public function test_revoked_token_marks_needs_reconnect_without_retry(): void
    {
        $conn = $this->connect();
        $event = $this->event();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('insert')->once()->andThrow(new GoogleAuthRevokedException('invalid_grant')));

        (new PushEventToGoogleJob($event->id))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $this->assertSame('needs_reconnect', $conn->fresh()->status);
    }

    public function test_push_job_is_a_noop_when_not_connected(): void
    {
        $this->connect('disconnected');
        $event = $this->event();
        $this->mock(GoogleCalendarGateway::class)->shouldNotReceive('insert');

        (new PushEventToGoogleJob($event->id))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $this->assertNull($event->fresh()->google_event_id);
    }

    public function test_delete_dispatches_delete_job_with_google_id(): void
    {
        Queue::fake();
        $this->connect();
        $event = $this->event(['google_event_id' => 'gid9', 'sync_status' => 'synced']);

        $this->actingAs($this->user)->deleteJson(route('calendar.events.destroy', $event))->assertNoContent();

        Queue::assertPushed(DeleteGoogleEventJob::class, fn ($j) => $j->userId === $this->user->id && $j->googleEventId === 'gid9');
    }

    public function test_delete_job_removes_in_google_and_ignores_404(): void
    {
        $this->connect();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('delete')->once()->with(\Mockery::any(), 'gid9')->andThrow(new GoogleNotFoundException('gone')));

        (new DeleteGoogleEventJob($this->user->id, 'gid9'))->handle(app(GoogleCalendarGateway::class), app(GoogleConnectionService::class));

        $this->assertTrue(true); // no exception escaped
    }

    public function test_reconnect_pushes_at_most_200_future_local_events(): void
    {
        Queue::fake();
        for ($i = 0; $i < 250; $i++) {
            $this->event(['title' => "E{$i}", 'starts_at' => now()->addDays(1 + $i), 'ends_at' => now()->addDays(1 + $i)->addHour()]);
        }
        $this->event(['title' => 'Past', 'starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(5)->addHour()]);
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('exchangeCode')->andReturn([
            'refresh_token' => 'r', 'access_token' => 'a', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/calendar.events', 'email' => 'jane@crc.pshs.edu.ph',
        ]));

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 's'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 's']))->assertRedirect();

        Queue::assertPushed(PushEventToGoogleJob::class, 200);
    }
}
