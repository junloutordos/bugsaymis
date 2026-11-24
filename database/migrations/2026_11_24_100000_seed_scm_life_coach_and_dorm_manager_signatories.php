<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Additive only (blue-green safe): the Life Coach (by grade level) and the Dorm Manager (by student sex) become SCM
 * signatories for the Report on Low Grade. Each row is linked to the matching active account when exactly one user
 * matches the name; an unmatched row keeps its typed name and cannot sign until linked in SCM Settings.
 */
return new class extends Migration
{
    private const ROWS = [
        ['life_coach_g78', 'life_coach', 'JOANNE N. SECALUYA', 'Life Coach Designate', 'Secaluya, Joanne', 7, 8, 20],
        ['life_coach_g9', 'life_coach', 'LOVELY JANE L. ROSALES', 'Life Coach Designate', 'Rosales, Lovely Jane', 9, 9, 21],
        ['life_coach_g1011', 'life_coach', 'AULEY E. CABILES', 'Life Coach Designate', 'Cabiles, Auley', 10, 11, 22],
        ['life_coach_g12', 'life_coach', 'JOANNE N. SECALUYA', 'Life Coach Designate', 'Secaluya, Joanne', 12, 12, 23],
        ['dorm_manager_male', null, 'CHRISTIAN STEVEN C. DAIRO', 'Dorm Manager', 'Dairo, Christian Steven', null, null, 24],
        ['dorm_manager_female', null, 'GLAIZARYL ANNE B. SALINO', 'Dorm Manager', 'Salino, Glaizaryl Anne', null, null, 25],
    ];

    public function up(): void
    {
        foreach (self::ROWS as [$key, $base, $display, $title, $lookup, $min, $max, $sort]) {
            if (DB::table('scm_signatories')->where('role_key', $key)->exists()) {
                continue;
            }
            $users = DB::table('users')->where('name', 'like', $lookup.'%')
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))->pluck('id');
            DB::table('scm_signatories')->insert([
                'role_key' => $key, 'base_role' => $base, 'display_name' => $display, 'title' => $title, 'mode' => 'manual',
                'user_id' => $users->count() === 1 ? $users->first() : null,
                'grade_min' => $min, 'grade_max' => $max, 'sort' => $sort,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('scm_signatories')->whereIn('role_key', array_column(self::ROWS, 0))->delete();
    }
};
