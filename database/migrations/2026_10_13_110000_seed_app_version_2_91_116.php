<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Adviser Admission Slips / uniform digital-signature display release.
 *
 * xx = 90 (prior, from 2.90.114) + 1 new feature = 91.
 * yyy = 114 (prior) + 0 fixes + 2 improvements = 116.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.91.116')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.91.116',
            'date' => '2026-10-13',
            'remarks' => 'Homeroom advisers can now see every Class Admission Slip issued for their advisory, and digital signatures now look and read the same on every document, with the signer, the date and time and one verification QR in a consistent place',
            'changes' => json_encode([
                'features' => [
                    'Admission Slips under Homeroom Advisory: advisers can now see every Class Admission Slip issued for their own advisory section, with the student, date, type, Excused or Unexcused status, subjects and the Registrar who issued it, print the slip, and open the supporting medical certificate or parent letter. Requests that students sent from AtlasGo and that are still waiting for the Registrar are listed above, so you know a slip is coming before it is issued',
                ],
                'fixes' => [],
                'improvements' => [
                    'Digital signatures now share one premium layout across documents: the signature image beside "Digitally signed by", the signer\'s name and the date and time, in Philippine time and the same format everywhere. Applied to issuances, certificates of appearance, HR documents, IT job requests, anecdotal reports, weekly assessment trackers, class record sign-offs, ALP forms and certificates, request tickets, gate passes, leave forms, and class and laboratory schedule sheets',
                    'Every digitally signed document now carries the same "Digitally Signed Document" verification footer with a QR code, and scanning it opens a page that lists every signature on that document with its signer, stage, date and time and validity, instead of only the one signature that was scanned',
                ],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.91.116')->delete();
        DB::table('app_versions')->where('version', '2.90.114')->update(['is_current' => true]);
    }
};
