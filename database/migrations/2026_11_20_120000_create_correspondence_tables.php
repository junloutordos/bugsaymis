<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('correspondence_sequences')) {
            Schema::create('correspondence_sequences', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('year')->unique();
                $table->unsignedInteger('last_number')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('correspondences')) {
            Schema::create('correspondences', function (Blueprint $table) {
                $table->id();
                $table->string('reference_no', 30)->unique();
                $table->string('type', 20);                       // academic | behavioral | both
                $table->string('subject', 255);
                $table->text('remarks')->nullable();               // requester's note to RMU
                // Applicant scholar — app-level reference (students is MyISAM, no FK)
                $table->unsignedInteger('student_id')->index();
                $table->unsignedBigInteger('requested_by')->index();

                $table->string('status', 20)->default('pending')->index(); // pending | returned | released | withdrawn
                $table->string('file_path', 500);                  // private S3 key (signed letter, PDF)
                $table->string('file_name', 255);

                $table->text('return_reason')->nullable();
                $table->unsignedBigInteger('returned_by')->nullable();
                $table->timestamp('returned_at')->nullable();
                $table->unsignedBigInteger('released_by')->nullable();
                $table->timestamp('released_at')->nullable();
                $table->timestamp('withdrawn_at')->nullable();

                $table->timestamps();
            });
        }

        if (! Schema::hasTable('correspondence_recipients')) {
            Schema::create('correspondence_recipients', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('correspondence_id')->index();
                $table->string('relationship', 10);                // mother | father
                $table->string('email', 255);                      // address actually used for THIS letter
                $table->string('email_source', 10)->default('record'); // record | manual

                $table->string('token_hash', 64)->nullable()->unique(); // sha256 of the link token
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->unsignedTinyInteger('failed_attempts')->default(0);

                $table->string('email_status', 10)->default('pending'); // pending | sent | failed
                $table->timestamp('emailed_at')->nullable();
                $table->text('email_error')->nullable();

                $table->timestamp('first_accessed_at')->nullable();
                $table->timestamp('last_accessed_at')->nullable();
                $table->unsignedInteger('access_count')->default(0);
                $table->timestamp('acknowledged_at')->nullable();

                $table->timestamps();
            });
        }

        // Append-only audit trail. Never updated, never deleted.
        if (! Schema::hasTable('correspondence_events')) {
            Schema::create('correspondence_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('correspondence_id')->index();
                $table->unsignedBigInteger('recipient_id')->nullable()->index();
                $table->string('event', 40);
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->json('meta')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('correspondence_events');
        Schema::dropIfExists('correspondence_recipients');
        Schema::dropIfExists('correspondences');
        Schema::dropIfExists('correspondence_sequences');
    }
};
