<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The gate pass type "Office Time" is properly called "Official Time" (the printed form already says so).
 * This only rewrites the stored value on existing rows; there is no schema change, so the old (blue) code
 * keeps working during a deploy. The print view and GatePassPresenter still accept the old spelling for any
 * row filed by old code while both versions are running.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gatepass')->where('gatepass_type', 'Office Time')->update(['gatepass_type' => 'Official Time']);
    }

    public function down(): void
    {
        DB::table('gatepass')->where('gatepass_type', 'Official Time')->update(['gatepass_type' => 'Office Time']);
    }
};
