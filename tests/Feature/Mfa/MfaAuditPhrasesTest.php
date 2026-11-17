<?php

namespace Tests\Feature\Mfa;

use App\Services\AuditLogPresenter;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MfaAuditPhrasesTest extends TestCase
{
    private const EXPECTED = [
        'mfa.enrolled', 'mfa.challenge_passed', 'mfa.challenge_failed', 'mfa.recovery_used', 'mfa.codes_regenerated',
        'mfa.device_trusted', 'mfa.device_revoked', 'mfa.lockout', 'mfa.policy_updated', 'mfa.exemption_granted',
        'mfa.exemption_revoked', 'mfa.admin_reset', 'mfa.reminder_sent', 'mfa.step_up_passed', 'mfa.dyna_cutover',
        'mfa.passkey_added', 'mfa.passkey_renamed', 'mfa.passkey_removed', 'mfa.passkey_used', 'mfa.passkey_failed', 'mfa.passkey_clone_suspected',
    ];

    public function test_every_mfa_action_has_a_plain_language_phrase(): void
    {
        foreach (self::EXPECTED as $code) {
            $this->assertArrayHasKey($code, AuditLogPresenter::PHRASES, "$code has no phrase");
            $this->assertNotSame('', AuditLogPresenter::PHRASES[$code]);
        }
    }

    public function test_every_mfa_action_written_in_app_code_is_covered(): void
    {
        $written = [];
        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match_all("/(?:'action'\s*=>|->audit\()\s*'(mfa\.[a-z_]+)'/", $file->getContents(), $m)) {
                $written = array_merge($written, $m[1]);
            }
        }

        $this->assertNotEmpty($written);
        foreach (array_unique($written) as $code) {
            $this->assertArrayHasKey($code, AuditLogPresenter::PHRASES, "$code is written but has no phrase");
        }
    }

    public function test_mfa_rows_are_attributed_to_their_own_module(): void
    {
        $this->assertSame('Multi-factor sign-in', AuditLogPresenter::ACTION_MODULES['mfa']);
    }
}
