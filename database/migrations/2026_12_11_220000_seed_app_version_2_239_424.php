<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gate pass returns and DTR hold, leave emergency declaration, ALP club awards and the Morning briefing.
 *
 * xx = 236 (prior, from 2.236.417) + 3 new features = 239.
 * yyy = 417 (prior) + 3 features + 1 fix + 3 improvements = 424.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.239.424')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.239.424',
            'date' => '2026-12-11',
            'remarks' => 'Gate pass returns, emergency leave declaration, ALP club awards and the Morning briefing.',
            'changes' => json_encode([
                'features' => [
                    'Gate pass returns: HR can list unreturned gate passes, send reminders and record the actual times. Once HR switches the hold on, a DTR covering an unreturned pass cannot be printed until the slip is returned',
                    'Emergency leave: a "This is an emergency" box for late or same-day filings, on the leave types HR allows. Approvers see the application marked as an emergency',
                    'ALP club Awards: record each club\'s awards on a new Awards tab and print the report',
                ],
                'fixes' => [
                    'Gate pass time on the DTR, for passes dated from November 25, 2026: approved passes are counted again, time outside on a Personal pass counts as undertime, and Official Business and Official Time are no longer taken off hours worked',
                ],
                'improvements' => [
                    'Gate passes: HR can record the actual time out alone. If the time in is left blank, the applied time in counts as the return time',
                    'Leave dates are picked on a single calendar, day by day or as a date range',
                    'The daily email is now the Morning briefing, with clearer summaries, and Monday\'s covers the weekend. ALP package signing has clearer wording, and Return is offered only when it is your turn',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Return your gate pass to HR',
                    'body' => 'Once HR switches the hold on, a DTR covering an unreturned gate pass cannot be printed until the slip is back. (Sample data shown.)',
                    'image' => 'whats-new/2.239.424/gate-pass-dtr.webp',
                    'alt' => 'Message saying the DTR cannot be printed yet, listing two sample gate passes',
                ],
                [
                    'type' => 'image',
                    'title' => 'Gate Pass Returns for HR',
                    'body' => 'See who has not returned a pass, remind them, record times and export the list. (Sample data shown.)',
                    'image' => 'whats-new/2.239.424/gate-pass-returns.webp',
                    'alt' => 'Gate Pass Returns page with totals and a list of sample employees',
                    'permission' => 'hr.gatepass.returns.manage',
                    'route' => 'gatepass.returns.index',
                    'cta' => 'Open Gate Pass Returns',
                ],
                [
                    'type' => 'image',
                    'title' => 'One calendar for leave dates',
                    'body' => 'Pick single days or a date range. For late or same-day filings, tick "This is an emergency" where the leave type allows it.',
                    'image' => 'whats-new/2.239.424/leave-calendar.webp',
                    'alt' => 'Leave date calendar with three days selected and holidays marked',
                ],
                [
                    'type' => 'image',
                    'title' => 'ALP club Awards',
                    'body' => 'Each club now has an Awards tab and a printable report. (Sample data shown.)',
                    'image' => 'whats-new/2.239.424/alp-awards.webp',
                    'alt' => 'Awards list for a sample robotics club',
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
        DB::table('app_versions')->where('version', '2.239.424')->delete();
        DB::table('app_versions')->where('version', '2.236.417')->update(['is_current' => true]);
    }
};
