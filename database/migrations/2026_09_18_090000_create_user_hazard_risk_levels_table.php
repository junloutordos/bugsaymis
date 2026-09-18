<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_hazard_risk_levels', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete()
                ->comment('Plantilla employee this DOST-certified risk level applies to — restricted, not cascaded, so a user deletion can never silently wipe this audit trail');

            $table->enum('risk_level', ['low', 'high', 'for_certification'])
                ->comment('For Certification = treated as Low for exposure/rate purposes pending DOST certification');

            // ── Effectivity (history/audit trail — never edited in place) ──────
            $table->date('effective_date')
                ->comment('Date this risk level takes effect');
            $table->date('end_date')->nullable()
                ->comment('NULL = currently active; auto-closed when a newer certification supersedes it');

            // ── Documentary Basis ────────────────────────────────────────────
            $table->string('certificate_reference', 100)->nullable()
                ->comment('DOST certification / SO number');
            $table->date('certified_date')->nullable()
                ->comment('Date DOST issued the certification');
            $table->text('remarks')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['user_id', 'end_date'], 'idx_uhrl_user_active');
            $table->index('effective_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_hazard_risk_levels');
    }
};
