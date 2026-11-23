<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Public status page: components, incidents (+updates) and maintenance windows. New tables only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_components', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name');
            $table->string('group', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('status_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('status', 20)->default('investigating'); // investigating|identified|monitoring|resolved
            $table->string('impact', 20)->default('minor');         // minor|major|critical
            $table->boolean('auto')->default(false);
            $table->timestamp('started_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamps();
            $table->index(['resolved_at', 'started_at']);
        });

        Schema::create('status_incident_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained('status_incidents')->cascadeOnDelete();
            $table->string('status', 20);
            $table->text('body');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('status_maintenances', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index('starts_at');
        });

        Schema::create('status_component_incident', function (Blueprint $table) {
            $table->foreignId('incident_id')->constrained('status_incidents')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('status_components')->cascadeOnDelete();
            $table->primary(['incident_id', 'component_id']);
        });

        Schema::create('status_component_maintenance', function (Blueprint $table) {
            $table->foreignId('maintenance_id')->constrained('status_maintenances')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('status_components')->cascadeOnDelete();
            $table->primary(['maintenance_id', 'component_id']);
        });

        // Keep in sync with status-page/prober/src/config.js: only components with an honest external check.
        $now = now();
        DB::table('status_components')->insert([
            ['slug' => 'web', 'name' => 'Atlas Web (MIS)', 'group' => 'Core', 'sort_order' => 10],
            ['slug' => 'signin', 'name' => 'Sign-in', 'group' => 'Core', 'sort_order' => 20],
            ['slug' => 'realtime', 'name' => 'Chat & live notifications', 'group' => 'Services', 'sort_order' => 30],
            ['slug' => 'mobile-api', 'name' => 'AtlasGo mobile API', 'group' => 'Services', 'sort_order' => 40],
            ['slug' => 'storage', 'name' => 'File storage', 'group' => 'Services', 'sort_order' => 50],
        ]);
        DB::table('status_components')->update(['created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        Schema::dropIfExists('status_component_maintenance');
        Schema::dropIfExists('status_component_incident');
        Schema::dropIfExists('status_maintenances');
        Schema::dropIfExists('status_incident_updates');
        Schema::dropIfExists('status_incidents');
        Schema::dropIfExists('status_components');
    }
};
