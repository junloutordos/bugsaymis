<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAT review chain: Homeroom Coordinator → ACIDAA → CID Chief, each with an e-signature.
 *
 * Purely additive / blue-green safe: the legacy single-stage columns (status 'reviewed',
 * reviewed_by_id, reviewed_at) stay valid for the old code still running during a deploy;
 * reviewed_by_id/reviewed_at become nullable because a row now exists from the first coordinator
 * comment, before anyone has reviewed it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->string('status', 32)->default('reviewed')->change();
            $table->unsignedBigInteger('reviewed_by_id')->nullable()->change();
            $table->timestamp('reviewed_at')->nullable()->change();
        });

        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->unsignedSmallInteger('cycle')->default(1)->after('status');

            // Coordinator / ACIDAA are snapshotted when the row opens so a mid-week designation change
            // can't strand it; the CID Chief is resolved by role at action time.
            $table->unsignedBigInteger('coordinator_user_id')->nullable()->after('remarks');
            $table->unsignedBigInteger('coordinator_by_id')->nullable()->after('coordinator_user_id');
            $table->timestamp('coordinator_at')->nullable()->after('coordinator_by_id');
            $table->unsignedBigInteger('acidaa_user_id')->nullable()->after('coordinator_at');
            $table->unsignedBigInteger('acidaa_by_id')->nullable()->after('acidaa_user_id');
            $table->timestamp('acidaa_at')->nullable()->after('acidaa_by_id');
            $table->unsignedBigInteger('cid_by_id')->nullable()->after('acidaa_at');
            $table->timestamp('cid_at')->nullable()->after('cid_by_id');
            $table->string('acting_as', 20)->nullable()->after('cid_at');

            // sha256 of the week's plotted content when the coordinator signed — later stages re-check it.
            $table->string('content_hash', 64)->nullable()->after('acting_as');

            $table->unsignedBigInteger('returned_by_id')->nullable()->after('content_hash');
            $table->timestamp('returned_at')->nullable()->after('returned_by_id');
            $table->text('returned_reason')->nullable()->after('returned_at');
            $table->timestamp('last_reminded_at')->nullable()->after('returned_reason');

            $table->index(['status', 'week_start'], 'wat_reviews_status_week_idx');
        });

        Schema::create('wat_review_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wat_review_id')->constrained('wat_reviews')->cascadeOnDelete();
            $table->unsignedBigInteger('author_id');
            // 'comment' = coordinator revision request; 'return' = ACIDAA/CID sent it back; 'note' = remarks at sign time
            $table->string('kind', 16)->default('comment');
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->text('body');
            $table->timestamps();

            $table->index(['wat_review_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wat_review_comments');

        Schema::table('wat_reviews', function (Blueprint $table) {
            $table->dropIndex('wat_reviews_status_week_idx');
            $table->dropColumn([
                'cycle', 'coordinator_user_id', 'coordinator_by_id', 'coordinator_at', 'acidaa_user_id',
                'acidaa_by_id', 'acidaa_at', 'cid_by_id', 'cid_at', 'acting_as', 'content_hash',
                'returned_by_id', 'returned_at', 'returned_reason', 'last_reminded_at',
            ]);
        });
    }
};
