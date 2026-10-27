<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One named row per critical section of the Calendar of Activities. Logging or reverting a proposal
     * takes `SELECT … FOR UPDATE` on the "apply" row first, so two filings can never check "is this date
     * free?" at the same time (a lock held until the surrounding transaction commits, unlike GET_LOCK).
     */
    public function up(): void
    {
        Schema::create('calendar_locks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_locks');
    }
};
