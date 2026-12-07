<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digest_types', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20)->unique();             // daily|weekly|monthly|quarterly|annual
            $table->string('name', 80);
            $table->string('cadence', 20);
            $table->json('blocks');                           // ordered block keys
            $table->json('audience_roles')->nullable();       // null = every employee
            $table->string('rollout_mode', 20)->default('owner_only'); // owner_only | everyone
            $table->boolean('enabled')->default(true);
            $table->boolean('default_on')->default(true);     // subscribed when the user has no row
            $table->timestamps();
        });

        Schema::create('digest_editions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('digest_type_id')->constrained('digest_types')->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('label', 80);
            $table->string('status', 20)->default('scheduled'); // draft|scheduled|sending|sent|skipped
            $table->text('editors_note')->nullable();
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();

            $table->unique(['digest_type_id', 'period_start']);
        });

        Schema::create('digest_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('edition_id')->constrained('digest_editions')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('status', 20)->default('queued');   // queued|sent|failed|skipped
            $table->string('skip_reason', 40)->nullable();
            $table->text('error')->nullable();
            $table->json('blocks_rendered')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['edition_id', 'user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('digest_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->foreignId('digest_type_id')->constrained('digest_types')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'digest_type_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digest_subscriptions');
        Schema::dropIfExists('digest_deliveries');
        Schema::dropIfExists('digest_editions');
        Schema::dropIfExists('digest_types');
    }
};
