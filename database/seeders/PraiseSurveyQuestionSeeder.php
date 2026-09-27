<?php

namespace Database\Seeders;

use App\Models\PraiseAwardType;
use App\Models\PraiseSurveyQuestion;
use Illuminate\Database\Seeder;

class PraiseSurveyQuestionSeeder extends Seeder
{
    public function run(): void
    {
        $teaching = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->first();
        if ($teaching) {
            $this->seedFor($teaching->criteria->firstWhere('label', 'Teaching Effectiveness'), [
                'Explains lessons clearly',
                'Is well-prepared for class',
                'Is approachable for questions',
                'Gives fair assessments',
                'Manages class time well',
            ], 'student');

            $ethics = $teaching->criteria->firstWhere('label', 'Ethics and Integrity');
            $this->seedFor($ethics, [
                'Treats all students fairly',
                'Is honest and transparent',
                'Respects student rights and dignity',
                'Models ethical behavior',
                'Handles conflicts of interest appropriately',
            ], 'student');
            $this->seedFor($ethics, [
                'Demonstrates integrity in professional dealings',
                'Is honest and transparent with colleagues',
                "Respects colleagues' rights and dignity",
                'Models ethical behavior professionally',
                'Handles conflicts of interest appropriately',
            ], 'teacher_auh');
        }

        $kagadlingan = PraiseAwardType::where('code', 'KAGADLINGAN')->first();
        if ($kagadlingan) {
            $this->seedFor($kagadlingan->criteria->firstWhere('label', 'Relevance to GAD Mandate'), [
                'Activities align with the GAD mandate',
                'Addresses a genuine gender/development need',
                'Is grounded in accurate gender analysis',
                'Involves appropriate stakeholders',
                'Is documented and traceable to a GAD plan',
            ]);
            $this->seedFor($kagadlingan->criteria->firstWhere('label', 'Level of Participation and Collaboration'), [
                'Engages diverse participants',
                'Fosters genuine collaboration across offices/units',
                'Is inclusive of marginalized groups',
                'Sustains stakeholder engagement over time',
                'Is responsive to participant feedback',
            ]);
            $this->seedFor($kagadlingan->criteria->firstWhere('label', 'Sustainability and Institutionalization'), [
                'Is likely to continue beyond the current cycle',
                'Has institutional/policy backing',
                'Has identified resources for continuation',
                'Has been integrated into regular office operations',
                'Has a plan for continued monitoring',
            ]);
        }
    }

    private function seedFor($criterion, array $labels, ?string $audience = null): void
    {
        if (! $criterion) {
            return;
        }

        // $audience distinguishes Ethics' two question sets (student vs teacher_auh) sharing
        // one criterion_id. Idempotency is keyed on (criterion_id, label, audience) so the two
        // sets' near-identical labels never collide with each other.
        foreach ($labels as $index => $label) {
            PraiseSurveyQuestion::firstOrCreate(
                ['criterion_id' => $criterion->id, 'label' => $label, 'audience' => $audience],
                ['sort_order' => $index + 1]
            );
        }
    }
}
