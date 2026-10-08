<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Additive and nullable (blue-green safe); each column is guarded so a partial run can resume.
    public function up(): void
    {
        if (! Schema::hasColumn('meetings', 'transcript_cleaned_at')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->timestamp('transcript_cleaned_at')->nullable()->after('transcribe_job_name'));
        }
        if (! Schema::hasColumn('meetings', 'speaker_suggestions')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->json('speaker_suggestions')->nullable()->after('speaker_names'));
        }
        if (! Schema::hasColumn('meeting_transcript_segments', 'original_text')) {
            Schema::table('meeting_transcript_segments', fn (Blueprint $t) => $t->text('original_text')->nullable()->after('text'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('meeting_transcript_segments', 'original_text')) {
            Schema::table('meeting_transcript_segments', fn (Blueprint $t) => $t->dropColumn('original_text'));
        }
        foreach (['speaker_suggestions', 'transcript_cleaned_at'] as $col) {
            if (Schema::hasColumn('meetings', $col)) {
                Schema::table('meetings', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
