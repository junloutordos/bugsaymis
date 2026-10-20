<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            // Who must sign, frozen at issue time: [{user_id, roles:[registrar|health|guidance|adviser|teacher], subjects:[..]}].
            // NULL = a slip issued before digital signing existed (never queued for signatures).
            $table->json('signers')->nullable()->after('notified_user_ids');
            $table->json('signer_ids')->nullable()->after('signers');   // flat user ids, for JSON_CONTAINS lookups
        });
    }

    public function down(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->dropColumn(['signers', 'signer_ids']);
        });
    }
};
