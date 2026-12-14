<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registrar Request Center and the walk-in queue on the client's phone.
 *
 * xx = 244 (prior, from 2.244.438) + 2 new features = 246.
 * yyy = 438 (prior) + 2 features + 1 fix + 3 improvements = 444.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.246.444')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.246.444',
            'date' => '2026-12-14',
            'remarks' => 'Registrar Request Center, and a walk-in queue number on your phone.',
            'changes' => json_encode([
                'features' => [
                    'Registrar Request Center: school record requests with a request number, step-by-step tracking, order of payment, satisfaction survey and ARTA dashboard. The public online form opens when the office switches it on',
                    'Walk-in queue on your phone: scan the code at the Registrar or Cashier, get your number without signing in, and your phone turns green with your window when it is your turn',
                ],
                'fixes' => [
                    'Refreshing a page right after an update no longer shows a server error',
                ],
                'improvements' => [
                    'Wellness and emergency leave: tick the reason instead of typing it',
                    'Night mode now uses graphite gray instead of navy',
                    'Help guides and on-page tours for the Request Center',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Your queue number, on your phone',
                    'body' => 'Scan the code at the Registrar or Cashier. No account needed. Your phone turns green and names your window when it is your turn. (Sample data shown.)',
                    'image' => 'whats-new/2.246.444/queue-phone.webp',
                    'alt' => 'Three phone screens: choosing a line, waiting with number R-014, and a green your turn screen naming Window 1',
                ],
                [
                    'type' => 'image',
                    'title' => 'Follow a school record request',
                    'body' => 'Each request gets a number and shows where it is, from payment to release. The online form opens when the office switches it on. (Sample data shown.)',
                    'image' => 'whats-new/2.246.444/request-tracking.webp',
                    'alt' => 'Tracking page for a transcript request showing its number, expected date and progress steps',
                ],
                [
                    'type' => 'image',
                    'title' => 'Serve the line from the counter',
                    'body' => 'Call the next number, send a client to the Cashier with the same number, and confirm priority requests. (Sample data shown.)',
                    'image' => 'whats-new/2.246.444/queue-counter.webp',
                    'alt' => 'Counter screen with the number being served, waiting list and figures for the day',
                    'permission' => 'request-center.process',
                    'route' => 'request-center.counter.index',
                    'cta' => 'Open the counter',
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
        DB::table('app_versions')->where('version', '2.246.444')->delete();
        DB::table('app_versions')->where('version', '2.244.438')->update(['is_current' => true]);
    }
};
