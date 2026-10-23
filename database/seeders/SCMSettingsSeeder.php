<?php

namespace Database\Seeders;

use App\Models\SCM\ScmSignatory;
use App\Models\SCM\ScmStandingRule;
use App\Services\SCM\ScmRules;
use Illuminate\Database\Seeder;

class SCMSettingsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (ScmRules::DEFAULTS as $key => $value) {
            ScmStandingRule::updateOrCreate(['school_year_id' => null, 'key' => $key], ['value' => $value]);
        }

        $roles = [
            ['homeroom_coordinator', 'DIVINE FAITH G. ALMOCERA', 'Homeroom Coordinator'],
            ['registrar', 'MARIFE D. MALLONGA', 'Registrar'],
            ['acid_aa', 'GRETCHEN MAE B. EMPUESTO, PhD', 'Assistant CID Chief for Academic Affairs'],
            ['acid_sa', 'JOHN RIDAN D. DECHUSA', 'Assistant CID Chief for Student Affairs'],
            ['ssd_chief', 'JASMINE S. GUMAPAC', 'SSD Chief'],
            ['cid_chief', 'MICHELLE B. FERNANDO, PhD', 'CID Chief'],
            ['campus_director', 'MELBA C. PATACSIL, PhD', 'Campus Director'],
            ['student_conduct_officer', 'LILY DALE M. SUBLA', 'Student Conduct Officer'],
            ['sco_chair', 'JESSEVIM R. GALEON', 'Student Conduct Committee Chairperson'],
            ['academic_unit_head', '', 'Academic Unit Head'],
        ];
        foreach ($roles as $i => [$key, $name, $title]) {
            ScmSignatory::firstOrCreate(['role_key' => $key], ['display_name' => $name, 'title' => $title, 'sort' => $i]);
        }
    }
}
