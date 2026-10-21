<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ams_activities', function (Blueprint $table) {
            // In-house activities with invited speakers: participants answer the
            // in-house survey plus one HRU-31 speaker form per speaker.
            // Training/Workshop/Seminar activities always have speakers and
            // ignore this flag (see Activity::collectsSpeakerEvaluations()).
            $table->boolean('has_speakers')->default(false)->after('activity_type');
        });
    }

    public function down(): void
    {
        Schema::table('ams_activities', function (Blueprint $table) {
            $table->dropColumn('has_speakers');
        });
    }
};
