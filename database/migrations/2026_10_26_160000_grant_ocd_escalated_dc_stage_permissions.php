<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Self-approval is blocked on the request modules: when a Division Chief files a
 * request, the Division-Chief stage escalates to the OCD. The OCD therefore needs
 * the DC-stage action permissions. They only ever apply to requests whose assigned
 * approver is the OCD (the controllers still check the assigned chief per request).
 *
 * Additive data migration — safe while blue (old code) runs against the same DB.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['facilities.dc-approve', 'vehicles.dc-approve'];

    public function up(): void
    {
        $ocd = DB::table('roles')->where('name', 'OCD')->value('id');
        if (! $ocd) {
            return;
        }

        foreach (self::PERMISSIONS as $name) {
            $permissionId = DB::table('permissions')->where('name', $name)->value('id');
            if ($permissionId) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $ocd]);
            }
        }
    }

    public function down(): void
    {
        $ocd = DB::table('roles')->where('name', 'OCD')->value('id');
        $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');
        if ($ocd && $ids->isNotEmpty()) {
            DB::table('permission_role')->where('role_id', $ocd)->whereIn('permission_id', $ids)->delete();
        }
    }
};
