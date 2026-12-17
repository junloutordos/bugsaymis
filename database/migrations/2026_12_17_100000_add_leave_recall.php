<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recall of approved leave for exigency of service (additive: old code ignores the new column and table).
 * Chiefs recommend and the Campus Director decides; chief-ness comes from divisions.division_chief_id,
 * so only the decide and monitor permissions are granted to roles.
 */
return new class extends Migration
{
    /** Leave codes that can be recalled out of the box; HR opts others in on the Filing Rules page. */
    private const RECALLABLE = ['VL', 'FL'];

    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            $table->boolean('recallable')->default(false)->after('counts_calendar_days')
                ->comment('True = an approved leave of this type can be recalled for exigency of service');
        });

        Schema::create('leave_recalls', function (Blueprint $table) {
            $table->id();
            $table->string('recall_no', 30)->unique();
            $table->foreignId('leave_application_id')->constrained('leave_applications')->cascadeOnDelete();
            $table->json('dates');
            $table->decimal('days', 5, 2)->default(0);
            $table->text('exigency');
            $table->string('status', 20)->default('recommended');
            $table->foreignId('recommended_by')->constrained('users');
            $table->timestamp('recommended_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_remarks')->nullable();
            $table->decimal('credits_restored', 8, 3)->default(0);
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('memo_path')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_recalls');
        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn('recallable');
        });

        $ids = DB::table('permissions')->whereIn('name', ['hr.leave.recall.decide', 'hr.leave.monitor.view'])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    /** Data part, public so tests can re-run it against freshly created leave types. */
    public function backfill(): void
    {
        DB::table('leave_types')->whereIn('code', self::RECALLABLE)->update(['recallable' => true]);

        $decide = $this->permission('hr.leave.recall.decide', 'Decide (approve or reject) a leave recall as Campus Director');
        $monitor = $this->permission('hr.leave.monitor.view', 'See the Leave Monitor for the whole campus');

        $ocd = DB::table('roles')->where('name', 'OCD')->pluck('id');
        $this->grant($decide, $ocd);

        $hr = DB::table('permissions')->where('name', 'hr.leave.credits.manage')->value('id');
        $roles = $ocd->merge(DB::table('roles')->where('name', 'Administrator')->pluck('id'));
        if ($hr) {
            $roles = $roles->merge(DB::table('permission_role')->where('permission_id', $hr)->pluck('role_id'));
        }
        $this->grant($monitor, $roles->unique());
    }

    private function permission(string $name, string $description): int
    {
        return DB::table('permissions')->where('name', $name)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => $name, 'module' => 'HR', 'description' => $description,
                'created_at' => now(), 'updated_at' => now(),
            ]);
    }

    private function grant(int $permissionId, $roleIds): void
    {
        foreach ($roleIds as $roleId) {
            if (! DB::table('permission_role')->where('permission_id', $permissionId)->where('role_id', $roleId)->exists()) {
                DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }
};
