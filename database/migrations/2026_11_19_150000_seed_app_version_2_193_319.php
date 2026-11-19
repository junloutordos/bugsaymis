<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Employees can now review their monthly Hazard Pay computation before it is finalized, the Digital Signature page
 * protects PIN and signature changes, and Teacher Evaluation results are signed by the CID Chief and sent to unit heads.
 *
 * xx = 189 (prior, from 2.189.312) + 4 new features = 193.
 * yyy = 312 (prior) + 4 features + 1 fix + 2 improvements = 319.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.193.319')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.193.319',
            'date' => '2026-11-19',
            'remarks' => 'Plantilla employees will now see their monthly Hazard Pay computation, in Atlas and by email, and can confirm it or raise a concern before it goes to the committee. Your signing PIN and signature image are better protected, and Teacher Evaluation results are now signed by the CID Chief and delivered to unit heads.',
            'changes' => json_encode([
                'features' => [
                    'Hazard Pay for employees: when HR publishes the month, you get your exposure days, rate and a day-by-day calendar under My Hazard Pay, with an email and a notification. Confirm it, or raise a concern on specific days with an optional photo or PDF, and HR replies in the same place. If HR sends a revised statement you will be asked to review it again. Statements that are not answered by the deadline are marked as no response',
                    'Hazard Pay feedback for HR: a Feedback tab shows who has confirmed, who raised a concern and who has not responded, with a conversation for each employee, reminders, deadline changes, revised statements and a delivery status for each email. The committee sees a summary of the feedback when the period is submitted',
                    'Digital Signature: changing your signing PIN or signature image now asks you to prove it is you (your two-step code or an emailed code, plus your current PIN), emails you when something changes, can lock signing if something looks wrong, and an administrator can reset it for you',
                    'Teacher Evaluation release: the CID Chief now releases results with their signing PIN, the signature is printed on the packet, sheet, unit and filing PDFs, and unit heads are notified in Atlas and by email with their unit\'s results, with a delivery list and resend for CID',
                ],
                'fixes' => [
                    'Residence Hall: room numbers are now unique within a hall even with extra spaces or leading zeros, and the Add Room form explains the problem in plain words',
                ],
                'improvements' => [
                    'Clicking your name in the top bar now opens your profile panel directly, with the Atlas blue header, and the profile entry reads My Profile',
                    'Teacher Evaluation Unit Results and My Evaluations have a cleaner layout that works on phones',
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
        DB::table('app_versions')->where('version', '2.193.319')->delete();
        DB::table('app_versions')->where('version', '2.189.312')->update(['is_current' => true]);
    }
};
