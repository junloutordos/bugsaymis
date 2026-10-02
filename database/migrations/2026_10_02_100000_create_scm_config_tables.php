<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_subject_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id')->index();
            $table->unsignedInteger('level_id');            // sections.levelid (7..12)
            $table->string('strand')->nullable();           // sections.strand, SHS only
            $table->string('label');
            $table->timestamps();
            $table->index(['school_year_id', 'level_id']);
        });

        Schema::create('scm_subject_group_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('scm_subject_groups')->cascadeOnDelete();
            $table->string('label');                        // column header, e.g. "MATH 5"
            $table->string('patterns');                     // pipe-separated subject_name contains-matches
            $table->decimal('weight', 5, 2)->default(1);    // units
            $table->boolean('in_smct')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('scm_standing_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id')->nullable();   // null = global default
            $table->string('key', 60);
            $table->decimal('value', 8, 2);
            $table->timestamps();
            $table->unique(['school_year_id', 'key']);
        });

        Schema::create('scm_signatories', function (Blueprint $table) {
            $table->id();
            $table->string('role_key', 40)->unique();
            $table->string('display_name');
            $table->string('title');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_signatories');
        Schema::dropIfExists('scm_standing_rules');
        Schema::dropIfExists('scm_subject_group_items');
        Schema::dropIfExists('scm_subject_groups');
    }
};
