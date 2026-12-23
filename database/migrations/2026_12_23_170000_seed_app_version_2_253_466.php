<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * My IPCR redesign, page-shaped loading placeholders, and tighter approval and access rules.
 *
 * xx = 252 (prior, from 2.252.458) + 1 new feature = 253.
 * yyy = 458 (prior) + 1 feature + 4 fixes + 3 improvements = 466.
 *
 * Row raters are left out: they are switched off until HR has checked the rating chain.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.253.466')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.253.466',
            'date' => '2026-12-23',
            'remarks' => 'My IPCR now shows where your IPCR stands and what to do next, and pages show their layout while they load.',
            'changes' => json_encode([
                'features' => [
                    'My IPCR, redesigned: a card for the current rating period shows the six steps, what to do next, how many targets and accomplishments are written, the dates and your reviewer. Your history shows each final rating with its adjective and when it last changed.',
                ],
                'fixes' => [
                    'An IPCR is now rated against the OPCR of its own rating period, even if it is signed after a new period has started.',
                    'Leave approval now follows the roles: only HR certifies an application, and only the Campus Director gives the final approval.',
                    'Access checks are tighter on leave, class records, SALN review, library history, job requests and other records. You may no longer see a button that was never meant for your role.',
                    'Document Tracking: offices show their email address again on the document page and can be picked in the review form.',
                ],
                'improvements' => [
                    'Pages now show the shape of their content while loading, in the MIS and the Student Portal.',
                    'List pages keep the search box, and your cursor, while results reload.',
                    'IPCR signing: only the Campus Director signs as Director, nobody approves their own IPCR, and the Campus Director is notified when the PMT approves one.',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'My IPCR tells you what to do next',
                    'body' => 'The current rating period sits on top: the step you are on, whose turn it is, your progress, the dates and your reviewer. Your past IPCRs are listed below. (Sample data shown.)',
                    'image' => 'whats-new/2.253.466/my-ipcr.webp',
                    'alt' => 'The My IPCR page with a card for the second semester at step three of six, Do the work, progress bars for targets and accomplishments, a Continue button and the history table',
                    'route' => 'employee-ipcr-v2.index',
                ],
                [
                    'type' => 'image',
                    'title' => 'Pages take shape while they load',
                    'body' => 'Instead of a blank screen, you now see the outline of the page that is coming, with its title.',
                    'image' => 'whats-new/2.253.466/page-loading.webp',
                    'alt' => 'A list page loading, showing its title with grey outlines where the search box, buttons and table rows will appear',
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
        DB::table('app_versions')->where('version', '2.253.466')->delete();
        DB::table('app_versions')->where('version', '2.252.458')->update(['is_current' => true]);
    }
};
