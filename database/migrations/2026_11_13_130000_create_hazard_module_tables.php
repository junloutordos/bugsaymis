<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hazard Pay module: which Committee Assignment committee is the Hazard
 * Allowance Committee, the per-period review/endorsement workflow, and the
 * hazard.view / hazard.manage permissions. Additive only.
 *
 * Permissions start with the roles that already work on the report
 * (hr.dtr.view -> hazard.view, hr.dtr.manage -> hazard.manage); committee
 * members get access through their seat, not a permission.
 */
return new class extends Migration
{
    private array $permissions = [
        'hazard.view'   => ['View the Hazard Pay module: report, risk levels, committee, review and read-only DTR', 'hr.dtr.view'],
        'hazard.manage' => ['Prepare Hazard Pay periods, edit remarks, record risk levels, link the committee, reopen endorsed periods', 'hr.dtr.manage'],
    ];

    public function up(): void
    {
        Schema::create('hazard_settings', function (Blueprint $table) {
            $table->id();
            // The Committee Assignment committee acting as the Hazard Allowance Committee.
            $table->unsignedBigInteger('committee_id')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('hazard_period_reviews', function (Blueprint $table) {
            $table->id();
            $table->date('period_from');
            $table->date('period_to');
            // draft | under_review | returned | endorsed
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('endorsed_at')->nullable();
            // The report exactly as the committee reviewed it; frozen while under review / endorsed.
            $table->longText('snapshot')->nullable();
            $table->timestamp('snapshot_at')->nullable();
            $table->timestamps();

            $table->unique(['period_from', 'period_to'], 'hazard_reviews_period_unique');
        });

        Schema::create('hazard_review_signoffs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('review_id');
            $table->unsignedBigInteger('user_id');
            // pending | endorsed | returned
            $table->string('decision', 12)->default('pending');
            $table->text('remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['review_id', 'user_id'], 'hazard_signoffs_unique');
            $table->index('user_id');
        });

        foreach ($this->permissions as $name => [$description, $inheritsFrom]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'module' => 'HR', 'description' => $description,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            $sourceId = DB::table('permissions')->where('name', $inheritsFrom)->value('id');
            if (! $sourceId) {
                continue;
            }

            $roleIds = DB::table('permission_role')->where('permission_id', $sourceId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                if (! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $roleId)->exists()) {
                    DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $roleId]);
                }
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys($this->permissions))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('hazard_review_signoffs');
        Schema::dropIfExists('hazard_period_reviews');
        Schema::dropIfExists('hazard_settings');
    }
};
