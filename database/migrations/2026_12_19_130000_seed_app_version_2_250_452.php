<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * iHEAT: the DOST Hazard Exposure Assessment Tool, self-assessed in Atlas and reviewed by the Hazard Allowance Committee.
 *
 * xx = 248 (prior, from 2.248.448) + 2 new features = 250.
 * yyy = 448 (prior) + 2 features + 2 fixes + 0 improvements = 452.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.250.452')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.250.452',
            'date' => '2026-12-19',
            'remarks' => 'iHEAT: answer the DOST hazard exposure assessment in Atlas, follow it until the committee approves, and see your final result.',
            'changes' => json_encode([
                'features' => [
                    'iHEAT self-assessment for Plantilla employees: answer the DOST Hazard Exposure Assessment Tool in five short sections, with an example for every choice. Your answers save as you go, and you can follow the assessment from Submitted to Under review to Approved, with the committee’s comments if it is returned. Your result is an index from 1 to 5: above 3.00 is High Risk. Hazard pay itself still follows DOST’s final certification',
                    'iHEAT review and reports for the Hazard Allowance Committee and HR: the committee reviews each assessment beside the rubric wording, can comment on or adjust a score with a reason, and approves, returns or declines it. HR opens assessment cycles, keeps the rubric, and prints the final result of each employee and the roster by division as PDF or Excel',
                ],
                'fixes' => [
                    'A club officer whose position was typed with a small spelling mistake (for example "Tresurer") was left out of the ALP financial report. The Treasurer and President are now found even with a typo, and the report says so when no Treasurer is set',
                    'The student-evaluation score in an IPCR no longer changes after the IPCR has been rated',
                ],
                'improvements' => [],
            ]),
            'highlights' => json_encode([
                [
                    'type' => 'image',
                    'title' => 'Answer your hazard assessment in five short steps',
                    'body' => 'iHEAT asks about your work, your work place, how serious harm could be, your safety controls and any special deployments. Every choice has an example, and your answers save as you go. For Plantilla employees. (Sample data shown.)',
                    'image' => 'whats-new/2.250.452/employee-wizard.webp',
                    'alt' => 'The iHEAT wizard on the workplace hazards step, with a one to five scale for each type of hazard and a summary of answers so far',
                    'route' => 'iheat.index',
                ],
                [
                    'type' => 'image',
                    'title' => 'Follow it until your final result',
                    'body' => 'See where your assessment is, read the committee’s comments if it is returned, and get your final score with the PDF once it is approved. Hazard pay still follows DOST’s final certification. (Sample data shown.)',
                    'image' => 'whats-new/2.250.452/final-result.webp',
                    'alt' => 'An approved iHEAT assessment with a four-step tracker, a final score of 3.60 marked High Risk, and the declared and final score for each component',
                    'route' => 'iheat.index',
                ],
                [
                    'type' => 'image',
                    'title' => 'Committee review in one screen',
                    'body' => 'Members read each answer beside the rubric wording, comment on any component, adjust a score with a reason, and approve, return or decline. Approval needs every reviewer. (Sample data shown.)',
                    'image' => 'whats-new/2.250.452/committee-review.webp',
                    'alt' => 'The committee review page showing each component with the declared and final score, the result, sign-offs and the approve, return and decline buttons',
                ],
                [
                    'type' => 'image',
                    'title' => 'Roster and final results, ready to print',
                    'body' => 'HR sees totals by division, with approved results counted and the rest listed as not yet final. Download the roster as PDF or Excel, or each employee’s final result as a PDF. (Sample data shown.)',
                    'image' => 'whats-new/2.250.452/roster-reports.webp',
                    'alt' => 'The iHEAT reports page with four totals and a table of employees by division with their scores, index and result',
                    'permission' => 'iheat.manage',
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
        DB::table('app_versions')->where('version', '2.250.452')->delete();
        DB::table('app_versions')->where('version', '2.248.448')->update(['is_current' => true]);
    }
};
