<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Student e-signatures (Student Portal and AtlasGo), ALP officers signing their forms, RMU letters to parents,
 * plus a few fixes.
 *
 * xx = 195 (prior, from 2.195.323) + 3 new features = 198.
 * yyy = 323 (prior) + 3 features + 3 fixes + 1 improvement = 330.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.198.330')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.198.330',
            'date' => '2026-11-20',
            'remarks' => 'Students can now sign with their own digital signature, and ALP members and officers sign their ALP forms online. The RMU can also send official letters to parents and guardians through a secure link.',
            'changes' => json_encode([
                'features' => [
                    'Student digital signature: students can set up a signature (draw it or upload a PNG) and a 6-digit signing PIN in the Student Portal, confirmed with a code sent to their school email, and they can lock it at any time. It also works in the AtlasGo app',
                    'ALP e-signatures: each enlisted ALP member now signs their own row of the Official Class List (PSHS-00-F-DSA-29), and the ALP President and Treasurer sign the forms where their name appears (DSA-24, 25, 26, 30 and 34). Signatures print on the forms with a QR code that verifies them, and coordinators can see who has signed and send reminders',
                    'RMU letters to parents: the RMU can send an official letter to a parent or guardian. They receive a notice by email with a secure link and open the letter after confirming the student\'s date of birth. Delivery and opening are tracked',
                ],
                'fixes' => [
                    'Residence Hall application: the printed form now shows the student\'s ID number, sex, birthday and age',
                    'Activities: attachments such as the Banner and Special Order can be chosen again on the activity form',
                    'ALP forms: the head officer\'s title now follows the program (for example "Prime Minister" for the Debate Circle) and is recognised as the head officer',
                ],
                'improvements' => [
                    'Client Satisfaction feedback: a low rating now asks for confirmation before submitting, and administrators can delete a feedback response',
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
        DB::table('app_versions')->where('version', '2.198.330')->delete();
        DB::table('app_versions')->where('version', '2.195.323')->update(['is_current' => true]);
    }
};
