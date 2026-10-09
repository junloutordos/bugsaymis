<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Weekly Assessment Tracker review chain release.
 *
 * xx = 87 (prior, from 2.87.105) + 2 new features = 89.
 * yyy = 105 (prior) + 0 fixes + 3 improvements = 108.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.89.108')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.89.108',
            'date' => '2026-10-09',
            'remarks' => 'The Weekly Assessment Tracker is now reviewed and e-signed by the Homeroom Coordinator, the ACIDAA and the CID Chief, and Homeroom Coordinators can open the ILA Monitoring Report before teachers submit',
            'changes' => json_encode([
                'features' => [
                    'Weekly Assessment Tracker review chain: for each section and week, the Homeroom Coordinator can comment to ask the teachers for changes, then marks the week reviewed with a signature PIN. Teachers can change dates and update their entries, even after the Wednesday 12 NN cutoff, from the moment the coordinator comments until the week is reviewed; once it is reviewed they can no longer modify it. The reviewed week then goes to the Assistant CID Chief for Academic Affairs and finally to the CID Chief, who each review and sign it from the Approvals inbox, or return it to the coordinator with a reason so teachers can revise again. Every step is e-signed, the printed WAT shows the signatures with a verification QR, and the coordinator\'s review is due Friday 12 NN before the week',
                    'Homeroom Coordinators can now open the ILA Monitoring Report of the class records in their sections, read-only, from the Weekly Assessment Tracker page, so they can review it before the teacher submits the quarter',
                ],
                'fixes' => [],
                'improvements' => [
                    'Coordinators, teachers and approvers get a bell notification and an email reminder for Weekly Assessment Trackers waiting on them: coordinators before and after the Friday 12 NN review deadline, teachers while revisions are requested, and the ACIDAA or CID Chief when a signature has been waiting a day or more',
                    'The Approvals inbox groups Weekly Assessment Trackers by week and lets the ACIDAA or CID Chief select several and sign them all with one PIN, each still getting its own signature; coordinators can likewise sign all their sections for a week at once',
                    'The Review All Sections page shows where every section\'s Weekly Assessment Tracker stands in the review chain, and a signed week shows as locked on the class record date pickers',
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
        DB::table('app_versions')->where('version', '2.89.108')->delete();
        DB::table('app_versions')->where('version', '2.87.105')->update(['is_current' => true]);
    }
};
