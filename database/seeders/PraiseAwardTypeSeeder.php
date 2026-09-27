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
                    ['label' => 'Teaching Effectiveness', 'weight' => 15, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'manual_entry',
                        'participation_rule' => ['type' => 'percentage', 'value' => 10],
                    ]],
                    ['label' => 'Teaching Innovations', 'weight' => 15, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Student Mentoring', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Ethics and Integrity', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry',
                    ]],
                    ['label' => 'Leadership', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Professional Development', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Outreach and Extension', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Community Involvement', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Contributions to PSHS/Campus', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Community Involvement', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Level of Education', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'point_lookup', 'entry_mode' => 'manual_entry',
                    ]],
                    ['label' => 'Research Engagement', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Published Research', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Awards and Recognition', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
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
            [
                'code' => 'STI-PATENTS',
                'name' => 'STI Patents, Utility Models, and Industrial Designs Award',
                'official_form_no' => 'PRAISE Nomination Form 7 (Part I)',
                'min_years_employed' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significance and Novelty of the Invention', 'weight' => 50],
                    ['label' => 'Impact and Practical Application', 'weight' => 50],
                ],
            ],
            [
                'code' => 'STI-INNOVATIONS',
                'name' => 'STI Innovations Award',
                'official_form_no' => 'PRAISE Nomination Form 7 (Part II)',
                'min_years_employed' => 2,
                'min_evaluators' => 5,
                'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Innovativeness and Originality', 'weight' => 40],
                    ['label' => 'Efficiency and Cost-effectiveness', 'weight' => 25],
                    ['label' => 'Applicability and Sustainability of Use', 'weight' => 20],
                    ['label' => 'Extent of Adoption/Utilization', 'weight' => 15],
                ],
            ],
            [
                'code' => 'PUBLICATION',
                'name' => 'Publication Award',
                'official_form_no' => 'PRAISE Nomination Form 7 (Part III)',
                'min_years_employed' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Quality and Rigor of Research', 'weight' => 50],
                    ['label' => 'Relevance and Impact of Publication', 'weight' => 50],
                ],
            ],
            [
                'code' => 'RESEARCH-IMPACT',
                'name' => 'Sinagtala Research Impact Award',
                'official_form_no' => 'PRAISE Nomination Form 8 (Part I)',
                'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
                'min_years_employed' => 2,
                'min_evaluators' => 0,
                'classification_rule' => [
                    'field' => 'h_index',
                    'bands' => [
                        ['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher'],
                        ['min' => 4, 'max' => 9, 'label' => 'Established Researcher'],
                        ['min' => 10, 'max' => null, 'label' => 'Distinguished Researcher'],
                    ],
                ],
                'campus_incentive_note' => 'Certificate or plaque, tiered by classification',
                'criteria' => [],
            ],
            [
                'code' => 'COMMUNITY-IMPACT',
                'name' => 'Sinagtala Community Impact Award',
                'official_form_no' => 'PRAISE Nomination Form 8 (Part II)',
                'min_years_employed' => 2,
                'min_evaluators' => 3,
                'rater_composition' => ['community_impact_rater' => 3],
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Impact and Sustainability', 'weight' => 44.44],
                    ['label' => 'Collaboration and Resource Efficiency', 'weight' => 22.22],
                    ['label' => 'Scope, Duration, and Alignment', 'weight' => 16.67],
                    ['label' => 'Ethical Standards', 'weight' => 16.67],
                ],
            ],
            [
                'code' => 'KAGADLINGAN',
                'name' => 'KaGADlingan Award',
                'official_form_no' => 'PRAISE Nomination Form 12',
                'min_years_employed' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sub_criteria' => [
                        'entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents'],
                    ]],
                    ['label' => 'Effectiveness of Implementation', 'weight' => 25],
                    ['label' => 'Level of Participation and Collaboration', 'weight' => 20, 'sub_criteria' => [
                        'entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents'],
                    ]],
                    ['label' => 'Sustainability and Institutionalization', 'weight' => 25, 'sub_criteria' => [
                        'entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents'],
                    ]],
                ],
            ],
        ];
    }
}
