<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive only (blue/green safe): new nullable columns + indexes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('committees', function (Blueprint $table) {
            // Short prefix used in the control numbers of issuances this committee issues (e.g. "PSC" -> PSC-MEMO-2026-10-001).
            $table->string('issuance_code', 8)->nullable()->unique()->after('so_number');
        });

        Schema::table('committee_user', function (Blueprint $table) {
            $table->date('term_starts_at')->nullable();
            $table->date('term_ends_at')->nullable();
        });

        Schema::table('issuance_types', function (Blueprint $table) {
            // NULL = campus-wide type (OCD). Set = type owned by that committee, only usable by it.
            $table->unsignedBigInteger('committee_id')->nullable()->after('is_active')->index();
            // NULL = committees cannot use this type. 'direct' = chair signs and releases. 'ocd' = needs OCD approval.
            $table->string('committee_mode', 10)->nullable()->after('committee_id');
            $table->unsignedBigInteger('created_by')->nullable()->after('committee_mode');
        });

        Schema::table('issuances', function (Blueprint $table) {
            $table->unsignedBigInteger('issuer_committee_id')->nullable()->after('created_by')->index();
            $table->string('approval_mode', 10)->nullable()->after('issuer_committee_id');
            $table->json('pending_recipients')->nullable()->after('approval_mode');
            $table->timestamp('submitted_at')->nullable()->after('pending_recipients');
            $table->unsignedBigInteger('submitted_by')->nullable()->after('submitted_at');
            $table->timestamp('approved_at')->nullable()->after('submitted_by');
            $table->unsignedBigInteger('approved_by')->nullable()->after('approved_at');
            $table->timestamp('returned_at')->nullable()->after('approved_by');
            $table->text('return_reason')->nullable()->after('returned_at');
        });
    }

    public function down(): void
    {
        Schema::table('issuances', function (Blueprint $table) {
            $table->dropIndex(['issuer_committee_id']);
            $table->dropColumn(['issuer_committee_id', 'approval_mode', 'pending_recipients', 'submitted_at', 'submitted_by', 'approved_at', 'approved_by', 'returned_at', 'return_reason']);
        });
        Schema::table('issuance_types', function (Blueprint $table) {
            $table->dropIndex(['committee_id']);
            $table->dropColumn(['committee_id', 'committee_mode', 'created_by']);
        });
        Schema::table('committee_user', function (Blueprint $table) {
            $table->dropColumn(['term_starts_at', 'term_ends_at']);
        });
        Schema::table('committees', function (Blueprint $table) {
            $table->dropUnique(['issuance_code']);
            $table->dropColumn('issuance_code');
        });
    }
};
