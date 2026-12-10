<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Delegation of Authority under a Special Order, leave filing rules, LeAP attendance, ALP sessions in the
 * Work Substitution Plan, and a way to check a PDF against the copies Atlas issued.
 *
 * xx = 228 (prior, from 2.228.399) + 5 new features = 233.
 * yyy = 399 (prior) + 5 features + 4 fixes + 2 improvements = 410.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.233.410')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.233.410',
            'date' => '2026-12-10',
            'remarks' => 'Delegation of Authority under a Special Order, leave filing rules, LeAP attendance, ALP sessions in the Work Substitution Plan, and Check a PDF file.',
            'changes' => json_encode([
                'features' => [
                    'Delegation of Authority: an approver who will be away can ask a colleague to approve in their place. The colleague accepts, an Administrator approves it with the Special Order, and it ends on a set date. The colleague signs as themselves, and every approval made on the approver\'s behalf is recorded against the Special Order',
                    'Leave filing rules: a reason is now required for every leave. HR sets, per leave type, how many days ahead it must be filed and how far back it may be filed. Short-notice or late filings carry an emergency tick and are flagged for approvers. Leave dates can be picked as a From/To range, and Maternity and Paternity Leave count calendar days',
                    'LeAP Attendance: the LeAP adviser can record LeAP Advising absences for their section, and they reach the Class Admission Slip queue like other homeroom absences',
                    'ALP sessions can be put in the Work Substitution Plan. An ALP is offered to its adviser on Wednesdays or on a date with a logged session, a substitute who advises an ALP at that time is warned, and the ALP Coordinator is notified of an approved plan',
                    'Check a PDF file: on the QR verification page of any signed document, choose the PDF you received and Atlas tells you whether it is an official copy it issued, an official copy of another document, or not an official copy',
                ],
                'fixes' => [
                    'The multi-factor code box now appears above the "Approving..." loader and every other pop-up, so approving no longer hangs when a code is asked for',
                    'The Service Record page no longer fails for staff whose office is stored in the older format, and WatchTower no longer shows old server errors as current',
                    'My DTR Advance Entry now saves the times you type, and the phone card has its time inputs',
                    'Email digests set to Everyone now actually reach staff by default',
                ],
                'improvements' => [
                    'A saved signature image is now required to file or approve. The signing screen tells you to add one in Profile, Digital Signature, instead of failing afterwards',
                    'The Campus Director can decide cancellations of leave and gate passes that went through his stage, from the Approvals Inbox or the leave page',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Delegation of Authority',
                    'body' => 'Going away? Ask a colleague to approve in your place. Backed by a Special Order, approved by an Administrator, and it ends on a date you set.',
                    'image' => 'whats-new/2.233.410/delegation-of-authority.webp',
                    'alt' => 'Delegation of Authority page listing requests and their progress',
                    'route' => 'delegation.index',
                    'cta' => 'Open Delegation of Authority',
                ],
                [
                    'type' => 'image',
                    'title' => 'Approving for someone else',
                    'body' => 'Items you cover show a "for NAME · SO number" tag in the Approvals Inbox. You sign as yourself, and each approval is recorded against the Special Order.',
                    'image' => 'whats-new/2.233.410/acting-for-inbox.webp',
                    'alt' => 'Approvals Inbox rows tagged with the approver being covered and the Special Order number',
                    'route' => 'approvals.inbox',
                    'cta' => 'Open Approvals Inbox',
                ],
                [
                    'type' => 'image',
                    'title' => 'Check a PDF file',
                    'body' => 'Scan the QR on a signed document, then choose the PDF you received. Atlas tells you if it is an official copy or has been changed.',
                    'image' => 'whats-new/2.233.410/check-a-pdf.webp',
                    'alt' => 'Verification page with the Check a PDF file box',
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
        DB::table('app_versions')->where('version', '2.233.410')->delete();
        DB::table('app_versions')->where('version', '2.228.399')->update(['is_current' => true]);
    }
};
