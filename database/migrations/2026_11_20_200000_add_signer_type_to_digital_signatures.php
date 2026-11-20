<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Students can now sign (ALP class list). Student ids and user ids are different number spaces, so a row
 * says who signed with signer_type (existing rows default to User). The signer_id -> users foreign key is
 * dropped: loosening a constraint cannot break the deployed code, which only ever inserts real user ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_signatures', function (Blueprint $table) {
            $table->dropForeign(['signer_id']);
            // The SQL literal needs doubled backslashes (MySQL treats \M as M), hence four in PHP.
            $table->string('signer_type')->default('App\\\\Models\\\\User')->after('signer_id');
            $table->index(['signer_type', 'signer_id'], 'ds_signer_type_id_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('digital_signatures')->where('signer_type', '<>', 'App\\Models\\User')->exists()) {
            throw new RuntimeException('Cannot roll back: student-signed rows exist and would violate the users foreign key.');
        }

        Schema::table('digital_signatures', function (Blueprint $table) {
            $table->dropIndex('ds_signer_type_id_idx');
            $table->dropColumn('signer_type');
            $table->foreign('signer_id')->references('id')->on('users');
        });
    }
};
