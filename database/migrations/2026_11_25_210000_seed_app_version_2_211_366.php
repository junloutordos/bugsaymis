<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gate Pass follows QMS 4.10 (Unit Head recommends, Division Chief approves, HR checks) on the new form PSHS-00-F-HRU-16 Rev2,
 * and ALP coordinators get a Notices board for memos and class suspensions.
 *
 * xx = 208 (prior, from 2.208.358) + 3 new features = 211.
 * yyy = 358 (prior) + 3 features + 4 fixes + 1 improvement = 366.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.211.366')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.211.366',
            'date' => '2026-11-25',
            'remarks' => 'Gate Passes now follow the updated QMS process: your Unit Head recommends, then your Division Chief approves. Gate Passes print as a PDF on the new form, and ALP coordinators can post memos and class suspensions for their clubs.',
            'changes' => json_encode([
                'features' => [
                    'Gate Pass: new approval process (QMS 4.10) — your Unit Head checks and signs first, then your Division Chief approves. If you have no Unit Head, your Division Chief approves directly; a Division Chief\'s own request goes to the Campus Director. HR then checks and files the actual time out and in',
                    'Gate Pass: print or download your gate pass as a PDF on the new form PSHS-00-F-HRU-16 Rev2, with the Employee, Unit Head and approver signatures and a QR code. Gate passes filed before this update keep the form they were filed on',
                    'Alternative Learning Program: coordinators can post memos, class suspensions, schedule changes and advisories to their clubs. Members read them in My ALP (with an email and a push notification), the attendance record flags the dates a memo covers, and a Notices register is available for the audit',
                ],
                'fixes' => [
                    'Gate Pass: a Division Chief with a signing PIN is now asked for it when approving, and a wrong PIN no longer approves the gate pass without a signature',
                    'Gate Pass: only the employee, their Unit Head and Division Chief, the Campus Director and HR can open a gate pass PDF',
                    'Personal Data Sheet: printing fixes — the "NO" label is no longer clipped, margins are equal, and the signature and QR now also appear on continuation sheets',
                    'Alternative Learning Program: the QMS package now shows the students\' e-signatures on the Official Class List (DSA-29)',
                ],
                'improvements' => [
                    'Gate Pass: the approval route now shows the Unit Head step, and a gate pass waiting for the Campus Director is labelled "For Campus Director"',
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
        DB::table('app_versions')->where('version', '2.211.366')->delete();
        DB::table('app_versions')->where('version', '2.208.358')->update(['is_current' => true]);
    }
};
