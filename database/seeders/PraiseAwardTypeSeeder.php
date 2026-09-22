<?php

namespace Database\Seeders;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use Illuminate\Database\Seeder;

class PraiseAwardTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->definitions() as $definition) {
            $criteria = $definition['criteria'];
            unset($definition['criteria']);

            $type = PraiseAwardType::updateOrCreate(['code' => $definition['code']], $definition);

            $type->criteria()->delete();
            foreach ($criteria as $index => $criterion) {
                PraiseAwardCriterion::create(array_merge($criterion, [
                    'award_type_id' => $type->id,
                    'sort_order' => $index + 1,
                ]));
            }
        }
    }

    private function definitions(): array
    {
        return [
            [
                'code' => 'OUTSTANDING-L1',
                'name' => 'Outstanding Employee Award — Level 1',
                'official_form_no' => 'PRAISE Nomination Form 1',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last Year', 'weight' => 40, 'description' => 'Description of the project/work accomplished, strategies, activities done, problems encountered.'],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 40, 'description' => "Effects of the nominee's work and behavior on colleagues, clients, and supervisors."],
                    ['label' => 'Contribution on Efficiency of Operation', 'weight' => 20, 'description' => "How the nominee's work habits and professionalism promote reliability and operational efficiency."],
                ],
            ],
            [
                'code' => 'OUTSTANDING-L2-NT',
                'name' => 'Outstanding Employee Award — Level 2 (Non-Teaching)',
                'official_form_no' => 'PRAISE Nomination Form 2',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last Year', 'weight' => 20],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 20],
                    ['label' => 'Professional and Personal Competence', 'weight' => 10, 'description' => 'Committee involvement and leadership; training attendance and application of learning.'],
                    ['label' => 'Work Competence', 'weight' => 35, 'description' => 'Technical skills and mastery, productivity and reliability, communication and coordination.'],
                    ['label' => 'Contribution on Efficiency of Operation', 'weight' => 15],
                ],
            ],
            [
                'code' => 'OUTSTANDING-L2-TEACH',
                'name' => 'Outstanding Employee Award — Level 2 (Teaching) / Sinagtala Teaching Excellence Award',
                'official_form_no' => 'PRAISE Nomination Form 3',
                'min_years_employed' => 5,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Instructional Competence', 'weight' => 40, 'description' => 'Effectiveness of teaching methods, innovations in teaching practices, student mentoring and intervention activities.'],
                    ['label' => 'Professional and Personal Qualities', 'weight' => 20, 'description' => 'Commitment to professional development, leadership in curriculum development and academic initiatives, ethics and integrity.'],
                    ['label' => 'Community Involvement and Impact', 'weight' => 20, 'description' => 'Contributions to the PSHS System/Campus, outreach and extension programs, collaborations.'],
                    ['label' => 'Scholarly Work and Achievements', 'weight' => 20, 'description' => 'Contributions to educational and/or STEM/Humanities research, awards and recognition, research and other scholarly work publications.'],
                ],
            ],
            [
                'code' => 'EXEMPLARY-BEHAVIOR',
                'name' => 'Exemplary Behavior Award',
                'official_form_no' => 'PRAISE Nomination Form 5',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Special Commendations', 'weight' => 20, 'description' => 'Performance of service going beyond the call of duty or extraordinary norm/s manifested, per RA 6713.'],
                    ['label' => 'Quality and Consistency of Behavioral Performance', 'weight' => 50],
                    ['label' => 'Impact of Behavioral Performance', 'weight' => 20],
                    ['label' => 'Risk or Temptation Inherent in the Work', 'weight' => 10],
                ],
            ],
            [
                'code' => 'COST-ECONOMY',
                'name' => 'Cost-Economy Measure Award',
                'official_form_no' => 'PRAISE Nomination Form 6',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last Year', 'weight' => 50, 'description' => 'Ideas, suggestions, inventions, discoveries, or performance of functions resulting in savings in man-hours and cost.'],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 50],
                ],
            ],
            [
                'code' => 'EXEMPLARY-NEWLY-HIRED',
                'name' => 'Exemplary Newly Hired Award',
                'official_form_no' => 'PRAISE Nomination Form 9',
                'min_years_employed' => 0,
                'min_vs_rating_periods' => null,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last 2 Semesters', 'weight' => 40],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 40],
                    ['label' => 'Contribution on Efficiency of Operation', 'weight' => 20],
                ],
            ],
            [
                'code' => 'LOYALTY',
                'name' => 'Loyalty Award',
                'scoring_mode' => PraiseAwardType::SCORING_ELIGIBILITY_ONLY,
                'min_years_employed' => 10,
                'requires_clearance' => false,
                'min_evaluators' => 0,
                'campus_incentive_note' => 'Certificate or plaque, per completed years-of-service milestone (10 years, then every 5 years)',
                'criteria' => [],
            ],
            [
                'code' => 'SERVICE',
                'name' => 'Service Award',
                'scoring_mode' => PraiseAwardType::SCORING_ELIGIBILITY_ONLY,
                'requires_clearance' => false,
                'min_evaluators' => 0,
                'campus_incentive_note' => 'Certificate or plaque, for retirees or Campus Directors completing their term',
                'criteria' => [],
            ],
            [
                'code' => 'BEST-ORG-UNIT',
                'name' => 'Best Organizational Unit Award',
                'category' => 'team',
                'requires_clearance' => false,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => "Contribution to the Agency's Performance Targets", 'weight' => 100],
                ],
            ],
            [
                'code' => 'TOP-RATED-TEACHER',
                'name' => 'Top-rated Teacher Award',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Student Evaluation', 'weight' => 50],
                    ['label' => 'Immediate Head Evaluation', 'weight' => 50],
                ],
            ],
        ];
    }
}
