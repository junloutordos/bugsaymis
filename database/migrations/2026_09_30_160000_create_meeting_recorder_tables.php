<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Every table is guarded so a partially-applied run can resume (see CLAUDE.md migration discipline).
    public function up(): void
    {
        if (! Schema::hasTable('meetings')) {
            Schema::create('meetings', function (Blueprint $t) {
                $t->id();
                $t->foreignId('organizer_id')->constrained('users');
                $t->string('title', 200);
                $t->text('agenda')->nullable();
                $t->string('venue', 200)->nullable();
                $t->string('language_mode', 8)->default('multi');          // multi | en-US | tl-PH
                $t->string('status', 16)->default('recording')->index();    // recording|processing|ready|failed
                $t->string('stage', 16)->nullable();                        // stitching|transcribing|minutes
                $t->timestamp('started_at')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->string('ended_reason', 16)->nullable();                 // user_stop | interrupted
                $t->timestamp('last_chunk_at')->nullable();
                $t->unsignedBigInteger('duration_ms')->default(0);
                $t->unsignedInteger('chunk_count')->default(0);
                $t->json('gaps')->nullable();
                $t->string('audio_s3_key')->nullable();
                $t->date('audio_purge_after')->nullable()->index();
                $t->timestamp('consent_attested_at')->nullable();
                $t->string('transcribe_job_name')->nullable();
                $t->json('speaker_names')->nullable();
                $t->text('error_message')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('meeting_participants')) {
            Schema::create('meeting_participants', function (Blueprint $t) {
                $t->id();
                $t->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['meeting_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('meeting_audio_chunks')) {
            Schema::create('meeting_audio_chunks', function (Blueprint $t) {
                $t->id();
                $t->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
                $t->unsignedInteger('seq');
                $t->string('s3_key');
                $t->unsignedInteger('bytes')->default(0);
                $t->unsignedInteger('duration_ms')->default(0);
                $t->timestamps();
                $t->unique(['meeting_id', 'seq']);
            });
        }

        if (! Schema::hasTable('meeting_transcript_segments')) {
            Schema::create('meeting_transcript_segments', function (Blueprint $t) {
                $t->id();
                $t->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
                $t->unsignedInteger('idx');
                $t->string('speaker_label', 16)->nullable();
                $t->unsignedInteger('start_ms');
                $t->unsignedInteger('end_ms');
                $t->text('text');
                $t->decimal('confidence', 4, 3)->nullable();
                $t->string('language_code', 8)->nullable();
                $t->unique(['meeting_id', 'idx']);
            });
        }

        if (! Schema::hasTable('meeting_minutes')) {
            Schema::create('meeting_minutes', function (Blueprint $t) {
                $t->id();
                $t->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
                $t->unsignedInteger('revision')->default(1);
                $t->string('status', 16)->default('draft');                 // draft | approved
                $t->json('content');
                $t->string('generated_by', 8)->default('ai');               // ai | user
                $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('approved_at')->nullable();
                $t->timestamps();
                $t->unique(['meeting_id', 'revision']);
            });
        }

        if (! Schema::hasTable('meeting_action_items')) {
            Schema::create('meeting_action_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
                $t->foreignId('minutes_id')->constrained('meeting_minutes')->cascadeOnDelete();
                $t->text('task');
                $t->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
                $t->string('owner_name', 150)->nullable();
                $t->date('due_date')->nullable();
                $t->timestamp('done_at')->nullable();
                $t->unsignedInteger('source_ms')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('meeting_access_logs')) {
            Schema::create('meeting_access_logs', function (Blueprint $t) {
                $t->id();
                $t->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->string('action', 16);                                    // view | audio | export
                $t->timestamp('created_at')->useCurrent();
                $t->index(['meeting_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_access_logs');
        Schema::dropIfExists('meeting_action_items');
        Schema::dropIfExists('meeting_minutes');
        Schema::dropIfExists('meeting_transcript_segments');
        Schema::dropIfExists('meeting_audio_chunks');
        Schema::dropIfExists('meeting_participants');
        Schema::dropIfExists('meetings');
    }
};
