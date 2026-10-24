<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** In-page guide feedback. New table only — safe for blue-green deployment. */
    public function up(): void
    {
        Schema::create('help_feedback', function (Blueprint $table) {
            $table->id();
            $table->string('article_slug', 100);
            $table->string('rating', 16)->comment('helpful | not_helpful');
            $table->string('comment', 500)->nullable();
            $table->string('route_name', 150)->nullable();
            $table->unsignedBigInteger('user_id')->nullable()->comment('null for kiosk / student portal / signed-out');
            $table->string('context', 16)->default('staff')->comment('staff | public');
            $table->timestamps();

            $table->index(['article_slug', 'rating'], 'help_feedback_article_rating_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_feedback');
    }
};
