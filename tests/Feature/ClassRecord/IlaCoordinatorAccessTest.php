<?php

namespace Tests\Feature\ClassRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class IlaCoordinatorAccessTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function ilpRecord(User $teacher, $section)
    {
        $subject = $this->makeSubject();
        $subject->update(['has_ilp' => true]);
        $record = $this->makeRecord($teacher, $section, $subject);
        $this->makeQuarter($record, 1);

        return $record;
    }

    public function test_coordinator_can_read_ila_report_and_data_for_their_section(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $record = $this->ilpRecord($teacher, $section);
        $coordinator = $this->makeGradeCoordinator();

        $this->actingAs($coordinator)->getJson("/api/v1/class-records/{$record->id}/quarters/1/ila")->assertOk();
        $this->actingAs($coordinator)->get("/api/v1/class-records/{$record->id}/quarters/1/ila/pdf")->assertOk();
    }

    public function test_a_sections_own_adviser_cannot_read_the_ila_report(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $record = $this->ilpRecord($teacher, $section);
        $adviser = $this->makeCoordinator($section);

        $this->actingAs($adviser)->getJson("/api/v1/class-records/{$record->id}/quarters/1/ila")->assertForbidden();
    }

    public function test_coordinator_of_another_section_cannot_read_it(): void
    {
        $teacher = User::factory()->create();
        $record = $this->ilpRecord($teacher, $this->makeSection());
        $otherCoordinator = $this->makeCoordinator($this->makeSection());

        $this->actingAs($otherCoordinator)->getJson("/api/v1/class-records/{$record->id}/quarters/1/ila")->assertForbidden();
        $this->actingAs($otherCoordinator)->get("/api/v1/class-records/{$record->id}/quarters/1/ila/pdf")->assertForbidden();
    }

    public function test_coordinator_access_is_read_only(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $record = $this->ilpRecord($teacher, $section);
        $coordinator = $this->makeGradeCoordinator();

        $this->actingAs($coordinator)
            ->postJson("/api/v1/class-records/{$record->id}/quarters/1/ila/dates", ['date' => '2025-09-01'])
            ->assertForbidden();
        $this->actingAs($coordinator)
            ->postJson("/api/v1/class-records/{$record->id}/quarters/1/ila/records", ['records' => []])
            ->assertForbidden();
    }

    public function test_wat_page_lists_ila_reports_for_the_coordinator_only(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $record = $this->ilpRecord($teacher, $section);
        $coordinator = $this->makeGradeCoordinator();

        $this->actingAs($coordinator)->get('/class-records/wat?section='.$section->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('ilaReports', 1)
                ->where('ilaReports.0.class_record_id', $record->id)
                ->has('ilaReports.0.quarters', 1));
    }
}
