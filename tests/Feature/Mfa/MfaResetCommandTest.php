<?php

namespace Tests\Feature\Mfa;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Mfa\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaResetCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_break_glass_command_resets_and_audits(): void
    {
        $user = User::factory()->create(['email' => 'lockedout@crc.pshs.edu.ph', 'account_type' => 'employee', 'status' => 'active']);
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));
        $user->createToken('Dyna', ['dyna']);

        $this->artisan('mfa:reset', ['email' => 'lockedout@crc.pshs.edu.ph', '--reason' => 'All admins locked out'])
            ->expectsOutputToContain('reset')
            ->assertExitCode(0);

        $fresh = $user->fresh();
        $this->assertFalse($fresh->hasMfaEnabled());
        $this->assertSame(0, $fresh->tokens()->count());
        $row = AuditLog::where('action', 'mfa.admin_reset')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->user_id);
        $this->assertStringContainsString('All admins locked out', json_encode($row->new_values));
    }

    public function test_unknown_email_fails_without_touching_anything(): void
    {
        $this->artisan('mfa:reset', ['email' => 'nobody@crc.pshs.edu.ph'])->assertExitCode(1);

        $this->assertSame(0, AuditLog::where('action', 'mfa.admin_reset')->count());
    }
}
