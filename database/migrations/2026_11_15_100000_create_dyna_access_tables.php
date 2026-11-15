<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dyna_access_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->enum('mode', ['allow', 'deny']);
            $table->timestamp('expires_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('dyna_user_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('daily_cap')->nullable();
            $table->boolean('voice_enabled')->nullable();
            $table->enum('confirm_mode', ['tap', 'voice', 'auto'])->default('tap');
            $table->timestamps();
        });

        Schema::create('dyna_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value');
            $table->timestamp('updated_at')->nullable();
        });

        $now = now();
        foreach (['enabled' => true, 'default_daily_cap' => 30, 'default_voice_enabled' => false] as $key => $value) {
            DB::table('dyna_settings')->insert([
                'key' => $key,
                'value' => json_encode($value),
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dyna_settings');
        Schema::dropIfExists('dyna_user_settings');
        Schema::dropIfExists('dyna_access_overrides');
    }
};
