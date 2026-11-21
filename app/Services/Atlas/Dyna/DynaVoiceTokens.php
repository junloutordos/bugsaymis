<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;
use App\Models\Atlas\DynaSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Trust between Laravel and the realtime voice gateway.
 *
 * Browser -> gateway: a short-lived token. Format: base64url(JSON {uid, sid, exp, mx, vc}) + "." + base64url(HMAC-SHA256(secret, body)),
 * exp in seconds (the gateway's auth.js verifies this exact format).
 * Gateway -> Laravel: each question is signed, X-Dyna-Signature = hex HMAC-SHA256(secret, "{timestamp}.{rawBody}").
 * Each token starts a voice session that Laravel remembers (cache) so a question for an unknown or revoked session is refused.
 */
class DynaVoiceTokens
{
    private const MAX_SKEW_SECONDS = 60;

    public function __construct(private readonly DynaAccess $access) {}

    public function configured(): bool
    {
        return (string) config('dyna.realtime.secret') !== '';
    }

    /** @return array{token:string, url:string, expires_in:int, session_id:string} */
    public function issue(User $user): array
    {
        $ttl = (int) config('dyna.realtime.token_ttl', 60);
        $sid = (string) Str::uuid();

        $body = $this->b64(json_encode(['uid' => $user->id, 'sid' => $sid, 'exp' => now()->timestamp + $ttl, 'mx' => $this->maxMinutes(), 'vc' => $this->access->voiceId($user)]));
        $token = $body.'.'.$this->b64(hash_hmac('sha256', $body, $this->secret(), true));

        Cache::put($this->key($sid), ['user_id' => $user->id, 'conversation_id' => null], now()->addMinutes($this->maxMinutes()));
        Cache::put($this->userKey($user->id), array_values(array_unique([...(array) Cache::get($this->userKey($user->id), []), $sid])), now()->addMinutes($this->maxMinutes()));

        return ['token' => $token, 'url' => (string) config('dyna.realtime.url'), 'expires_in' => $ttl, 'session_id' => $sid];
    }

    /**
     * Checks a gateway request and returns [user, sessionId], or null when anything is wrong: bad or missing
     * signature, stale timestamp, unknown session, session of another user, or the person lost access/voice since.
     *
     * @return array{0:User,1:string}|null
     */
    public function userForRequest(Request $request): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $timestamp = (string) $request->header('X-Dyna-Timestamp');
        $signature = (string) $request->header('X-Dyna-Signature');
        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $this->secret());

        if (! ctype_digit($timestamp) || ! hash_equals($expected, $signature) || abs(now()->timestamp - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return null;
        }

        $sid = (string) $request->input('session_id');
        $session = Cache::get($this->key($sid));
        if (! $session || (int) $session['user_id'] !== (int) $request->input('user_id')) {
            return null;
        }

        $user = User::find($session['user_id']);
        if (! $user || $user->isSuspended() || ! $this->access->allows($user) || ! $this->access->voiceEnabled($user)) {
            return null;
        }

        return [$user, $sid];
    }

    /** Ends every live voice session of a person (on logout), so a microphone left open cannot keep talking to their Atlas. */
    public function endSessionsFor(User $user): void
    {
        foreach ((array) Cache::get($this->userKey($user->id), []) as $sid) {
            Cache::forget($this->key($sid));
        }
        Cache::forget($this->userKey($user->id));
    }

    /** One chat per voice session, so the spoken exchange shows up in the person's history. */
    public function conversationId(string $sid): ?int
    {
        return Cache::get($this->key($sid))['conversation_id'] ?? null;
    }

    public function rememberConversation(string $sid, int $conversationId): void
    {
        $session = Cache::get($this->key($sid));
        if ($session) {
            Cache::put($this->key($sid), ['conversation_id' => $conversationId] + $session, now()->addMinutes($this->maxMinutes()));
        }
    }

    /** How long a voice session may last: the administrator's limit (Dyna Access page), plus a little slack for the token handshake. */
    private function maxMinutes(): int
    {
        return (int) DynaSetting::get('voice_max_session_minutes', config('dyna.realtime.max_session_minutes', 30));
    }

    private function userKey(int $userId): string
    {
        return 'dyna:voice:user:'.$userId;
    }

    private function key(string $sid): string
    {
        return 'dyna:voice:'.$sid;
    }

    private function secret(): string
    {
        return (string) config('dyna.realtime.secret');
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
