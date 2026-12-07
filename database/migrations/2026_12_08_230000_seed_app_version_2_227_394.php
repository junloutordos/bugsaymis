<?php

use App\Models\SystemSetting;
use Database\Seeders\DigestSeeder;
use Database\Seeders\NewsletterPermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Atlas Digests (email summaries, Newsletter Studio) and the WatchTower command center.
 *
 * xx = 225 (prior, from 2.225.392) + 2 new features = 227.
 * yyy = 392 (prior) + 2 features + 0 fixes + 0 improvements = 394.
 *
 * Also seeds the five digest types (owner-only rollout: nobody receives a digest until DIGEST_OWNER_EMAIL
 * is set or a type is switched to "Everyone") and turns the WatchTower command center on. Both are
 * idempotent. Runs as a pre-deploy migration (blue-green safety); guarded so a re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Production data seeding only: the test suite builds its own digest types and flag state.
        if (! app()->runningUnitTests()) {
            (new NewsletterPermissionSeeder)->run();
            (new DigestSeeder)->run();
            SystemSetting::updateOrCreate(['key' => 'watchtower.command_center'], ['value' => true, 'group' => 'atlas']);
        }

        if (DB::table('app_versions')->where('version', '2.227.394')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.227.394',
            'date' => '2026-12-08',
            'remarks' => 'Atlas Digests: summary emails you can choose, with a Newsletter Studio for administrators, and a new WatchTower command center with AWS cost and usage analytics.',
            'changes' => json_encode([
                'features' => [
                    'Atlas Digests: short summary emails of what needs your attention (approvals, announcements, calendar, your requests), daily to annual. Choose which ones you get under Notification Preferences, and unsubscribe from any email in one click',
                    'Newsletter Studio: administrators can set each digest\'s sections, audience and rollout, preview it as any employee, send themselves a test, pause everything, and review what was delivered',
                    'WatchTower command center: one place for system health, AWS cost by service and by module, who uses which modules and when peak times are, with a "needs attention" feed (administrators)',
                ],
                'fixes' => [],
                'improvements' => [],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Choose your email digests',
                    'body' => 'Weekly, monthly, quarterly and annual summaries of what needs you. Turn each on or off in Notification Preferences, or unsubscribe from the email itself.',
                    'image' => 'whats-new/2.227.394/digest-preferences.webp',
                    'alt' => 'Email digests switches in Notification Preferences',
                    'route' => 'profile.notifications',
                    'cta' => 'Open Notification Preferences',
                ],
                [
                    'type' => 'image',
                    'title' => 'Newsletter Studio',
                    'body' => 'Set each digest\'s sections and audience, preview it as any employee, send yourself a test, and pause all digests with one switch.',
                    'image' => 'whats-new/2.227.394/newsletter-studio.webp',
                    'alt' => 'Newsletter Studio with the Daily briefing and Weekly roundup settings',
                    'permission' => 'newsletter.manage',
                    'route' => 'newsletter.index',
                    'cta' => 'Open Newsletter Studio',
                ],
                [
                    'type' => 'image',
                    'title' => 'WatchTower command center',
                    'body' => 'System health, what needs attention, and this month\'s AWS spend at a glance.',
                    'image' => 'whats-new/2.227.394/watchtower-command.webp',
                    'alt' => 'WatchTower Command tab with health tiles, needs-attention feed and AWS spend',
                    'permission' => 'atlas.watchtower.view',
                    'route' => 'atlas.watchtower.index',
                    'cta' => 'Open WatchTower',
                ],
                [
                    'type' => 'image',
                    'title' => 'See where the AWS bill goes',
                    'body' => 'Daily cost by service, month-end forecast, biggest movers, and an estimate of what each Atlas module costs.',
                    'image' => 'whats-new/2.227.394/watchtower-cost.webp',
                    'alt' => 'WatchTower Cost tab with daily stacked cost and cost by service',
                    'permission' => 'atlas.watchtower.cost',
                    'route' => 'atlas.watchtower.index',
                    'cta' => 'Open WatchTower',
                ],
                [
                    'type' => 'image',
                    'title' => 'Who uses Atlas, and when',
                    'body' => 'A weekday-by-hour heatmap shows peak times. See the busiest modules, usage by role, and the most active users.',
                    'image' => 'whats-new/2.227.394/watchtower-usage.webp',
                    'alt' => 'WatchTower Usage tab with the peak-time heatmap',
                    'permission' => 'atlas.watchtower.usage',
                    'route' => 'atlas.watchtower.index',
                    'cta' => 'Open WatchTower',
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
        DB::table('app_versions')->where('version', '2.227.394')->delete();
        DB::table('app_versions')->where('version', '2.225.392')->update(['is_current' => true]);
        SystemSetting::where('key', 'watchtower.command_center')->delete();
    }
};
