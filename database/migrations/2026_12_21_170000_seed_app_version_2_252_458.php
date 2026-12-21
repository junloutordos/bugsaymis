<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * IPCR guidance and function requests: a progress bar on every IPCR page, add/remove-function requests decided by the
 * rater, one Committee Assignments row in the Rating Summary, Title Case committee names, and a PMT-return fix.
 *
 * xx = 250 (prior, from 2.250.452) + 2 new features = 252.
 * yyy = 452 (prior) + 2 features + 2 fixes + 2 improvements = 458.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.252.458')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.252.458',
            'date' => '2026-12-21',
            'remarks' => 'IPCR: see where your IPCR is and what to do next on every page, and ask your rater to add or remove a function.',
            'changes' => json_encode([
                'features' => [
                    'IPCR progress guide: every IPCR page now shows a six-step progress bar with where the IPCR is, whose turn it is and what to do next, plus a short "How this page works" guide for your role (employee, division chief, HR, PMT and admin).',
                    'Request a function for your IPCR: if a Core or Support function is missing, or one that is not yours is on your IPCR, ask your rater to add or remove it. Pick the Work Distribution Plan, give a reason, and follow the request until it is approved or declined. Raters decide in the Approvals inbox or on the IPCR page and see the effect on your weights first.',
                ],
                'fixes' => [
                    'An IPCR that the PMT returned for revision could not be moved on by anyone. The Division Chief is now notified when it is returned and can reopen it for revision.',
                    'The office or committee involved list in the Add Work Distribution Plan form is no longer cut off by the form.',
                ],
                'improvements' => [
                    'The Rating Summary, on screen and in print, now shows all committee assignments as one "Committee Assignments (N)" row for each band, weighted by each committee. The final rating is unchanged.',
                    'Committee names are now written in Title Case, with acronyms such as CODI and SALN kept in capitals, in lists, IPCRs and reports.',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Always know where your IPCR is',
                    'body' => 'A progress bar on every IPCR page shows the six steps, which one you are on, whose turn it is and what to do next. Open "How this page works" for a short guide for your role. (Sample data shown.)',
                    'image' => 'whats-new/2.252.458/ipcr-journey.webp',
                    'alt' => 'The IPCR progress bar at step three of six, Do the work, with a Your turn message, a Submit for Rating button and the How this page works guide open',
                    'route' => 'employee-ipcr-v2.index',
                ],
                [
                    'type' => 'image',
                    'title' => 'Missing a function? Ask your rater',
                    'body' => 'Request a Core or Support function, choose the Work Distribution Plan that brings its success indicator, and say why. You can follow the request and withdraw it while it is waiting. (Sample data shown.)',
                    'image' => 'whats-new/2.252.458/request-function.webp',
                    'alt' => 'The Request a function form with the Support type chosen, a function name, a chosen Work Distribution Plan, a reason and a note on what happens next',
                    'route' => 'employee-ipcr-v2.index',
                ],
                [
                    'type' => 'image',
                    'title' => 'Raters see the effect before they approve',
                    'body' => 'The approval shows the success indicator the function brings and how every weight changes. The rater can change the plan first, or decline with a reason. Find waiting requests in the Approvals inbox and on the IPCR page. (Sample data shown.)',
                    'image' => 'whats-new/2.252.458/approve-request.webp',
                    'alt' => 'The Approve this function window with the success indicator, a Change plan link and a table of each function weight before and after, with the new function marked',
                    'route' => 'approvals.inbox',
                    'permission' => 'ipcr.v2.approve',
                ],
                [
                    'type' => 'image',
                    'title' => 'Committee assignments in one row',
                    'body' => 'The Rating Summary now lists all of a person’s committee assignments as one weighted row, so the summary stays short and the final rating does not change. (Sample data shown.)',
                    'image' => 'whats-new/2.252.458/rating-summary.webp',
                    'alt' => 'The Rating Summary table with strategic, core and support functions and a single Committee Assignments (4) row under support, with the total and adjectival rating',
                    'route' => 'employee-ipcr-v2.index',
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
        DB::table('app_versions')->where('version', '2.252.458')->delete();
        DB::table('app_versions')->where('version', '2.250.452')->update(['is_current' => true]);
    }
};
