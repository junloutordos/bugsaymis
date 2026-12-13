<?php

namespace Tests\Feature\Impersonation;

use Tests\TestCase;

/**
 * Rehearsal only works because every signing path funnels through two places: DigitalSignatureService
 * (PIN check, assertSigningPin) and the DigitalSignature model (creating event). If a new path writes a
 * signature or checks a signature PIN anywhere else, an Administrator viewing as someone could sign for
 * real. This fails the build when that happens — route the new code through the service instead.
 *
 * @see docs/superpowers/specs/2026-11-14-user-impersonation-design.md
 */
class SigningChokePointGuardTest extends TestCase
{
    private const ALLOWED = ['app/Services/DigitalSignatureService.php'];

    /** Hash checks in a file that handles the PIN but compare something else: ignored line by line, never the whole file. */
    private const NOT_A_PIN_CHECK = [
        'app/Services/SignatureCredentialService.php' => 'Hash::check($code, $entry[\'hash\'])', // the emailed proof code
    ];

    /** @return array<string,string> relative path => contents */
    private function appFiles(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'))) as $f) {
            if ($f->getExtension() === 'php') {
                $files[str_replace(base_path().'/', '', $f->getPathname())] = file_get_contents($f->getPathname());
            }
        }

        return $files;
    }

    /** @return string[] */
    private function filesMatching(string $regex): array
    {
        $hits = [];
        foreach ($this->appFiles() as $path => $src) {
            if (preg_match($regex, $src)) {
                $hits[] = $path;
            }
        }
        sort($hits);

        return $hits;
    }

    public function test_digital_signature_records_are_only_created_by_the_signing_service(): void
    {
        $hits = $this->filesMatching('/DigitalSignature::(create|insert|forceCreate|firstOrCreate|updateOrCreate)\b|new\s+DigitalSignature\b/');

        $this->assertSame(self::ALLOWED, $hits, 'A signature is being written outside DigitalSignatureService — an impersonating Administrator could sign for real.');
    }

    public function test_signature_pins_are_only_compared_by_the_signing_service(): void
    {
        $hits = [];
        foreach ($this->appFiles() as $path => $src) {
            $checked = str_replace(self::NOT_A_PIN_CHECK[$path] ?? '', '', $src);
            if (str_contains($checked, 'Hash::check(') && str_contains($src, 'signature_pin')) {
                $hits[] = $path;
            }
        }
        sort($hits);

        $this->assertSame(self::ALLOWED, $hits, 'A signature PIN is checked outside DigitalSignatureService.');
    }

    public function test_the_service_still_announces_signing_to_the_rehearsal_gate(): void
    {
        $src = file_get_contents(base_path('app/Services/DigitalSignatureService.php'));

        $this->assertGreaterThanOrEqual(2, substr_count($src, 'enterRehearsal()'), 'verifyPin and assertSigningPin must both call the rehearsal gate.');
        $this->assertStringContainsString('enterRehearsal', file_get_contents(base_path('app/Observers/RehearsalGateObserver.php')));
        $this->assertStringContainsString('RehearsalGateObserver', file_get_contents(base_path('app/Observers/DigitalSignatureObserver.php')));
        $this->assertStringContainsString('RehearsalGateObserver', file_get_contents(base_path('app/Observers/ApprovalSnapshotObserver.php')));
    }
}
