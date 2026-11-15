<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar\GoogleCalendarConnection;
use App\Models\User;
use App\Services\Calendar\Exceptions\GoogleApiUnavailableException;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\GoogleCalendarGateway;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\Resource\Events;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Exercises the real gateway against a faked Google Events resource (no network). */
class GoogleGatewayTest extends TestCase
{
    use RefreshDatabase;

    private function gatewayWith(Events $events): GoogleCalendarGateway
    {
        $calendar = new Calendar(new Client());
        $calendar->events = $events;

        $gateway = Mockery::mock(GoogleCalendarGateway::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $gateway->shouldReceive('service')->andReturn($calendar);

        return $gateway;
    }

    private function connection(): GoogleCalendarConnection
    {
        $user = User::factory()->create(['account_type' => 'employee']);

        return GoogleCalendarConnection::create([
            'user_id' => $user->id, 'google_email' => $user->email, 'refresh_token' => 'r', 'access_token' => 'a',
            'expires_at' => now()->addHour(), 'status' => 'connected',
        ]);
    }

    public function test_patch_sends_only_options_the_google_client_accepts(): void
    {
        $events = Mockery::mock(Events::class);
        $events->shouldReceive('patch')->once()
            ->withArgs(function ($calendarId, $id, $event, $opt = []) {
                // The google client throws on any unknown option (e.g. 'headers'); only known params may pass.
                return $calendarId === 'primary' && $id === 'gid1' && $event instanceof Event && $opt === [];
            })
            ->andReturn(new Event(['id' => 'gid1', 'etag' => '"e2"']));

        $result = $this->gatewayWith($events)->patch($this->connection(), 'gid1', ['summary' => 'X'], '"stale-etag"');

        $this->assertSame('gid1', $result['id']);
    }

    public function test_insufficient_permissions_403_is_treated_as_a_revoked_grant(): void
    {
        $e = new GoogleServiceException('forbidden', 403, null, [['reason' => 'insufficientPermissions', 'message' => 'x']]);
        $events = Mockery::mock(Events::class);
        $events->shouldReceive('insert')->andThrow($e);

        $this->expectException(GoogleAuthRevokedException::class);

        $this->gatewayWith($events)->insert($this->connection(), ['summary' => 'X']);
    }

    public function test_calendar_api_not_enabled_403_is_not_a_revoked_grant(): void
    {
        $e = new GoogleServiceException('Google Calendar API has not been used in project 1 before or it is disabled.', 403, null, [['reason' => 'accessNotConfigured', 'message' => 'x']]);
        $events = Mockery::mock(Events::class);
        $events->shouldReceive('insert')->andThrow($e);

        $this->expectException(GoogleApiUnavailableException::class);

        $this->gatewayWith($events)->insert($this->connection(), ['summary' => 'X']);
    }

    public function test_rate_limit_403_is_not_a_revoked_grant(): void
    {
        $e = new GoogleServiceException('slow down', 403, null, [['reason' => 'rateLimitExceeded', 'message' => 'x']]);
        $events = Mockery::mock(Events::class);
        $events->shouldReceive('insert')->andThrow($e);

        $this->expectException(GoogleServiceException::class);

        $this->gatewayWith($events)->insert($this->connection(), ['summary' => 'X']);
    }
}
