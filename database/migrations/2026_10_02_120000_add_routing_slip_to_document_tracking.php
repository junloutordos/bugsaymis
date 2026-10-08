<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_routing_slips')) {
            Schema::create('document_routing_slips', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained()->onDelete('cascade');
                $table->foreignId('recorded_by')->constrained('users')->onDelete('cascade');
                $table->json('actions')->nullable();
                $table->text('instructions')->nullable();
                $table->date('due_date')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('document_routings', 'stage')) {
            Schema::table('document_routings', function (Blueprint $table) {
                // ocd_review | records_dispatch | recipient (null = legacy / non-external flow)
                $table->string('stage', 20)->nullable()->after('is_terminal');
            });
        }

        if (! Schema::hasColumn('document_attachments', 'kind')) {
            Schema::table('document_attachments', function (Blueprint $table) {
                // scan | routing_slip | packet
                $table->string('kind', 20)->default('scan')->after('mime_type');
                $table->unsignedBigInteger('routing_slip_id')->nullable()->after('kind');
            });
        }
    }

    public function down(): void
    {
        Schema::table('document_attachments', function (Blueprint $table) {
            $table->dropColumn(['kind', 'routing_slip_id']);
        });
        Schema::table('document_routings', function (Blueprint $table) {
            $table->dropColumn('stage');
        });
        Schema::dropIfExists('document_routing_slips');
    }
};
