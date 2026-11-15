<?php

namespace Tests\Feature\Calendar;

use App\Jobs\Calendar\SyncGoogleCalendarJob;
use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\GoogleCalendarConnection;
use App\Models\Role;
use App\Models\User;
use App\Services\Calendar\Exceptions\GoogleApiUnavailableException;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\Exceptions\GoogleSyncTokenExpiredException;
use App\Services\Calendar\GoogleCalendarGateway;
use App\Services\Calendar\GoogleSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class GoogleSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_calendar.enabled' => true]);
        $this->user = User::factory()->create(['account_type' => 'employee', 'email' => 'jane@crc.pshs.edu.ph']);
    }

    private function connect(array $attrs = [], ?User $user = null): GoogleCalendarConnection
    {
        return GoogleCalendarConnection::create($attrs + [
            'user_id' => ($user ?? $this->user)->id, 'google_email' => 'jane@crc.pshs.edu.ph',
            'refresh_token' => 'r', 'access_token' => 'a', 'expires_at' => now()->addHour(), 'status' => 'connected',
        ]);
    }

    private function g(string $id, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'etag' => '"e-'.$id.'"', 'status' => 'confirmed', 'summary' => 'Event '.$id,
            'start' => ['dateTime' => '2026-12-02T09:00:00+08:00'], 'end' => ['dateTime' => '2026-12-02T10:00:00+08:00'],
            'updated' => '2026-11-20T00:00:00.000Z',
        ];
    }

    private function page(array $items, ?string $syncToken = 'tok-next', ?string $next = null): array
    {
        return ['items' => $items, 'nextPageToken' => $next, 'nextSyncToken' => $syncToken];
    }

    private function sync(GoogleCalendarConnection $c): void
    {
        app(GoogleSyncService::class)->sync($c->fresh());
    }

    public function test_full_sync_creates_google_origin_events(): void
    {
        $c = $this->connect();
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('list')->once()
                ->withArgs(fn ($conn, array $p) => ($p['singleEvents'] ?? false) === true && isset($p['timeMin'], $p['timeMax']) && ! isset($p['syncToken']))
                ->andReturn($this->page([$this->g('g1'), $this->g('g2')]));
        });

        $this->sync($c);

        $this->assertDatabaseHas('calendar_events', ['user_id' => $this->user->id, 'google_event_id' => 'g1', 'source' => 'google', 'sync_status' => 'synced', 'title' => 'Event g1']);
        $this->assertSame(2, CalendarEvent::where('source', 'google')->count());
        $c->refresh();
        $this->assertSame('tok-next', $c->sync_token);
        $this->assertNotNull($c->last_synced_at);
    }

    public function test_google_event_without_title_gets_placeholder_and_all_day_date_maps(): void
    {
        $c = $this->connect();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([
            ['id' => 'ad1', 'etag' => '"x"', 'status' => 'confirmed', 'start' => ['date' => '2026-12-05'], 'end' => ['date' => '2026-12-06'], 'updated' => '2026-11-20T00:00:00Z'],
        ])));

        $this->sync($c);

        $e = CalendarEvent::where('google_event_id', 'ad1')->firstOrFail();
        $this->assertSame('(No title)', $e->title);
        $this->assertTrue($e->all_day);
        $this->assertSame('2026-12-05', $e->starts_at->toDateString());
        $this->assertSame('2026-12-06', $e->ends_at->toDateString());
    }

    public function test_incremental_sync_updates_and_cancels(): void
    {
        $c = $this->connect(['sync_token' => 'tok1']);
        CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'Old', 'starts_at' => '2026-12-02 09:00:00', 'ends_at' => '2026-12-02 10:00:00',
            'google_event_id' => 'g1', 'source' => 'google', 'sync_status' => 'synced', 'google_updated_at' => '2026-11-01 00:00:00']);
        CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'Doomed', 'starts_at' => '2026-12-03 09:00:00', 'ends_at' => '2026-12-03 10:00:00',
            'google_event_id' => 'g2', 'source' => 'google', 'sync_status' => 'synced']);
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('list')->once()->withArgs(fn ($conn, array $p) => ($p['syncToken'] ?? null) === 'tok1' && ! isset($p['timeMin']))
                ->andReturn($this->page([$this->g('g1', ['summary' => 'Renamed in Google']), ['id' => 'g2', 'status' => 'cancelled']], 'tok2'));
        });

        $this->sync($c);

        $this->assertSame('Renamed in Google', CalendarEvent::where('google_event_id', 'g1')->first()->title);
        $this->assertDatabaseMissing('calendar_events', ['google_event_id' => 'g2']);
        $this->assertSame('tok2', $c->fresh()->sync_token);
    }

    public function test_google_cancellation_cascades_reminders(): void
    {
        $c = $this->connect(['sync_token' => 'tok1']);
        $e = CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'X', 'starts_at' => '2026-12-03 09:00:00', 'ends_at' => '2026-12-03 10:00:00',
            'google_event_id' => 'g2', 'source' => 'google']);
        $e->reminders()->create(['minutes_before' => 10, 'channels' => ['in_app'], 'remind_at' => '2026-12-03 08:50:00']);
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([['id' => 'g2', 'status' => 'cancelled']])));

        $this->sync($c);

        $this->assertDatabaseCount('calendar_event_reminders', 0);
    }

    public function test_google_side_time_change_moves_reminders(): void
    {
        $c = $this->connect(['sync_token' => 'tok1']);
        $e = CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'Moves', 'starts_at' => '2026-12-02 09:00:00', 'ends_at' => '2026-12-02 10:00:00',
            'google_event_id' => 'g1', 'source' => 'google', 'google_updated_at' => '2026-11-01 00:00:00']);
        $e->reminders()->create(['minutes_before' => 10, 'channels' => ['in_app'], 'remind_at' => '2026-12-02 08:50:00', 'sent_at' => '2026-12-02 08:50:00']);
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([
            $this->g('g1', ['start' => ['dateTime' => '2026-12-05T14:00:00+08:00'], 'end' => ['dateTime' => '2026-12-05T15:00:00+08:00']]),
        ])));

        $this->sync($c);

        $r = $e->fresh()->reminders->first();
        $this->assertSame('2026-12-05 13:50:00', $r->remind_at->format('Y-m-d H:i:s'));
        $this->assertNull($r->sent_at);
    }

    public function test_one_bad_google_item_does_not_wedge_the_sync(): void
    {
        $c = $this->connect();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([
            ['id' => 'bad', 'status' => 'confirmed', 'start' => ['dateTime' => 'not-a-date'], 'end' => ['dateTime' => 'not-a-date']],
            $this->g('good', ['location' => str_repeat('L', 400)]),
        ])));

        $this->sync($c);

        $good = CalendarEvent::where('google_event_id', 'good')->first();
        $this->assertNotNull($good);
        $this->assertSame(255, mb_strlen($good->location));
        $this->assertSame('tok-next', $c->fresh()->sync_token);
    }

    public function test_older_google_copy_does_not_overwrite_a_newer_local_edit(): void
    {
        $c = $this->connect(['sync_token' => 'tok1']);
        $e = CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'Local edit', 'starts_at' => '2026-12-02 09:00:00', 'ends_at' => '2026-12-02 10:00:00',
            'google_event_id' => 'g1', 'source' => 'atlas', 'google_updated_at' => '2026-11-01 00:00:00']);
        $e->forceFill(['updated_at' => now()])->saveQuietly();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([$this->g('g1', ['summary' => 'Stale Google title', 'updated' => '2026-11-10T00:00:00.000Z'])])));

        $this->sync($c);

        $this->assertSame('Local edit', $e->fresh()->title);
    }

    public function test_echo_of_our_own_push_is_ignored(): void
    {
        $c = $this->connect(['sync_token' => 'tok1']);
        $e = CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'Mine', 'starts_at' => '2026-12-02 09:00:00', 'ends_at' => '2026-12-02 10:00:00',
            'google_event_id' => 'g1', 'source' => 'atlas', 'google_updated_at' => '2026-11-20 08:00:00']); // = 2026-11-20T00:00Z in Manila
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([$this->g('g1', ['summary' => 'Same moment'])])));

        $this->sync($c);

        $this->assertSame('Mine', $e->fresh()->title);
    }

    public function test_410_triggers_full_resync(): void
    {
        $c = $this->connect(['sync_token' => 'dead']);
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('list')->once()->withArgs(fn ($conn, array $p) => ($p['syncToken'] ?? null) === 'dead')->andThrow(new GoogleSyncTokenExpiredException('gone'));
            $m->shouldReceive('list')->once()->withArgs(fn ($conn, array $p) => ! isset($p['syncToken']) && isset($p['timeMin']))->andReturn($this->page([$this->g('g1')], 'fresh'));
        });

        $this->sync($c);

        $this->assertSame('fresh', $c->fresh()->sync_token);
        $this->assertDatabaseHas('calendar_events', ['google_event_id' => 'g1']);
    }

    public function test_revoked_token_flips_to_needs_reconnect(): void
    {
        $c = $this->connect();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andThrow(new GoogleAuthRevokedException('invalid_grant')));

        $this->sync($c);

        $this->assertSame('needs_reconnect', $c->fresh()->status);
    }

    public function test_api_not_enabled_flags_api_unavailable_not_needs_reconnect_and_heals_on_next_sync(): void
    {
        $c = $this->connect();
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->once()->andThrow(new GoogleApiUnavailableException('Calendar API disabled')));

        $this->sync($c);

        $this->assertSame('api_unavailable', $c->fresh()->status);
        $this->assertStringContainsString('Calendar API disabled', $c->fresh()->last_error);

        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('list')->andReturn($this->page([])));

        $this->sync($c->fresh());

        $this->assertSame('connected', $c->fresh()->status);
        $this->assertNull($c->fresh()->last_error);
    }

    public function test_full_sync_stops_at_2500_events(): void
    {
        $c = $this->connect();
        $n = 0;
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) use (&$n) {
            $m->shouldReceive('list')->times(10)->andReturnUsing(function () use (&$n) {
                $items = [];
                for ($i = 0; $i < 250; $i++) {
                    $items[] = $this->g('e'.(++$n));
                }

                return $this->page($items, null, 'more');
            });
        });

        $this->sync($c);

        $this->assertSame(2500, CalendarEvent::where('source', 'google')->count());
        $this->assertNull($c->fresh()->sync_token);
    }

    public function test_sync_skips_when_not_connected_or_flag_off(): void
    {
        $c = $this->connect(['status' => 'needs_reconnect']);
        $this->mock(GoogleCalendarGateway::class)->shouldNotReceive('list');

        $this->sync($c);
        config(['services.google_calendar.enabled' => false]);
        $c->update(['status' => 'connected']);
        $this->sync($c);

        $this->assertDatabaseCount('calendar_events', 0);
    }

    public function test_scheduled_command_skips_inactive_connections(): void
    {
        Queue::fake();
        $active = $this->connect(['last_opened_at' => now()->subDays(2)]);
        $idle = $this->connect(['last_opened_at' => now()->subDays(30)], User::factory()->create(['account_type' => 'employee']));
        $never = $this->connect([], User::factory()->create(['account_type' => 'employee']));

        Artisan::call('calendar:google-sync');

        Queue::assertPushed(SyncGoogleCalendarJob::class, 1);
        Queue::assertPushed(SyncGoogleCalendarJob::class, fn ($j) => $j->userId === $this->user->id);
    }

    public function test_opening_calendar_updates_last_opened_at_at_most_hourly_and_queues_sync(): void
    {
        Queue::fake();
        $c = $this->connect(['last_synced_at' => now()->subMinutes(10)]);

        $this->actingAs($this->user)->get(route('calendar.index'))->assertOk();
        $first = $c->fresh()->last_opened_at;
        $this->assertNotNull($first);
        Queue::assertPushed(SyncGoogleCalendarJob::class, 1);

        $this->travel(5)->minutes();
        $this->actingAs($this->user)->get(route('calendar.index'))->assertOk();
        $this->assertTrue($c->fresh()->last_opened_at->equalTo($first));
    }

    public function test_recently_synced_connection_does_not_queue_another_sync(): void
    {
        Queue::fake();
        $this->connect(['last_synced_at' => now()->subSeconds(30)]);

        $this->actingAs($this->user)->get(route('calendar.index'))->assertOk();

        Queue::assertNotPushed(SyncGoogleCalendarJob::class);
    }

    public function test_sync_now_queues_a_job(): void
    {
        Queue::fake();
        $this->connect();

        $this->actingAs($this->user)->postJson(route('calendar.google.sync'))->assertStatus(202);

        Queue::assertPushed(SyncGoogleCalendarJob::class, 1);
    }

    public function test_sync_endpoint_blocked_while_impersonating(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $target = User::factory()->create(['account_type' => 'employee']);
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
        $this->actingAs($admin)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'calendar sync check'])->assertOk();

        $this->postJson(route('calendar.google.sync'))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_recurring_google_instance_is_read_only(): void
    {
        $e = CalendarEvent::create(['user_id' => $this->user->id, 'title' => 'Weekly', 'starts_at' => '2026-12-02 09:00:00', 'ends_at' => '2026-12-02 10:00:00',
            'google_event_id' => 'abc123_20261202T010000Z', 'source' => 'google']);

        $feed = $this->actingAs($this->user)->getJson(route('calendar.events.index', ['start' => '2026-12-01', 'end' => '2026-12-31']))->json();
        $this->assertFalse(collect($feed)->firstWhere('title', 'Weekly')['editable']);

        $this->actingAs($this->user)->patchJson(route('calendar.events.update', $e), [
            'title' => 'Hacked', 'starts_at' => '2026-12-02T09:00:00+08:00', 'ends_at' => '2026-12-02T10:00:00+08:00',
        ])->assertForbidden();
        $this->assertSame('Weekly', $e->fresh()->title);
    }
}
