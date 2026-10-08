<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scm_subject_group_items', function (Blueprint $table) {
            // slot_key: stable identity of a slot generated from the Subjects module (null = typed by hand).
            // subject_ids: the subjects.id values behind the slot, so class records match by id (patterns stay as fallback).
            $table->string('slot_key', 60)->nullable()->after('label');
            $table->json('subject_ids')->nullable()->after('patterns');
            $table->index(['group_id', 'slot_key']);
        });
    }

    public function down(): void
    {
        Schema::table('scm_subject_group_items', function (Blueprint $table) {
            $table->dropIndex(['group_id', 'slot_key']);
            $table->dropColumn(['slot_key', 'subject_ids']);
        });
    }
};
