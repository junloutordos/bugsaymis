<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each release is signed once by the CID Chief; every result released in that action points at the signature.
     * Additive (nullable, no FK so signature history can never block anything). NULL = released before signing existed.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('teacher_eval_results', 'release_signature_id')) {
            Schema::table('teacher_eval_results', function (Blueprint $t) {
                $t->unsignedBigInteger('release_signature_id')->nullable()->after('released_snapshot');
                $t->index('release_signature_id', 'te_results_release_sig_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('teacher_eval_results', 'release_signature_id')) {
            Schema::table('teacher_eval_results', function (Blueprint $t) {
                $t->dropIndex('te_results_release_sig_idx');
                $t->dropColumn('release_signature_id');
            });
        }
    }
};
