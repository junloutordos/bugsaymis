<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Atlas\Threats\AccessLogSignals;
use App\Services\Atlas\Threats\AwsFindings;
use App\Services\HR\NetworkTrustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\TestCase;

/** Threat signals on WatchTower Live Access: what was refused or flagged, never "you are under attack" on guesswork. */
class ThreatBoardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access'], ['value' => true, 'group' => 'atlas']);
        SystemSetting::updateOrCreate(['key' => 'watchtower.command_center'], ['value' => true, 'group' => 'atlas']);
        $this->sources([], []);
    }

    private function viewer(array $perms = ['atlas.watchtower.view', 'atlas.watchtower.security']): User
    {
        $role = Role::create(['name' => 'Threats '.uniqid()]);
        foreach ($perms as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'atlas'])->id);
        }
        $user = User::factory()->create(['email' => uniqid().'@crc.pshs.edu.ph']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function line(string $ip, int $status, string $path, string $cc = 'RU', int $ago = 60): string
    {
        $at = gmdate('d/M/Y:H:i:s +0000', now()->timestamp - $ago);

        return "{$ip} - - [{$at}] \"GET {$path} HTTP/1.1\" {$status} 5 \"-\" \"curl\" rt=0.1 urt=\"-\" xff=\"{$ip}\" uct=\"-\" uht=\"-\" city=\"Moscow\" cc=\"{$cc}\"";
    }

    private function sources(?array $lines, ?array $findings): void
    {
        $this->mock(AccessLogSignals::class, fn (MockInterface $m) => $m->shouldReceive('lines')->andReturn($lines));
        $this->mock(AwsFindings::class, fn (MockInterface $m) => $m->shouldReceive('raw')->andReturn($findings));
    }

    private function board(): array
    {
        Cache::flush();

        return $this->actingAs($this->viewer())->getJson(route('atlas.watchtower.threats'))->assertOk()->json();
    }

    private function finding(float $severity, array $over = []): array
    {
        return array_replace_recursive([
            'Severity' => $severity, 'Title' => 'Something odd', 'Type' => 'Recon:EC2/PortProbe', 'UpdatedAt' => now()->toIso8601String(),
            'Service' => ['Archived' => false, 'Count' => 2],
        ], $over);
    }

    public function test_a_quiet_hour(): void
    {
        $board = $this->board();

        $this->assertSame('quiet', $board['level']);
        $this->assertSame([], $board['events']);
        $this->assertSame(['logs' => true, 'signins' => true, 'aws' => true], $board['sources']);
    }

    public function test_probes_and_rate_limits_are_grouped_by_source_and_ordinary_requests_ignored(): void
    {
        $this->sources([
            $this->line('203.0.113.5', 403, '/.env?x=secret'),
            $this->line('203.0.113.5', 404, '/wp-login.php'),
            $this->line('198.51.100.9', 429, '/login', 'CN'),
            $this->line('198.51.100.20', 200, '/dashboard'),
            $this->line('198.51.100.20', 404, '/favicon-old.png'),
            $this->line('203.0.113.5', 403, '/.git/config', 'RU', 7200),   // more than an hour ago
            'not a request line',
        ], []);

        $board = $this->board();
        $probe = collect($board['events'])->firstWhere('type', 'probe');

        $this->assertSame('watch', $board['level']);
        $this->assertCount(2, $board['events']);
        $this->assertSame(['203.0.113.5', 'RU', 2, 'warn'], [$probe['ip'], $probe['country'], $probe['count'], $probe['severity']]);
        $this->assertStringNotContainsString('secret', json_encode($board));
        $this->assertSame(3, $board['totals']['requests']);
        $this->assertSame(3, array_sum($board['timeline']));
        $this->assertEqualsCanonicalizing(['RU', 'CN'], array_column($board['countries'], 'country'));
    }

    public function test_a_flood_from_one_source_raises_an_alert_but_the_campus_network_never_does(): void
    {
        $this->mock(NetworkTrustService::class, fn (MockInterface $m) => $m->shouldReceive('resolve')
            ->andReturnUsing(fn (?string $ip) => ['status' => $ip === '192.0.2.1' ? 'trusted' : 'untrusted']));
        $this->sources(array_fill(0, 120, $this->line('192.0.2.1', 429, '/login', 'PH')), []);
        $campus = $this->board();
        $this->assertSame('watch', $campus['level']);
        $this->assertTrue($campus['events'][0]['campus']);

        $this->sources(array_fill(0, 120, $this->line('203.0.113.5', 429, '/login')), []);
        $this->assertSame('alert', $this->board()['level']);
    }

    public function test_a_few_wrong_codes_by_staff_are_not_an_attack(): void
    {
        $staff = User::factory()->create(['name' => 'Juana Dela Cruz']);
        AuditLog::create(['user_id' => $staff->id, 'action' => 'mfa.challenge_failed', 'ip_address' => '198.51.100.7']);

        $board = $this->board();

        $this->assertSame('quiet', $board['level']);
        $this->assertSame(['Juana Dela Cruz', 'info'], [$board['events'][0]['who'], $board['events'][0]['severity']]);
        $this->assertSame(1, $board['totals']['signins']);
    }

    public function test_aws_findings_leave_out_samples_and_a_serious_one_alerts(): void
    {
        $sample = $this->finding(8, ['Service' => ['AdditionalInfo' => ['Value' => '{"sample":true}']]]);
        $this->sources([], [$sample]);
        $this->assertSame('quiet', $this->board()['level']);

        $this->sources([], [$sample, $this->finding(5)]);
        $board = $this->board();
        $this->assertSame('watch', $board['level']);
        $this->assertCount(1, $board['findings']);

        $this->sources([], [$this->finding(8)]);
        $this->assertSame('alert', $this->board()['level']);
    }

    public function test_an_unreadable_source_is_never_reported_as_quiet(): void
    {
        $this->sources(null, []);
        $board = $this->board();

        $this->assertSame('unknown', $board['level']);
        $this->assertFalse($board['sources']['logs']);
    }

    public function test_needs_its_own_permission(): void
    {
        $this->actingAs($this->viewer(['atlas.watchtower.view', 'atlas.watchtower.usage']))
            ->getJson(route('atlas.watchtower.threats'))->assertForbidden();
    }
}
