<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The changelog is visible to every signed-in user (employees, students, parents). A few old entries named
 * the exact weakness or infrastructure behind a fix. Reword them to say what users gained, without the detail.
 *
 * Data-only and idempotent: an entry is rewritten only while its old text is still present.
 */
return new class extends Migration
{
    /** @return array<string, array<string, string>> version => [old text => new text] */
    private function rewrites(): array
    {
        return [
            '2.70.088' => [
                'Closed a sign-in security gap: Google sign-in now runs through a secure server-side flow that verifies your PSHS-CRC account before logging you in'
                    => 'Improved Google sign-in so it verifies your PSHS-CRC account before logging you in',
            ],
            '2.57.076' => [
                'Fixed a MySQL 64-character foreign-key length issue and a dry-run data leak in Research Requirements'
                    => 'Fixed data-handling issues in Research Requirements',
                'Fixed an unauthenticated Gantimpala kiosk endpoint that let anyone enumerate the employee directory'
                    => 'Improved access controls on the Gantimpala kiosk',
            ],
            '2.41.049' => [
                'Security audit remediation — corrected S3 storage-disk usage, mPDF temp-directory handling, dependency CVEs, and converted the remaining file-upload flows to base64 for Cloudflare WAF compliance'
                    => 'Security and reliability improvements across file handling, PDF generation and uploads',
                'Fixed a security IDOR in the Announcements/AtlasGo media proxy'
                    => 'Improved access checks for announcement media',
            ],
            '2.19.026' => [
                'Moved chat attachment delivery to secure private storage instead of public/multipart uploads'
                    => 'Improved how chat attachments are delivered',
                'Private AWS S3 media delivery, encrypted AWS infrastructure, automated backups, security controls, and CI/CD deployment'
                    => 'Private media delivery, encrypted infrastructure, automated backups, and automated deployment',
                'Hardened file uploads and rich-text content system-wide against unsafe file types and cross-site scripting'
                    => 'Hardened file uploads and rich-text content across the system',
                'Strengthened production security posture with encrypted infrastructure, audit logging, rate limiting, and dependency patching'
                    => 'Strengthened production security and monitoring',
            ],
        ];
    }

    private function apply(array $map): void
    {
        foreach ($map as $version => $pairs) {
            $row = DB::table('app_versions')->where('version', $version)->first();
            if (! $row) {
                continue;
            }

            $changes = json_decode($row->changes, true);
            if (! is_array($changes)) {
                continue;
            }

            $touched = false;
            foreach ($changes as $group => $items) {
                if (! is_array($items)) {
                    continue;
                }
                foreach ($items as $i => $item) {
                    if (is_string($item) && isset($pairs[$item])) {
                        $changes[$group][$i] = $pairs[$item];
                        $touched = true;
                    }
                }
            }

            if ($touched) {
                DB::table('app_versions')->where('id', $row->id)->update([
                    'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ]);
            }
        }
        // Shared version payload is cached for an hour (HandleInertiaRequests).
        \Illuminate\Support\Facades\Cache::forget('app.version');
    }

    public function up(): void
    {
        $this->apply($this->rewrites());
    }

    public function down(): void
    {
        $this->apply(array_map('array_flip', $this->rewrites()));
    }
};
