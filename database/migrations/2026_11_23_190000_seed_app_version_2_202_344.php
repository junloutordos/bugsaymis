<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALP Risk Assessment per-risk levels and print fixes, SCM "Fill empty cells" for unfinished teachers, and sidebar tidying.
 *
 * xx = 201 (prior, from 2.201.339) + 1 new feature = 202.
 * yyy = 339 (prior) + 1 feature + 2 fixes + 2 improvements = 344.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.202.344')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.202.344',
            'date' => '2026-11-23',
            'remarks' => 'Each risk in an ALP Risk Assessment can now have its own Low, Medium or High level, long answers print as proper paragraphs, and "Fill empty cells" in the Character Rating now covers teachers who have not finished.',
            'changes' => json_encode([
                'features' => [
                    'Alternative Learning Program Risk Assessment (DSA-32): every identified risk now has its own Low, Medium or High level, shown in the editor and printed as a Risk level column',
                ],
                'fixes' => [
                    'Alternative Learning Program Risk Assessment (DSA-32): long answers (venue, participants with medical needs, person responsible, where to submit reports) no longer print as underlined one-line blanks, keep their paragraphs and alignment, and bullet and numbered lists print with the bullet beside the text',
                    'SCM Documents (Character Rating): "Fill empty cells with VG" now also fills the columns of teachers who have not finished rating; those cells are provisional and are replaced by the teacher\'s own rating once they submit',
                ],
                'improvements' => [
                    'IT Job Requests: saving an MIS assessment no longer shows a second "Saving assessment..." box on top of the Save button\'s own progress indicator',
                    'Sidebar: the Alternative Learning Program has its own icon, and System Settings and Two-step Sign-in now live under MIS',
                ],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.202.344')->delete();
        DB::table('app_versions')->where('version', '2.201.339')->update(['is_current' => true]);
    }
};
