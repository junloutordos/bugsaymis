<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Night mode for staff pages and editing a pending leave application.
 *
 * xx = 242 (prior, from 2.242.433) + 2 new features = 244.
 * yyy = 433 (prior) + 2 features + 2 fixes + 1 improvement = 438.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.244.438')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.244.438',
            'date' => '2026-12-13',
            'remarks' => 'Night mode, and editing a pending leave application.',
            'changes' => json_encode([
                'features' => [
                    'Night mode (Beta): choose Light, Dark or System from the theme button at the top of the page. Light stays the default, and printed pages stay light',
                    'Leave: you can now edit a pending application before HR certifies it, and sign it again',
                ],
                'fixes' => [
                    'Students who could not sign in with Google because an outdated email was linked to their record can now sign in with the email on record',
                    'Saving no longer shows a second spinner on top of the loading card',
                ],
                'improvements' => [
                    'Approvers must reopen a leave application that was edited before approving it, so they only sign what they have seen',
                ],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Night mode is here (Beta)',
                    'body' => 'Choose Light, Dark or System from the button beside Help. Your choice is saved to your account. (Sample data shown.)',
                    'image' => 'whats-new/2.244.438/night-mode-switch.webp',
                    'alt' => 'Dashboard in dark colours with the theme menu open showing Light, Dark and System',
                    'route' => 'dashboard',
                    'anchor' => 'theme-menu',
                    'cta' => 'Show me the switch',
                ],
                [
                    'type' => 'image',
                    'title' => 'Easier on the eyes, on your daily screens',
                    'body' => 'Tables, forms, charts and calendars follow the theme. Printouts stay light. Tell us if a screen looks off. (Sample data shown.)',
                    'image' => 'whats-new/2.244.438/night-mode-dtr.webp',
                    'alt' => 'Daily Time Records table in dark colours',
                ],
                [
                    'type' => 'image',
                    'title' => 'Edit a leave while it is still pending',
                    'body' => 'Open your application and press Edit, any time before HR certifies it. No need to cancel and file again. (Sample data shown.)',
                    'image' => 'whats-new/2.244.438/leave-edit.webp',
                    'alt' => 'A pending leave application with an Edit button below its approval history',
                    'route' => 'hr.leave.index',
                    'cta' => 'Open my leave applications',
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
        DB::table('app_versions')->where('version', '2.244.438')->delete();
        DB::table('app_versions')->where('version', '2.242.433')->update(['is_current' => true]);
    }
};
