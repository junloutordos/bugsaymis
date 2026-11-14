<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\GoogleCalendarConnection;
use App\Models\Role;
use App\Models\User;
use App\Services\Calendar\GoogleCalendarGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class GoogleConnectionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_calendar.enabled' => true]);
        $this->user = User::factory()->create(['account_type' => 'employee', 'email' => 'jane@crc.pshs.edu.ph']);
    }

    private function tokens(string $email = 'jane@crc.pshs.edu.ph'): array
    {
        return [
            'refresh_token' => 'refresh-secret-123',
            'access_token' => 'access-secret-456',
            'expires_in' => 3600,
            'scope' => 'https://www.googleapis.com/auth/calendar.events openid email',
            'email' => $email,
        ];
    }

    public function test_flag_off_returns_404(): void
    {
        config(['services.google_calendar.enabled' => false]);

        $this->actingAs($this->user)->get(route('calendar.google.connect'))->assertNotFound();
        $this->actingAs($this->user)->get(route('calendar.google.callback', ['code' => 'x', 'state' => 'y']))->assertNotFound();
    }

    public function test_connect_redirects_to_google_and_stores_state(): void
    {
        $this->mock(GoogleCalendarGateway::class, function (MockInterface $m) {
            $m->shouldReceive('authUrl')
                ->once()
                ->withArgs(fn (string $state, string $hint) => strlen($state) >= 32 && $hint === 'jane@crc.pshs.edu.ph')
                ->andReturn('https://accounts.google.com/o/oauth2/v2/auth?stub=1');
        });

        $this->actingAs($this->user)->get(route('calendar.google.connect'))
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?stub=1');

        $this->assertNotEmpty(session('calendar_google_state'));
    }

    public function test_callback_rejects_bad_state(): void
    {
        $this->mock(GoogleCalendarGateway::class)->shouldNotReceive('exchangeCode');

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 'good-state'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 'forged']))
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('google_calendar_connections', 0);
    }

    public function test_callback_rejects_mismatched_google_email(): void
    {
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('exchangeCode')->andReturn($this->tokens('someone.else@gmail.com')));

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 's'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 's']))
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('google_calendar_connections', 0);
    }

    public function test_callback_stores_encrypted_tokens_and_connects(): void
    {
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('exchangeCode')->with('c')->andReturn($this->tokens()));

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 's'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 's']))
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('success');

        $c = GoogleCalendarConnection::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('connected', $c->status);
        $this->assertSame('refresh-secret-123', $c->refresh_token);
        $raw = DB::table('google_calendar_connections')->where('id', $c->id)->first();
        $this->assertStringNotContainsString('refresh-secret-123', $raw->refresh_token);
        $this->assertStringNotContainsString('access-secret-456', $raw->access_token);
    }

    public function test_callback_rejects_a_grant_without_calendar_access(): void
    {
        $tokens = $this->tokens();
        $tokens['scope'] = 'openid email'; // user unticked the Calendar permission
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('exchangeCode')->andReturn($tokens));

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 's'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 's']))
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('google_calendar_connections', 0);
    }

    public function test_oauth_error_shows_flash_not_500(): void
    {
        $this->actingAs($this->user)
            ->get(route('calendar.google.callback', ['error' => 'access_denied']))
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('error');
    }

    public function test_exchange_failure_shows_flash_not_500(): void
    {
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('exchangeCode')->andThrow(new \RuntimeException('invalid_grant')));

        $this->actingAs($this->user)->withSession(['calendar_google_state' => 's'])
            ->get(route('calendar.google.callback', ['code' => 'c', 'state' => 's']))
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('error');
    }

    public function test_disconnect_revokes_unlinks_and_removes_google_origin_events(): void
    {
        $conn = GoogleCalendarConnection::create([
            'user_id' => $this->user->id, 'google_email' => 'jane@crc.pshs.edu.ph',
            'refresh_token' => 'r', 'access_token' => 'a', 'status' => 'connected', 'sync_token' => 'tok',
        ]);
        $mine = CalendarEvent::create([
            'user_id' => $this->user->id, 'title' => 'Mine', 'starts_at' => now(), 'ends_at' => now()->addHour(),
            'google_event_id' => 'g1', 'sync_status' => 'synced', 'source' => 'atlas',
        ]);
        $theirs = CalendarEvent::create([
            'user_id' => $this->user->id, 'title' => 'From Google', 'starts_at' => now(), 'ends_at' => now()->addHour(),
            'google_event_id' => 'g2', 'sync_status' => 'synced', 'source' => 'google',
        ]);
        $this->mock(GoogleCalendarGateway::class, fn (MockInterface $m) => $m->shouldReceive('revoke')->once()->with('r'));

        $this->actingAs($this->user)->deleteJson(route('calendar.google.disconnect'))->assertOk();

        $conn->refresh();
        $this->assertSame('disconnected', $conn->status);
        $this->assertNull($conn->refresh_token);
        $this->assertNull($conn->sync_token);
        $mine->refresh();
        $this->assertSame('g1', $mine->google_event_id); // kept so a reconnect re-links instead of duplicating
        $this->assertSame('local_only', $mine->sync_status);
        $this->assertDatabaseMissing('calendar_events', ['id' => $theirs->id]);
    }

    public function test_connect_blocked_while_impersonating(): void
    {
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $target = User::factory()->create(['account_type' => 'employee']);
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'calendar google check'])
            ->assertOk();
        $this->mock(GoogleCalendarGateway::class)->shouldNotReceive('authUrl');

        $this->get(route('calendar.google.connect'))->assertForbidden();
    }
}
