<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('error_reports', function (Blueprint $table) {
            $table->string('kind', 20)->default('bug')->after('priority');
            $table->string('evidence_level', 30)->nullable()->after('kind');
            $table->string('classification', 30)->nullable()->after('evidence_level');
            $table->string('fingerprint', 40)->nullable()->index()->after('classification');
            $table->unsignedBigInteger('occurrence_id')->nullable()->after('fingerprint');
            $table->unsignedBigInteger('duplicate_of_id')->nullable()->after('occurrence_id');
            $table->unsignedInteger('affected_count')->default(1)->after('duplicate_of_id');
            $table->json('triage')->nullable()->after('affected_count');
            $table->string('triage_status', 20)->nullable()->after('triage');
            $table->string('triage_error', 500)->nullable()->after('triage_status');
            $table->timestamp('triaged_at')->nullable()->after('triage_error');
            $table->text('plan_md')->nullable()->after('triaged_at');
            $table->json('activity')->nullable()->after('plan_md');
            $table->string('resolution', 30)->nullable()->after('activity');
        });

        Schema::create('error_occurrences', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 30)->unique();
            $table->string('request_id', 64)->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedSmallInteger('status');
            $table->string('exception_class', 255);
            $table->string('message', 500)->nullable();
            $table->json('frames')->nullable();
            $table->string('route_name', 150)->nullable();
            $table->string('url_path', 300)->nullable();
            $table->string('fingerprint', 40)->index();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('error_report_subscribers', function (Blueprint $table) {
            $table->unsignedBigInteger('error_report_id');
            $table->unsignedBigInteger('user_id');
            $table->primary(['error_report_id', 'user_id']);
        });

        Schema::create('error_report_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('error_report_id')->index();
            $table->string('type', 30);
            $table->text('body')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_report_events');
        Schema::dropIfExists('error_report_subscribers');
        Schema::dropIfExists('error_occurrences');
        Schema::table('error_reports', function (Blueprint $table) {
            $table->dropIndex(['fingerprint']);
            $table->dropColumn(['kind', 'evidence_level', 'classification', 'fingerprint', 'occurrence_id', 'duplicate_of_id',
                'affected_count', 'triage', 'triage_status', 'triage_error', 'triaged_at', 'plan_md', 'activity', 'resolution']);
        });
    }
};
