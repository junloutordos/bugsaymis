<?php

namespace Tests\Feature\Mfa;

use App\Models\MfaPolicyRow;
use App\Models\MfaTrustedDevice;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\MfaPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MfaSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_mfa_columns_exist(): void
    {
        foreach ([
            'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_recovery_codes', 'two_factor_last_step',
            'mfa_exempt_until', 'mfa_exempt_reason', 'mfa_exempt_by', 'mfa_last_reminded_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), "users.$column missing");
        }
        $this->assertTrue(Schema::hasTable('mfa_trusted_devices'));
        $this->assertTrue(Schema::hasTable('mfa_policy'));
    }

    public function test_secret_is_encrypted_at_rest_and_hidden(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP'])->save();

        $raw = DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertNotSame('JBSWY3DPEHPK3PXP', $raw);
        $this->assertSame('JBSWY3DPEHPK3PXP', $user->fresh()->two_factor_secret);
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->fresh()->toArray());
    }

    public function test_recovery_codes_round_trip_as_array(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_recovery_codes' => ['hash-a', 'hash-b']])->save();

        $this->assertSame(['hash-a', 'hash-b'], $user->fresh()->two_factor_recovery_codes);
    }

    public function test_has_mfa_enabled_follows_confirmed_timestamp(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->hasMfaEnabled());

        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP'])->save();
        $this->assertFalse($user->fresh()->hasMfaEnabled());

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->assertTrue($user->fresh()->hasMfaEnabled());
    }

    public function test_permission_seeder_is_idempotent(): void
    {
        $this->seed(MfaPermissionSeeder::class);
        $this->seed(MfaPermissionSeeder::class);

        $this->assertSame(1, Permission::where('name', 'mfa.policy.manage')->count());
        $this->assertSame(1, Permission::where('name', 'users.mfa.reset')->count());
    }

    public function test_policy_row_is_a_lazy_singleton_and_config_has_guarded_roles(): void
    {
        $a = MfaPolicyRow::current();
        $b = MfaPolicyRow::current();

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, MfaPolicyRow::count());
        $this->assertNull($a->enforce_at);
        $this->assertSame(['Administrator', 'HR', 'Payroll Officer', 'OCD'], config('mfa.non_exemptible_roles'));
        $this->assertSame(30, config('mfa.trust_days'));
    }

    public function test_trusted_device_model_belongs_to_user(): void
    {
        $user = User::factory()->create();
        $device = MfaTrustedDevice::create([
            'user_id' => $user->id, 'token_hash' => str_repeat('a', 64),
            'user_agent' => 'UA', 'ip' => '127.0.0.1', 'expires_at' => now()->addDays(30),
        ]);

        $this->assertTrue($device->user->is($user));
    }
}
