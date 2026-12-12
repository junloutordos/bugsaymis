<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALP Activity Proposal and Activity Report forms, adviser-evaluation monitoring, and a reorganised ALP.
 *
 * xx = 239 (prior, from 2.239.424) + 3 new features = 242.
 * yyy = 424 (prior) + 3 features + 3 fixes + 3 improvements = 433.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.242.433')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.242.433',
            'date' => '2026-12-12',
            'remarks' => 'ALP Activity Proposal and Report forms, adviser-evaluation monitoring and a tidier ALP.',
            'changes' => json_encode([
                'features' => [
                    'ALP Activity Proposal (PSHS-00-F-DSA-01): write and sign it for each activity, with the budget and participants totalled for you. Funds are certified by the Accountant, Budget Officer and FAD Chief only when funds are requested',
                    'ALP Activity Report (PSHS-00-F-DSA-06): file the report after an activity, with snapshots, and sign it. For activities created from December 13, 2026, an activity needs an approved proposal before it can be completed',
                    'Adviser evaluation monitoring: the ALP Dashboard shows the response rate and the clubs under 50%, and the coordinator can remind students who have not answered',
                ],
                'fixes' => [
                    'Dropdown menus in page headers are no longer cut off by the header card',
                    'Tab rows scroll the selected tab into view on narrow screens',
                    'AtlasGo: saving student notification settings with an invalid value now shows a clear message instead of failing',
                ],
                'improvements' => [
                    'Alternative Learning Program is now a sidebar group: ALP Dashboard, Members, Calendar, Notices, Reports, Adviser Evaluation and Downloadables. The new Reports page lists every ALP report in one place',
                    'A club\'s page is grouped into six tabs, with page pills inside each group, and a refresh keeps you on the page you were on',
                    'The ALP guide is refreshed, with spotlight tours for each ALP page, a separate Adviser Evaluation guide and a short guide for students answering the evaluation',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'The ALP, tidied into its own menu',
                    'body' => 'Dashboard, Members, Calendar, Notices, Reports, Adviser Evaluation and Downloadables now sit together in the sidebar. (Sample data shown.)',
                    'image' => 'whats-new/2.242.433/alp-sidebar.webp',
                    'alt' => 'ALP Dashboard with the expanded sidebar group listing seven pages',
                    'permission' => 'alp.view',
                    'route' => 'alp.index',
                    'anchor' => 'alp-sidebar',
                    'cta' => 'Show me the ALP menu',
                ],
                [
                    'type' => 'image',
                    'title' => 'Proposal before, report after',
                    'body' => 'Each activity now tracks its Activity Proposal and Activity Report, and shows whose signature is awaited. (Sample data shown.)',
                    'image' => 'whats-new/2.242.433/alp-activity-forms.webp',
                    'alt' => 'Activity cards with a four-step tracker and Proposal and Report buttons',
                    'permission' => 'alp.advise',
                    'route' => 'alp.index',
                    'cta' => 'Open the ALP',
                ],
                [
                    'type' => 'image',
                    'title' => 'See who has not evaluated their adviser',
                    'body' => 'The response rate, the clubs under 50% and a Remind button, right on the ALP Dashboard. (Sample data shown.)',
                    'image' => 'whats-new/2.242.433/alp-evaluation.webp',
                    'alt' => 'Adviser evaluation card showing a 40 percent response rate and two clubs under 50 percent',
                    'permission' => 'alp.coordinate',
                    'route' => 'alp.index',
                    'anchor' => 'alp-seaap-card',
                    'cta' => 'Show me the evaluation card',
                ],
                [
                    'type' => 'image',
                    'title' => 'Not sure where to look? Take the tour',
                    'body' => 'Press the "i" button on any ALP page and choose its tour. Each tour points to the parts of the page one at a time. (Sample data shown.)',
                    'image' => 'whats-new/2.242.433/alp-tour.webp',
                    'alt' => 'A spotlight tour highlighting the adviser evaluation card with an explanation',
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
        DB::table('app_versions')->where('version', '2.242.433')->delete();
        DB::table('app_versions')->where('version', '2.239.424')->update(['is_current' => true]);
    }
};
