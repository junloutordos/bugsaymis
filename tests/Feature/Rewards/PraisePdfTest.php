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
}
