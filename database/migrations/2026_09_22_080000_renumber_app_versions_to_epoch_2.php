<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renumbers the 4 existing curated app_versions rows into the 2.xx.yyy
 * scheme (major = epoch 2, "live in AWS since Apr 29, 2026"; xx = cumulative
 * features; yyy = cumulative fixes+improvements). Bullet content is
 * untouched — only the version string changes.
 *
 * See docs/superpowers/specs/2026-09-22-changelog-versioning-design.md §5.
 */
return new class extends Migration
{
    private array $renumbering = [
        '1.0.0' => '2.19.026',
        '2.0.0' => '2.25.030',
        '2.1.0' => '2.28.030',
        '3.0.0' => '2.41.049',
    ];

    public function up(): void
    {
        foreach ($this->renumbering as $old => $new) {
            DB::table('app_versions')->where('version', $old)->update([
                'version' => $new,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach ($this->renumbering as $old => $new) {
            DB::table('app_versions')->where('version', $new)->update([
                'version' => $old,
                'updated_at' => now(),
            ]);
        }
    }
};
