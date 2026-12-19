<?php

use App\Services\IHeat\DefaultRubric;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iheat_rubrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('version')->unique();
            $table->json('data')->comment('Weights, option texts and checklist of this rubric version');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('iheat_cycles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->date('opens_on');
            $table->date('closes_on');
            $table->string('status', 10)->default('open')->comment('open | closed');
            $table->foreignId('rubric_id')->constrained('iheat_rubrics')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('iheat_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cycle_id')->constrained('iheat_cycles')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0)->comment('Bumped on submit and on every adjustment; a decision must name the revision the reviewer saw');
            $table->string('status', 15)->default('draft')->comment('draft|submitted|under_review|returned|approved|declined');
            $table->string('workstation', 190)->nullable();
            $table->json('answers')->nullable();
            $table->json('declared_scores')->nullable();
            $table->json('final_scores')->nullable();
            $table->json('adjustments')->nullable();
            $table->decimal('declared_index', 3, 2)->nullable();
            $table->decimal('final_index', 3, 2)->nullable();
            $table->string('category', 15)->nullable()->comment('High Risk | Low Risk (of the final scores)');
            $table->json('rubric_snapshot')->nullable()->comment('Frozen rubric at submission');
            $table->json('signatories')->nullable()->comment('Committee signatories frozen at approval');
            $table->timestamp('consent_at')->nullable();
            $table->text('feedback')->nullable();
            $table->string('evidence_key', 255)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['cycle_id', 'user_id']);
            $table->index('status');
            $table->index('user_id');
        });

        Schema::create('iheat_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('iheat_assessments')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 30);
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['assessment_id', 'created_at']);
        });

        Schema::create('iheat_signoffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('iheat_assessments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 10)->default('pending')->comment('pending|approved|returned|declined');
            $table->text('remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['assessment_id', 'user_id']);
        });

        DB::table('iheat_rubrics')->insert([
            'version'    => 1,
            'data'       => json_encode(DefaultRubric::get(), JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('iheat_signoffs');
        Schema::dropIfExists('iheat_events');
        Schema::dropIfExists('iheat_assessments');
        Schema::dropIfExists('iheat_cycles');
        Schema::dropIfExists('iheat_rubrics');
    }
};
