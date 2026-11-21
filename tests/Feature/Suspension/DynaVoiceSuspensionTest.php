<?php

namespace Tests\Feature\Suspension;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaVoiceTokens;
use App\Services\UserSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DynaVoiceSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-realtime-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['dyna.realtime.secret' => self::SECRET, 'dyna.realtime.url' => 'wss://voice.example/ws']);
    }

    private function voiceMember(): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        DynaUserSetting::create(['user_id' => $user->id, 'voice_enabled' => true]);

        return $user->fresh();
    }

    private function gatewayRequest(User $user, string $sid): Request
    {
        $body = json_encode(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi']);
        $ts = (string) now()->timestamp;

        return Request::create('/api/internal/dyna/voice/ask', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DYNA_TIMESTAMP' => $ts,
            'HTTP_X_DYNA_SIGNATURE' => hash_hmac('sha256', "{$ts}.{$body}", self::SECRET),
        ], $body);
    }

    public function test_open_voice_session_stops_answering_once_the_user_is_suspended(): void
    {
        $tokens = app(DynaVoiceTokens::class);
        $user = $this->voiceMember();
        $sid = $tokens->issue($user)['session_id'];

        $this->assertNotNull($tokens->userForRequest($this->gatewayRequest($user, $sid)));

        $user->forceFill(['suspended_at' => now(), 'suspended_until' => null, 'suspension_reason' => 'Review'])->save();

        $this->assertNull($tokens->userForRequest($this->gatewayRequest($user, $sid)));
    }

    public function test_suspending_a_user_ends_their_voice_sessions(): void
    {
        $tokens = app(DynaVoiceTokens::class);
        $user = $this->voiceMember();
        $sid = $tokens->issue($user)['session_id'];
        $this->assertNotNull(Cache::get('dyna:voice:'.$sid));

        $actor = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        app(UserSuspensionService::class)->suspend($user, $actor, 'Pending investigation', null);

        $this->assertNull(Cache::get('dyna:voice:'.$sid));
        $this->assertNull(Cache::get('dyna:voice:user:'.$user->id));
    }
}
