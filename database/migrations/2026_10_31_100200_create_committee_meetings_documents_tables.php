<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('committee_meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_id')->constrained('committees')->cascadeOnDelete();
            $table->string('title');
            $table->string('type', 20)->default('regular');          // regular | special | emergency
            $table->dateTime('scheduled_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('venue')->nullable();
            $table->string('meeting_link', 500)->nullable();
            $table->text('agenda')->nullable();
            $table->string('status', 15)->default('scheduled');       // scheduled | held | cancelled
            $table->unsignedSmallInteger('quorum_required')->nullable();
            $table->longText('minutes_text')->nullable();
            $table->string('minutes_path')->nullable();               // S3 key of an uploaded minutes file
            $table->string('minutes_filename')->nullable();
            $table->dateTime('held_at')->nullable();
            $table->dateTime('reminder_sent_at')->nullable();
            // Reserved for the Meeting Recorder integration (app/Models/Meetings/Meeting). Unused until it is switched on.
            $table->unsignedBigInteger('recorder_meeting_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['committee_id', 'scheduled_at']);
        });

        Schema::create('committee_meeting_attendees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_meeting_id')->constrained('committee_meetings')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 10)->default('invited');         // invited | present | absent | excused
            $table->timestamps();

            $table->unique(['committee_meeting_id', 'user_id'], 'cm_attendee_unique');
        });

        Schema::table('committee_tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('committee_meeting_id')->nullable()->after('committee_id')->index();
        });

        Schema::create('committee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_id')->constrained('committees')->cascadeOnDelete();
            $table->string('title');
            $table->string('category', 20)->default('other');         // resolution | report | reference | minutes | other
            $table->string('file_path');
            $table->string('file_name');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('version_note')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['committee_id', 'category']);
        });

        Schema::create('committee_membership_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_id')->constrained('committees')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('action', 20);                             // joined | left | role_changed | term_updated
            $table->string('role', 20)->nullable();
            $table->string('from_role', 20)->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['committee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('committee_membership_logs');
        Schema::dropIfExists('committee_documents');
        Schema::table('committee_tasks', function (Blueprint $table) {
            $table->dropIndex(['committee_meeting_id']);
            $table->dropColumn('committee_meeting_id');
        });
        Schema::dropIfExists('committee_meeting_attendees');
        Schema::dropIfExists('committee_meetings');
    }
};
