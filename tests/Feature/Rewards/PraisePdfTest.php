<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\User;
use App\Services\Rewards\PraisePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PraisePdfTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraisePdfService
    {
        return app(PraisePdfService::class);
    }

    public function test_generates_and_stores_a_pdf_for_a_scored_nomination(): void
    {
        Storage::fake('s3');

        $nominee = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award', 'official_form_no' => 'Nomination Form 1']);
        $criterion = $type->criteria()->create(['label' => 'Achievement', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [$criterion->id => 'Did excellent work all year.'],
            'status' => PraiseNomination::STATUS_APPROVED,
        ]);
        PraiseCriterionScore::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id,
            'rater_id' => User::factory()->create()->id, 'score' => 92,
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
        $this->assertStringStartsWith('%PDF', Storage::disk('s3')->get($path));
        $this->assertSame($path, $nomination->fresh()->pdf_path);
    }

    public function test_generates_a_pdf_for_a_team_nomination_with_no_nominee(): void
    {
        Storage::fake('s3');

        $type = PraiseAwardType::create(['code' => 'TEAM', 'name' => 'Best Unit', 'category' => 'team']);
        $criterion = $type->criteria()->create(['label' => 'Contribution', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'team_members' => ['Registrar Office'],
            'narrative_fields' => [$criterion->id => 'Great teamwork.'],
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
    }

    public function test_generates_a_pdf_for_an_eligibility_only_nomination_with_no_criteria(): void
    {
        Storage::fake('s3');

        $nominee = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'LOYALTY-TEST', 'name' => 'Loyalty', 'scoring_mode' => 'eligibility_only']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id,
            'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
    }

    public function test_pdf_view_renders_classification_result_for_a_classification_award(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'RI-PDF-TEST', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 4, 'max' => 9, 'label' => 'Established Researcher']]],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id,
            'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'extra_fields' => ['h_index' => 6],
            'qualification_snapshot' => ['classification_tier' => 'Established Researcher', 'classification_value' => 6],
        ])->fresh(['awardType.criteria', 'nominee', 'nominator']);

        $html = view('rewards.praise.pdf', ['nomination' => $nomination, 'criterionAverages' => [], 'weightedTotal' => 0])->render();

        $this->assertStringContainsString('Established Researcher', $html);
    }

    public function test_pdf_view_renders_community_impact_project_data(): void
    {
        // Code must be the exact canonical 'COMMUNITY-IMPACT' -- pdf.blade.php selects the
        // extra-fields partial by award code, not by scoring_mode or shape.
        $type = PraiseAwardType::create(['code' => 'COMMUNITY-IMPACT', 'name' => 'Community Impact']);
        $criterion = $type->criteria()->create(['label' => 'Impact and Sustainability', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [$criterion->id => 'Great project.'],
            'extra_fields' => [
                'project_title' => 'Community Reading Program',
                'project_leader' => ['name' => 'Juan Dela Cruz', 'role' => 'Lead'],
            ],
        ])->fresh(['awardType.criteria', 'nominee', 'nominator']);

        $html = view('rewards.praise.pdf', ['nomination' => $nomination, 'criterionAverages' => [], 'weightedTotal' => 0])->render();

        $this->assertStringContainsString('Community Reading Program', $html);
        $this->assertStringContainsString('Juan Dela Cruz', $html);
    }

    public function test_generates_a_pdf_for_a_classification_award_without_error(): void
    {
        Storage::fake('s3');

        $type = PraiseAwardType::create(['code' => 'RI-PDF-TEST2', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id,
            'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'extra_fields' => ['h_index' => 6],
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
    }
}
