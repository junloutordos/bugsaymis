<?php

namespace Tests\Unit\Rewards;

use App\Models\EmployeeIPCR;
use App\Models\HR\ServiceRecordEntry;
use App\Models\IPCRRatingPeriod;
use App\Models\PraiseAwardType;
use App\Models\User;
use App\Services\Rewards\PraiseQualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseQualificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseQualificationService
    {
        return app(PraiseQualificationService::class);
    }

    private function awardType(array $overrides = []): PraiseAwardType
    {
        return PraiseAwardType::create(array_merge([
            'code' => 'TEST', 'name' => 'Test Award',
            'min_years_employed' => 2, 'min_vs_rating_periods' => 2,
        ], $overrides));
    }

    public function test_years_employed_counts_from_earliest_credited_service_entry(): void
    {
        $user = User::factory()->create();
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYears(3)->toDateString(),
            'position_title' => 'Teacher I', 'credited_as_government_service' => true,
        ]);
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYear()->toDateString(),
            'position_title' => 'Teacher II', 'credited_as_government_service' => true,
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame(3, $result['years_employed']);
        $this->assertTrue($result['years_employed_ok']);
    }

    public function test_uncredited_service_entries_are_excluded(): void
    {
        $user = User::factory()->create();
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYears(10)->toDateString(),
            'position_title' => 'Consultant', 'credited_as_government_service' => false,
        ]);
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYear()->toDateString(),
            'position_title' => 'Teacher I', 'credited_as_government_service' => true,
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame(1, $result['years_employed']);
        $this->assertFalse($result['years_employed_ok']);
    }

    public function test_no_minimum_years_requirement_always_passes(): void
    {
        $user = User::factory()->create();

        $result = $this->service()->evaluate($user, $this->awardType(['min_years_employed' => null]));

        $this->assertTrue($result['years_employed_ok']);
    }

    public function test_vs_rating_ok_requires_both_recent_periods_very_satisfactory_or_better(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);
        $p2 = IPCRRatingPeriod::create(['label' => 'S2 2025', 'year' => 2025, 'semester' => 2]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id, 'rating_period' => $p1->label, 'title' => 'Test IPCR',
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Very Satisfactory',
        ]);
        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p2->id, 'rating_period' => $p2->label, 'title' => 'Test IPCR',
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Outstanding',
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame(['Outstanding', 'Very Satisfactory'], $result['vs_ratings']);
        $this->assertTrue($result['vs_rating_ok']);
    }

    public function test_vs_rating_fails_if_either_recent_period_is_below_very_satisfactory(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);
        $p2 = IPCRRatingPeriod::create(['label' => 'S2 2025', 'year' => 2025, 'semester' => 2]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id, 'rating_period' => $p1->label, 'title' => 'Test IPCR',
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Satisfactory',
        ]);
        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p2->id, 'rating_period' => $p2->label, 'title' => 'Test IPCR',
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Outstanding',
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertFalse($result['vs_rating_ok']);
    }

    public function test_vs_rating_fails_when_fewer_periods_finalized_than_required(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id, 'rating_period' => $p1->label, 'title' => 'Test IPCR',
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Outstanding',
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertCount(1, $result['vs_ratings']);
        $this->assertFalse($result['vs_rating_ok']);
    }

    public function test_unsigned_ipcrs_are_ignored(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id, 'rating_period' => $p1->label, 'title' => 'Test IPCR',
            'status' => 'New Target', 'final_adjectival_rating' => null,
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame([], $result['vs_ratings']);
    }

    public function test_no_minimum_vs_rating_periods_always_passes(): void
    {
        $user = User::factory()->create();

        $result = $this->service()->evaluate($user, $this->awardType(['min_vs_rating_periods' => null]));

        $this->assertTrue($result['vs_rating_ok']);
        $this->assertSame([], $result['vs_ratings']);
    }
}
