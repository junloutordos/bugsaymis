<?php

namespace App\Services\Calendar;

use App\Models\Calendar\GoogleCalendarConnection;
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

    /** @return array<string,mixed> the patched event; throws GooglePreconditionFailedException on etag mismatch */
    public function patch(GoogleCalendarConnection $c, string $id, array $event, ?string $etag = null): array
    {
        $opt = $etag ? ['headers' => ['If-Match' => $etag]] : [];

        return $this->call($c, fn (Calendar $s) => $this->toArray($s->events->patch(self::CALENDAR_ID, $id, new Event($event), $opt)));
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
        $client = $this->authorizedClient($c);

        try {
            return $fn(new Calendar($client));
        } catch (GoogleServiceException $e) {
            throw match ($e->getCode()) {
                401 => new GoogleAuthRevokedException($e->getMessage(), 401, $e),
                404 => new GoogleNotFoundException($e->getMessage(), 404, $e),
                410 => new GoogleSyncTokenExpiredException($e->getMessage(), 410, $e),
                412 => new GooglePreconditionFailedException($e->getMessage(), 412, $e),
                default => $e,
            };
        }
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
