<?php

namespace App\Services\Calendar;

use App\Models\Calendar\GoogleCalendarConnection;
use App\Services\Calendar\Exceptions\GoogleApiUnavailableException;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\Exceptions\GoogleNotFoundException;
use App\Services\Calendar\Exceptions\GooglePreconditionFailedException;
use App\Services\Calendar\Exceptions\GoogleSyncTokenExpiredException;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Exception as GoogleServiceException;

/**
 * The only class that talks to Google (OAuth + Calendar API) for a user's OWN calendar.
 * Event payloads and results are plain arrays in Google's event-resource shape; tests bind a mock of this class.
 */
class GoogleCalendarGateway
{
    private const CALENDAR_ID = 'primary';

    public function authUrl(string $state, string $loginHint): string
    {
        $client = $this->baseClient();
        $client->setState($state);
        $client->setLoginHint($loginHint);
        $client->setHostedDomain(config('services.google_workspace.domain', 'crc.pshs.edu.ph'));
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setIncludeGrantedScopes(false);

        return $client->createAuthUrl();
    }

    /** @return array{refresh_token:?string,access_token:string,expires_in:int,scope:?string,email:string} */
    public function exchangeCode(string $code): array
    {
        $client = $this->baseClient();
        $token = $client->fetchAccessTokenWithAuthCode($code);
        if (isset($token['error'])) {
            throw new \RuntimeException('Google token exchange failed: '.($token['error_description'] ?? $token['error']));
        }

        $payload = ! empty($token['id_token']) ? $client->verifyIdToken($token['id_token']) : null;
        if (! $payload || empty($payload['email'])) {
            throw new \RuntimeException('Google did not return a verifiable email.');
        }
        if (empty($token['refresh_token'])) {
            throw new \RuntimeException('Google did not return a refresh token.');
        }

        return [
            'refresh_token' => $token['refresh_token'],
            'access_token' => $token['access_token'],
            'expires_in' => (int) ($token['expires_in'] ?? 3600),
            'scope' => $token['scope'] ?? null,
            'email' => $payload['email'],
        ];
    }

    public function revoke(string $token): void
    {
        $this->baseClient()->revokeToken($token);
    }

    /** @return array<string,mixed> the created event */
    public function insert(GoogleCalendarConnection $c, array $event): array
    {
        return $this->call($c, fn (Calendar $s) => $this->toArray($s->events->insert(self::CALENDAR_ID, new Event($event))));
    }

    /**
     * @return array<string,mixed> the patched event
     *
     * $etag is accepted for the caller's bookkeeping but NOT sent: the Google client rejects unknown options
     * (there is no `headers` option), so conditional If-Match writes are not available through it and edits
     * are last-write-wins.
     */
    public function patch(GoogleCalendarConnection $c, string $id, array $event, ?string $etag = null): array
    {
        return $this->call($c, fn (Calendar $s) => $this->toArray($s->events->patch(self::CALENDAR_ID, $id, new Event($event))));
    }

    public function delete(GoogleCalendarConnection $c, string $id): void
    {
        $this->call($c, fn (Calendar $s) => $s->events->delete(self::CALENDAR_ID, $id));
    }

    /** @return array{items:array<int,array<string,mixed>>,nextPageToken:?string,nextSyncToken:?string} */
    public function list(GoogleCalendarConnection $c, array $params): array
    {
        return $this->call($c, function (Calendar $s) use ($params) {
            $events = $s->events->listEvents(self::CALENDAR_ID, $params);

            return [
                'items' => array_map(fn ($e) => $this->toArray($e), $events->getItems() ?? []),
                'nextPageToken' => $events->getNextPageToken(),
                'nextSyncToken' => $events->getNextSyncToken(),
            ];
        });
    }

    private function baseClient(): Client
    {
        $client = new Client();
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setRedirectUri(config('services.google_calendar.redirect'));
        $client->setScopes([Calendar::CALENDAR_EVENTS, 'openid', 'email']);

        return $client;
    }

    /** Runs a Calendar call for the connection with a fresh access token, mapping Google errors to our exceptions. */
    private function call(GoogleCalendarConnection $c, callable $fn): mixed
    {
        $service = $this->service($c);

        try {
            return $fn($service);
        } catch (GoogleServiceException $e) {
            throw match ($e->getCode()) {
                401 => new GoogleAuthRevokedException($e->getMessage(), 401, $e),
                403 => $this->isApiDisabled($e) ? new GoogleApiUnavailableException($e->getMessage(), 403, $e) : ($this->isPermissionDenied($e) ? new GoogleAuthRevokedException($e->getMessage(), 403, $e) : $e),
                404 => new GoogleNotFoundException($e->getMessage(), 404, $e),
                410 => new GoogleSyncTokenExpiredException($e->getMessage(), 410, $e),
                412 => new GooglePreconditionFailedException($e->getMessage(), 412, $e),
                default => $e,
            };
        }
    }

    /** Seam for tests: the Calendar service authorised for this connection. */
    protected function service(GoogleCalendarConnection $c): Calendar
    {
        return new Calendar($this->authorizedClient($c));
    }

    /** A 403 that means "the user/admin withdrew Calendar access" (not a rate limit or quota error). */
    private function isPermissionDenied(GoogleServiceException $e): bool
    {
        $reason = $e->getErrors()[0]['reason'] ?? null;

        return in_array($reason, ['insufficientPermissions', 'forbidden'], true);
    }

    /** A 403 meaning the Calendar API is switched off for our Google Cloud project (an Atlas setup issue). */
    private function isApiDisabled(GoogleServiceException $e): bool
    {
        return ($e->getErrors()[0]['reason'] ?? null) === 'accessNotConfigured';
    }

    private function authorizedClient(GoogleCalendarConnection $c): Client
    {
        $client = $this->baseClient();

        if (! $c->access_token || ! $c->expires_at || $c->expires_at->lte(now()->addMinute())) {
            $token = $client->fetchAccessTokenWithRefreshToken((string) $c->refresh_token);
            if (isset($token['error'])) {
                throw new GoogleAuthRevokedException($token['error_description'] ?? $token['error']);
            }
            $c->forceFill([
                'access_token' => $token['access_token'],
                'expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
            ])->save();
        }

        $client->setAccessToken([
            'access_token' => $c->access_token,
            'expires_in' => max(1, now()->diffInSeconds($c->expires_at, false)),
            'created' => now()->timestamp,
        ]);

        return $client;
    }

    private function toArray(Event $event): array
    {
        return json_decode(json_encode($event->toSimpleObject()), true) ?? [];
    }
}
