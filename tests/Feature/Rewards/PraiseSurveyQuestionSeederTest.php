<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use Database\Seeders\PraiseAwardTypeSeeder;
use Database\Seeders\PraiseSurveyQuestionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseSurveyQuestionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_five_questions_for_each_survey_collected_criterion(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseSurveyQuestionSeeder())->run();

        $teaching = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $teachingEffectiveness = $teaching->criteria->firstWhere('label', 'Teaching Effectiveness');
        $ethics = $teaching->criteria->firstWhere('label', 'Ethics and Integrity');

        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $teachingEffectiveness->id)->count());

        $kagadlingan = PraiseAwardType::where('code', 'KAGADLINGAN')->firstOrFail();
        foreach ($kagadlingan->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry') as $criterion) {
            $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $criterion->id)->count());
        }

        // Ethics has two question sets tagged separately for student vs teacher_auh (10 total, not 5).
        $this->assertSame(10, \App\Models\PraiseSurveyQuestion::where('criterion_id', $ethics->id)->count());
        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $ethics->id)->where('audience', 'student')->count());
        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $ethics->id)->where('audience', 'teacher_auh')->count());
    }

    public function test_seeder_is_idempotent(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseSurveyQuestionSeeder())->run();
        (new PraiseSurveyQuestionSeeder())->run();

        $teaching = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $teachingEffectiveness = $teaching->criteria->firstWhere('label', 'Teaching Effectiveness');

        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $teachingEffectiveness->id)->count());
    }
}
