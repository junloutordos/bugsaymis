<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SWR-2026-0083 — "Others" attachment type (Special Order, clinic slip, approved letter…).
 *
 * Additive: the enum only gains a value, stays nullable, and keeps its position, so the
 * currently deployed code (which never writes 'other' and reads labels null-safely) is unaffected.
 */
return new class extends Migration
{
    private const TABLES = ['class_admission_slips', 'admission_slip_requests'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE `{$table}` MODIFY `attachment_type` ENUM('medical_certificate','parent_letter','other') NULL");
        }
    }

    /** Rolling back cannot keep the category: rows tagged 'other' lose their type (the uploaded file is kept). */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('attachment_type', 'other')->update(['attachment_type' => null]);
            DB::statement("ALTER TABLE `{$table}` MODIFY `attachment_type` ENUM('medical_certificate','parent_letter') NULL");
        }
    }
};
