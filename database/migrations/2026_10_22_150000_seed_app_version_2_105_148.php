<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Subject Attendance Monitor / Discipline cancel-reopen-remarks / student list sort release.
 *
 * xx = 102 (prior, from 2.102.143) + 3 new features = 105.
 * yyy = 143 (prior) + 2 fixes + 3 features = 148.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.105.148')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.105.148',
            'date' => '2026-10-22',
            'remarks' => 'Homeroom advisers can now see which subject teachers have not logged attendance and send daily reminders, Student Discipline cases can be cancelled, resolved and reopened with remarks, and student lists can be sorted A–Z or boys first',
            'changes' => json_encode([
                'features' => [
                    'Homeroom Advisory: a new Subject Attendance Monitor shows which subject teachers have not logged Class Record attendance, sends them a reminder every school day at 5:00 PM by app, push and email, lets advisers excuse meetings with a reason, and generates a compliance report as PDF or Excel',
                    'Student Discipline: a case can now be cancelled with a reason, resolved or dismissed, and reopened, and officers can add remarks to a case at any stage, either internal or visible to the filer',
                    'Student lists: each user can choose to sort student lists A–Z or boys first, then girls',
                ],
                'fixes' => [
                    'Student Discipline: a case, its printout and its attachments can now be opened only by the person who filed it and by discipline officers',
                    'SCM documents: the Summary Grading Sheet lists students alphabetically instead of splitting them by sex',
                ],
                'improvements' => [],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.105.148')->delete();
        DB::table('app_versions')->where('version', '2.102.143')->update(['is_current' => true]);
    }
};
