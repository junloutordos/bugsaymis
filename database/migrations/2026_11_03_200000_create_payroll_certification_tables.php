<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** code, box, label, designation, starting position, sign_order */
    private const SLOTS = [
        ['A1', 'A', 'Certified: Services duly rendered as stated', 'AO-V/ HRMO Designate', 'AO-V/HRMO Designate', 1],
        ['A2', 'A', 'Certified: Services duly rendered as stated', 'SAO', 'SAO', 1],
        ['B',  'B', 'Certified: Supporting documents complete and proper; and cash available', 'Accountant II', 'Accountant II', 2],
        ['C',  'C', 'Approved for payment', 'Director III', 'Director III', 3],
        ['D',  'D', 'Certified: Each employee whose name appears on the payroll has been paid the amount as indicated opposite his/her name', 'Admin. Officer III/ Cashier II', 'Admin. Officer III/Cashier II', 4],
    ];

    public function up(): void
    {
        Schema::create('payroll_signatory_slots', function (Blueprint $table) {
            $table->id();
            $table->string('code', 4)->unique();
            $table->string('box', 2);
            $table->string('label');
            $table->string('designation')->nullable();
            $table->string('resolver', 10)->default('position');        // position | role | user
            $table->string('resolver_value');
            $table->foreignId('acting_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('acting_from')->nullable();
            $table->date('acting_to')->nullable();
            $table->unsignedTinyInteger('sign_order');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        foreach (self::SLOTS as [$code, $box, $label, $designation, $position, $order]) {
            DB::table('payroll_signatory_slots')->insertOrIgnore([
                'code' => $code, 'box' => $box, 'label' => $label, 'designation' => $designation, 'resolver' => 'position',
                'resolver_value' => $position, 'sign_order' => $order, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Schema::create('payroll_period_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('payroll_periods')->cascadeOnDelete();
            $table->string('slot_code', 4);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name_snapshot')->nullable();
            $table->string('position_snapshot')->nullable();
            $table->string('designation_snapshot')->nullable();
            $table->foreignId('digital_signature_id')->nullable()->constrained('digital_signatures')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->index(['period_id', 'slot_code', 'voided_at']);
        });

        Schema::create('payroll_period_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('payroll_periods')->cascadeOnDelete();
            $table->string('event', 30);
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('computed_at');
            $table->timestamp('approved_at')->nullable()->after('submitted_at');
            $table->timestamp('paid_at')->nullable()->after('approved_at');
            $table->timestamp('closed_at')->nullable()->after('paid_at');
            $table->string('wet_scan_path', 500)->nullable()->after('closed_at');
            $table->timestamp('wet_scan_uploaded_at')->nullable()->after('wet_scan_path');
            $table->date('ors_date')->nullable()->after('ors_burs_no');
            $table->date('jev_date')->nullable()->after('jev_no');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->dropColumn(['submitted_at', 'approved_at', 'paid_at', 'closed_at', 'wet_scan_path', 'wet_scan_uploaded_at', 'ors_date', 'jev_date']);
        });
        Schema::dropIfExists('payroll_period_events');
        Schema::dropIfExists('payroll_period_signatures');
        Schema::dropIfExists('payroll_signatory_slots');
    }
};
