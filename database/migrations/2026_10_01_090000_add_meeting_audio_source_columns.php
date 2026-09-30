<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Each column is guarded separately so a partially-applied run can resume.
    public function up(): void
    {
        if (! Schema::hasColumn('meetings', 'source')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->string('source', 10)->default('recording')->after('language_mode'));
        }
        if (! Schema::hasColumn('meetings', 'audio_format')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->string('audio_format', 10)->nullable()->after('audio_s3_key'));
        }
        if (! Schema::hasColumn('meetings', 'upload_files')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->json('upload_files')->nullable()->after('audio_format'));
        }
        if (! Schema::hasColumn('meeting_audio_chunks', 'file_index')) {
            Schema::table('meeting_audio_chunks', fn (Blueprint $t) => $t->unsignedSmallInteger('file_index')->default(0)->after('seq'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('meeting_audio_chunks', 'file_index')) {
            Schema::table('meeting_audio_chunks', fn (Blueprint $t) => $t->dropColumn('file_index'));
        }
        foreach (['upload_files', 'audio_format', 'source'] as $col) {
            if (Schema::hasColumn('meetings', $col)) {
                Schema::table('meetings', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
