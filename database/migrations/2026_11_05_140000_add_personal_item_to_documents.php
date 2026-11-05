<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Personal items are handed to the employee by Records: no OCD review, no scan, no routing.
            $table->boolean('is_personal')->default(false)->after('is_confidential');
            $table->unsignedBigInteger('personal_recipient_id')->nullable()->after('is_personal');
            $table->index('personal_recipient_id');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['personal_recipient_id']);
            $table->dropColumn(['is_personal', 'personal_recipient_id']);
        });
    }
};
