<?php

namespace Tests\Feature\Mfa;

use App\Models\MfaTrustedDevice;
use App\Models\User;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustedDeviceTest extends TestCase
{
    use RefreshDatabase;

    private TrustedDeviceService $devices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->devices = app(TrustedDeviceService::class);
    }

    private function requestWith(?string $cookieValue, string $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15'): Request
    {
        $request = Request::create('/', 'GET', [], $cookieValue === null ? [] : [TrustedDeviceService::COOKIE => $cookieValue], [], ['HTTP_USER_AGENT' => $ua, 'REMOTE_ADDR' => '10.0.0.5']);

        return $request;
    }

    public function test_trusted_cookie_skips_for_same_user(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));

        $this->assertTrue($this->devices->isTrusted($user, $this->requestWith($cookie->getValue())));
    }

    public function test_cookie_is_httponly_lax_and_thirty_days(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame(TrustedDeviceService::COOKIE, $cookie->getName());
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $cookie->getExpiresTime(), 60);
    }

    public function test_cookie_of_user_a_is_ignored_for_user_b(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $cookie = $this->devices->trust($a, $this->requestWith(null));

        $this->assertFalse($this->devices->isTrusted($b, $this->requestWith($cookie->getValue())));
    }

    public function test_no_cookie_or_garbage_is_not_trusted(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($this->devices->isTrusted($user, $this->requestWith(null)));
        $this->assertFalse($this->devices->isTrusted($user, $this->requestWith('not-a-real-token')));
    }

    public function test_expired_cookie_is_not_trusted(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));

        $this->travel(31)->days();

        $this->assertFalse($this->devices->isTrusted($user, $this->requestWith($cookie->getValue())));
    }

    public function test_revoked_device_is_not_trusted(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));
        $id = MfaTrustedDevice::where('user_id', $user->id)->value('id');

        $this->devices->revoke($user, $id);

        $this->assertFalse($this->devices->isTrusted($user, $this->requestWith($cookie->getValue())));
    }

    public function test_revoke_cannot_touch_another_users_device(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->devices->trust($a, $this->requestWith(null));
        $id = MfaTrustedDevice::where('user_id', $a->id)->value('id');

        $this->devices->revoke($b, $id);

        $this->assertSame(1, MfaTrustedDevice::where('user_id', $a->id)->count());
    }

    public function test_revoke_all_clears_every_row_for_that_user_only(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->devices->trust($a, $this->requestWith(null));
        $this->devices->trust($a, $this->requestWith(null));
        $this->devices->trust($b, $this->requestWith(null));

        $this->devices->revokeAll($a);

        $this->assertSame(0, MfaTrustedDevice::where('user_id', $a->id)->count());
        $this->assertSame(1, MfaTrustedDevice::where('user_id', $b->id)->count());
    }

    public function test_stored_value_is_a_hash_not_the_token(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));

        $stored = MfaTrustedDevice::where('user_id', $user->id)->first();
        $this->assertNotSame($cookie->getValue(), $stored->getRawOriginal('token_hash'));
        $this->assertSame(hash('sha256', $cookie->getValue()), $stored->getRawOriginal('token_hash'));
    }

    public function test_list_labels_devices_and_marks_the_current_one(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));
        $this->devices->trust($user, $this->requestWith(null, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36'));

        $list = $this->devices->list($user, $this->requestWith($cookie->getValue()));

        $this->assertCount(2, $list);
        $this->assertSame(1, $list->where('is_current', true)->count());
        $this->assertContains('Safari on Mac', $list->pluck('label')->all());
        $this->assertContains('Chrome on Windows', $list->pluck('label')->all());
        $this->assertArrayNotHasKey('token_hash', $list->first());
    }

    public function test_using_a_device_bumps_last_used_at(): void
    {
        $user = User::factory()->create();
        $cookie = $this->devices->trust($user, $this->requestWith(null));

        $this->travel(2)->days();
        $this->devices->isTrusted($user, $this->requestWith($cookie->getValue()));

        $this->assertEqualsWithDelta(now()->timestamp, MfaTrustedDevice::first()->last_used_at->timestamp, 5);
    }
}
