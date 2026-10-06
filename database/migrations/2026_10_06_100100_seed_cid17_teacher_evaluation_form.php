<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $def = require database_path('data/teacher_evaluation_cid17.php');

        DB::transaction(function () use ($def) {
            $exists = DB::table('teacher_eval_forms')
                ->where('code', $def['code'])->where('version', $def['version'])->exists();
            if ($exists) {
                return; // resumable: a partial earlier run is never duplicated
            }

            $formId = DB::table('teacher_eval_forms')->insertGetId([
                'code' => $def['code'], 'version' => $def['version'],
                'revision_date' => $def['revision_date'], 'status' => 'published',
                'locked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            $itemNo = 0;
            foreach ($def['sections'] as $i => $section) {
                $sectionId = DB::table('teacher_eval_sections')->insertGetId([
                    'form_id' => $formId, 'number' => $section['number'], 'title' => $section['title'],
                    'weight' => count($section['items']), 'sort_order' => $i,
                ]);
                foreach ($section['items'] as $text) {
                    DB::table('teacher_eval_items')->insert([
                        'section_id' => $sectionId, 'number' => ++$itemNo, 'text' => $text, 'sort_order' => $itemNo,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('teacher_eval_forms')->where('code', 'PSHS-00-F-CID-17')->where('version', 'Ver02 Rev1')->delete();
    }
};
