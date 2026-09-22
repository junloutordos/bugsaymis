<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates everything shipped on main between the v3.0.0 tag (2026-08-25)
 * and this changelog module's own start (2026-09-22) — 389 commits across
 * ~20 module scopes, reconstructed from git history and this codebase's
 * session memory. feat(pm-v2) work is deliberately excluded: confirmed
 * reverted (Revert "Merge branch 'worktree-pm-v2-phase1'"), no pm-v2 code
 * remains on main.
 *
 * xx = 41 (prior, from 3.0.0/2.41.049) + 16 new features = 57
 * yyy = 49 (prior) + 18 fixes + 9 improvements = 76
 *
 * See docs/superpowers/specs/2026-09-22-changelog-versioning-design.md §5.
 */
return new class extends Migration
{
    public function up(): void
    {
        $features = [
            'IPCR V2 rebuilt — records, core/support items, coaching sessions, and a full ipcr.v2.* permission set',
            'OPCR (Office Performance Commitment and Review) — schema, models, a division-scoped index view, and DOST per-indicator tagging',
            'Research Requirements — research groups and advisories tracked with a dedicated resolver service',
            'SOS Command Center enhancements — GPS/zone location resolution, responder self-claim, a filterable alert history and response-time/volume analytics tab, a live map, and site-wide responder notifications',
            'Lates & Undertime Deduction workbench — CSC-compliant monthly processing, PDF/Excel export, an MC 23 habitual-tardiness watchlist, and employee notifications',
            'Leave Credits Phase 1 & 2 — automated leave-credit deductions for posted lates and undertime, shown on My Credits',
            'Employee Functions — scoped bulk-assignment of non-teaching duties and roles',
            'Error Reporting — MIS dashboard and list with aggregated stats and a printable summary/log',
            'Committee auto-sync — roster and assignment changes automatically sync Support Functions and IPCR V2 committee ratings, plus a new Committee Task Board',
            'Homeroom Attendance / Class Admission Slip — QMS form fields, adviser/subject snapshot capture, admission-slip notifications, and an A4 QMS-form-replica PDF',
            'Attendance Monitoring — a role-scoped attendance roster lens spanning DTR and biometric sources',
            'ALP QMS form PDFs rebuilt to match the official PSHS-00-F-DSA forms, with premium print and cycle-coordinator report approval',
            'FacePro2 direct-to-ADMS biometric integration — a push endpoint for internet-connected terminals with no relay server required',
            'Guidance Referral receipts with GCU acknowledgment tracking',
            'Approvals Inbox — print pending approvals for one tab or all tabs',
            'Students — comprehensive Excel export with scope selection',
        ];

        $fixes = [
            "Fixed OPCR's copyFramework() so copying a performance framework no longer drops or duplicates indicators",
            'Fixed a MySQL 64-character foreign-key length issue and a dry-run data leak in Research Requirements',
            'Fixed a forced-Initialize path that could drive leave balances negative; added a guard against it',
            'Teaching staff Sick Leave now falls back to Service Credits correctly, including partial CTO consumption restoration',
            'Corrected the printed leave credit balance computation',
            'Fixed a Carbon 3 signed-difference bug in DTR overtime computation, removed a stray AM grace period, and protected manual DTR edits',
            'Fixed 2-punch/3-punch DTR parsing, duplicate-record scoping, and an array-boundary bug',
            "Fixed a native time-input AM/PM bug that could corrupt a schedule's lunch window; added validation rejecting an invalid lunch window",
            'Fixed teacher-attendance NFC/QR taps not validating against the Adjusted Day schedule',
            'Fixed the DTR print Tardy/Undertime column and a late/undertime-minutes type-coercion bug',
            'Fixed Hazard Report counting verified punches while a penned DTR review was still pending',
            'Fixed a recurring User→office relation-shadowing bug, this time affecting Attendance Monitoring',
            'Fixed a stale FileReader race in Issuances that could sign or email the wrong scanned document',
            'Fixed a Document Tracking N+1 query on the index page',
            'Fixed an unauthenticated Gantimpala kiosk endpoint that let anyone enumerate the employee directory',
            'Fixed compliance-mode Class Record assessments never rendering checkbox scoring; corrected the Weekly Assessment Tracker plotting deadline and graded-cap exemption',
            'Fixed a 500 error on Vehicle Requests search caused by a stray column reference',
            "Fixed ICT Equipment's scanned-serial write target and a print-mode modal overlay bug",
        ];

        $improvements = [
            'Evaluation Committee can now view and print office CSM QR survey codes directly',
            'Users/Employees — added a havingPermission query scope; fixed employee edits landing outside the Employees module after save',
            'Added a reusable signing-PIN assertion helper shared across signing flows',
            'Facility & Vehicle Requests — self-service cancel for the requester',
            'AtlasGo — capture unexplained login failures for diagnostics; ParentContact now implements Authenticatable',
            'Continued Faculty Loading scheduling refinements — conflict handling, TBA reassignment, and print/calendar fixes',
            'Work Request print button now shown to the requester once their own request is completed',
            'Announcement notice modal is now scrollable and dismissable for long content',
            'ITJR now credits the actual servicer on the form and the attended-requests export',
        ];

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.57.076',
            'date' => '2026-09-22',
            'remarks' => 'Version 2.57.076 — IPCR V2 and OPCR performance systems, the Lates & Undertime Deduction workbench, SOS Command Center analytics, Research Requirements, Employee Functions, and a broad set of module fixes since 3.0.0.',
            'changes' => json_encode(['features' => $features, 'fixes' => $fixes, 'improvements' => $improvements]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.57.076')->delete();
        DB::table('app_versions')->where('version', '2.41.049')->update(['is_current' => true]);
    }
};
