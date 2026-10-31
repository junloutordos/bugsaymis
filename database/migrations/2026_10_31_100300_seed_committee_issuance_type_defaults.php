<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Opens Advisory, Notice, Memorandum and Circular to committees. OCD can change each mode (or close a type to
// committees) in Issuances -> Settings. Only fills committee_mode where it is still NULL.
return new class extends Migration
{
    private const MODES = ['ADV' => 'direct', 'NOTICE' => 'direct', 'MEMO' => 'ocd', 'CIRC' => 'ocd'];

    public function up(): void
    {
        DB::table('issuance_types')->insertOrIgnore([
            'code' => 'ADV', 'label' => 'Advisory', 'description' => null, 'series_padding' => 3, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (self::MODES as $code => $mode) {
            DB::table('issuance_types')->where('code', $code)->whereNull('committee_id')->whereNull('committee_mode')
                ->update(['committee_mode' => $mode]);
        }

        Cache::forget('issuance_types_active');
        Cache::forget('issuance_types_all');
    }

    public function down(): void
    {
        DB::table('issuance_types')->whereIn('code', array_keys(self::MODES))->update(['committee_mode' => null]);
        if (! DB::table('issuances')->where('type', 'ADV')->exists()) {
            DB::table('issuance_types')->where('code', 'ADV')->delete();
        }
        Cache::forget('issuance_types_active');
        Cache::forget('issuance_types_all');
    }
};
