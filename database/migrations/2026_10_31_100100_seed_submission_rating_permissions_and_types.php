<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SWR-2026-0009 — seeds the Submission Rating permissions and the starter document types as a DATA
 * MIGRATION (prod deploys auto-migrate but never auto-seed).
 *
 * view / submit are also in config/rbac.php `self_service` (every active employee). Rating and signing
 * are by identity (academic_units.head_user_id, ACIDAA designation, CID Chief), so only `admin`
 * (edit rubrics / document types) is granted to roles here.
 *
 * Rubric text is deliberately blank: the units supply the official wording on the admin page.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'submission-rating.view' => 'See own submissions and ratings; unit heads see their unit',
        'submission-rating.submit' => 'Log or upload own document submissions',
        'submission-rating.admin' => 'Manage document types and the Q/E/T rubric text',
    ];

    private const TYPES = [
        ['code' => 'TOS_AK_TQ', 'name' => 'TOS, Answer Key and TQ', 'requires_subject' => false, 'sort_order' => 1],
        ['code' => 'SIM', 'name' => 'Subject Implementation Matrix', 'requires_subject' => true, 'sort_order' => 2],
        ['code' => 'SIM_ACTUAL', 'name' => 'Subject Implementation Matrix (Actual)', 'requires_subject' => true, 'sort_order' => 3],
    ];

    public function up(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $name => $description) {
            $ids[$name] = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'module' => 'SubmissionRating', 'description' => $description,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
        }

        foreach (['Administrator', 'CID Chief'] as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId) {
                DB::table('permission_role')->insertOrIgnore([
                    'permission_id' => $ids['submission-rating.admin'], 'role_id' => $roleId,
                ]);
            }
        }

        foreach (self::TYPES as $type) {
            if (! DB::table('submission_rating_document_types')->where('code', $type['code'])->exists()) {
                DB::table('submission_rating_document_types')->insert($type + [
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        DB::table('submission_rating_document_types')->whereIn('code', array_column(self::TYPES, 'code'))->delete();
    }
};
