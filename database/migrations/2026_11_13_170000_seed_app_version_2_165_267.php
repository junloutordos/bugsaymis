<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DTR period submission with HR monitoring and locking, and the printed DTR routed through Document Tracking.
 *
 * xx = 163 (prior, from 2.163.262) + 2 new features = 165.
 * yyy = 262 (prior) + 3 fixes + 2 improvements = 267.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.165.267')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.165.267',
            'date' => '2026-11-13',
            'remarks' => 'Every employee now submits their DTR for each period, HR can see who has not and lock or unlock entries, and the signed printed DTR is routed for approval through Document Tracking',
            'changes' => json_encode([
                'features' => [
                    'DTR submission: every employee submits their penned DTR entries for each period (Plantilla by month, COS by their own cut-off, which may cross months). HR has a new DTR Submissions page to see who has not submitted, send reminders, approve or return a submission, and lock or unlock one employee or a whole group. Unsubmitted periods lock automatically after 7 working days. Division Chiefs and Academic Unit Heads can see their people\'s status and are alerted when a submission is overdue',
                    'Printed DTR: after submitting, the employee uploads the signed printed DTR, which is routed in Document Tracking (Academic Unit Head, Division Chief or OCD, then HR for teaching staff; Division Chief or OCD, then HR for non-teaching staff). HR records when the printed copy and its attachments were received, and the DTR Submissions page shows where each printed DTR is and flags ones that are waiting too long',
                ],
                'fixes' => [
                    'The IT Job Request PDF now shows the requester\'s signature only after they have confirmed and rated the completed request',
                    'Hazard report: a placeholder badge number of 0 is now treated as no badge when listing the roster',
                    'Student portal: a student record with no email on file can no longer be claimed by an unrelated school account',
                ],
                'improvements' => [
                    'Admission slips: "Not approved" is now "Returned", and the reviewer must give remarks when returning a request',
                    'IT Job Requests: choosing Software Development or Software Modification now points you to a Software Request, with your title and description carried over, instead of filing an IT Job Request',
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
        DB::table('app_versions')->where('version', '2.165.267')->delete();
        DB::table('app_versions')->where('version', '2.163.262')->update(['is_current' => true]);
    }
};
