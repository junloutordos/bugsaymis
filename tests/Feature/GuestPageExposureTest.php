<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestPageExposureTest extends TestCase
{
    use RefreshDatabase;

    private function makeVersion(): AppVersion
    {
        AppVersion::query()->update(['is_current' => false]);

        return AppVersion::create([
            'version'    => '2.99.999',
            'date'       => now()->addYear()->toDateString(), // newest, so it sorts above any seeded release
            'remarks'    => 'Test release',
            'changes'    => ['features' => [], 'fixes' => ['Fixed a security IDOR'], 'improvements' => []],
            'is_current' => true,
            'is_visible' => true,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function guestPages(): array
    {
        return [
            'login' => ['/login'],
            'public card' => ['/card/junlou'],
            'developer' => ['/developer'],
        ];
    }

    /** @dataProvider guestPages */
    public function test_guest_pages_do_not_share_the_changelog_or_internal_config(string $url): void
    {
        $this->makeVersion();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('appVersion.current', '2.99.999')
            ->where('appVersion.history', [])
            ->where('appVersion.unseen', null)
            ->where('sosConfig', null)
            ->where('borrowingsOverdueCount', 0)
        );
    }

    public function test_signed_in_users_still_receive_the_changelog_and_sos_config(): void
    {
        $this->makeVersion();

        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('appVersion.history.0.version', '2.99.999')
                ->has('sosConfig.holdConfirmSeconds')
            );
    }

    public function test_guest_html_embeds_only_the_public_route_map(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('"login"', $html);
        $this->assertStringContainsString('"student-portal.login"', $html);
        $this->assertStringNotContainsString('hr.employees.index', $html);
        $this->assertStringNotContainsString('payroll.index', $html);
    }

    public function test_signed_in_html_embeds_the_full_route_map(): void
    {
        $html = $this->actingAs(User::factory()->create())->get(route('dashboard'))->getContent();

        $this->assertStringContainsString('hr.employees.index', $html);
    }
}
