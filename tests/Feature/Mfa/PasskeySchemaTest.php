<?php

namespace Tests\Feature\Mfa;

use App\Models\MfaPasskey;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PasskeySchemaTest extends TestCase
{
    use RefreshDatabase;

    private function passkey(User $user, array $attrs = []): MfaPasskey
    {
        return MfaPasskey::create(array_merge([
            'user_id' => $user->id,
            'credential_id' => 'cred-'.uniqid(),
            'source' => '{"publicKeyCredentialId":"abc"}',
            'sign_count' => 0,
            'name' => 'Laptop passkey',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'transports' => ['internal'],
            'backup_eligible' => true,
            'backed_up' => false,
        ], $attrs));
    }

    public function test_the_table_has_every_column_the_design_needs(): void
    {
        foreach (['id', 'user_id', 'credential_id', 'source', 'sign_count', 'name', 'aaguid', 'transports', 'backup_eligible', 'backed_up', 'last_used_at', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('mfa_passkeys', $column), "mfa_passkeys.$column missing");
        }
    }

    public function test_credential_ids_are_unique(): void
    {
        $user = User::factory()->create();
        $this->passkey($user, ['credential_id' => 'same-id']);

        $this->expectException(QueryException::class);
        $this->passkey(User::factory()->create(), ['credential_id' => 'same-id']);
    }

    public function test_casts_and_the_hidden_source(): void
    {
        $p = $this->passkey(User::factory()->create(), ['last_used_at' => now()]);
        $fresh = $p->fresh();

        $this->assertSame(['internal'], $fresh->transports);
        $this->assertTrue($fresh->backup_eligible);
        $this->assertFalse($fresh->backed_up);
        $this->assertSame(0, $fresh->sign_count);
        $this->assertNotNull($fresh->last_used_at);
        $this->assertArrayNotHasKey('source', $fresh->toArray());
        $this->assertStringContainsString('source', json_encode($fresh->makeVisible('source')->toArray()));
    }

    public function test_a_user_has_many_passkeys_and_they_go_with_the_user(): void
    {
        $user = User::factory()->create();
        $this->passkey($user);
        $this->passkey($user);

        $this->assertSame(2, $user->passkeys()->count());
        $this->assertTrue($user->passkeys->first()->user->is($user));

        $user->delete();

        $this->assertSame(0, MfaPasskey::count());
    }

    public function test_the_flag_defaults_off_and_the_relying_party_follows_app_url(): void
    {
        $this->assertFalse(config('mfa.passkeys.enabled'));
        $this->assertSame(parse_url(config('app.url'), PHP_URL_HOST), config('mfa.passkeys.rp_id'));
        $this->assertSame([rtrim(config('app.url'), '/')], config('mfa.passkeys.origins'));
        $this->assertSame([], config('mfa.passkeys.required_roles'));
        $this->assertFalse(config('mfa.passkeys.require_device_bound'));
        $this->assertSame(300, config('mfa.passkeys.challenge_ttl_seconds'));
        $this->assertSame(60000, config('mfa.passkeys.timeout_ms'));
    }

    public function test_every_nginx_permissions_policy_line_allows_webauthn(): void
    {
        $conf = file_get_contents(base_path('docker/nginx-app.conf'));
        preg_match_all('/add_header Permissions-Policy\s+"([^"]+)"/', $conf, $m);

        $this->assertCount(4, $m[1], 'expected the four repeated Permissions-Policy lines');
        foreach ($m[1] as $line) {
            $this->assertStringContainsString('publickey-credentials-get=(self)', $line);
            $this->assertStringContainsString('publickey-credentials-create=(self)', $line);
            $this->assertStringContainsString('microphone=(self)', $line, 'existing directives must be kept');
        }
    }
}
