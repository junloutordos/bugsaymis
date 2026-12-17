<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Leave recall for exigency of service, the Leave Monitor, and decline reasons you can read.
 *
 * xx = 246 (prior, from 2.246.444) + 2 new features = 248.
 * yyy = 444 (prior) + 2 features + 1 fix + 1 improvement = 448.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.248.448')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.248.448',
            'date' => '2026-12-17',
            'remarks' => 'Leave Monitor, recall of approved leave for exigency of service, and a decline always comes with a reason.',
            'changes' => json_encode([
                'features' => [
                    'Leave Monitor for the Campus Director and Division Chiefs: who is on leave today, who is coming up in the next 30 days, and recalls waiting for a decision. Division Chiefs see their own division; the Campus Director sees the whole campus',
                    'Recall of approved leave for exigency of service: the Division Chief recommends it with the exigency and the exact dates, the Campus Director approves, and a recall memorandum is issued. The days recalled go back to the employee\'s leave credits. Only Vacation and Force Leave can be recalled; HR can change this in Filing Rules',
                ],
                'fixes' => [
                    'When a leave was declined from the Approvals Inbox, the reason typed by the approver was lost. It is now saved and shown to the employee',
                ],
                'improvements' => [
                    'A declined leave now shows who declined it and why, at the top of the leave and in your list, and you get a notification at every stage. Approvers must give a reason when declining',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'See who is out, and who is coming up',
                    'body' => 'The Leave Monitor shows approved leave for the next 30 days, by division. Division Chiefs see their own division; the Campus Director sees the whole campus. (Sample data shown.)',
                    'image' => 'whats-new/2.248.448/leave-monitor.webp',
                    'alt' => 'Leave Monitor with four figures and a 30-day timeline of employees on leave, one marked with a pending recall and one with recalled days hatched in red',
                    'permission' => 'hr.leave.approve',
                ],
                [
                    'type' => 'image',
                    'title' => 'Recall leave for exigency of service',
                    'body' => 'The Division Chief recommends a recall with the exigency and the exact dates. The Campus Director approves or declines, and a recall memorandum is issued. (Sample data shown.)',
                    'image' => 'whats-new/2.248.448/recall-order.webp',
                    'alt' => 'Recalls tab showing a recommended recall with its exigency of service, and Decline and Approve recall buttons',
                    'permission' => 'hr.leave.approve',
                ],
                [
                    'type' => 'image',
                    'title' => 'Know why your leave was declined',
                    'body' => 'A declined leave now shows who declined it and the reason, right at the top. You also get a notification, whichever stage it was declined at. (Sample data shown.)',
                    'image' => 'whats-new/2.248.448/decline-reason.webp',
                    'alt' => 'A rejected leave application with a red panel reading declined by Division Chief and the reason given',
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
        DB::table('app_versions')->where('version', '2.248.448')->delete();
        DB::table('app_versions')->where('version', '2.246.444')->update(['is_current' => true]);
    }
};
