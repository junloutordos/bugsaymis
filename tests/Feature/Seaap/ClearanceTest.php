<?php

namespace Tests\Feature\Seaap;

use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\StudentClearance\StudentClearanceItem;
use App\Models\StudentClearance\StudentClearancePeriod;
use App\Services\Seaap\PeriodService;
use App\Services\StudentClearance\StudentClearanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesSeaapFixtures;
use Tests\TestCase;

class ClearanceTest extends TestCase
{
    use CreatesSeaapFixtures, RefreshDatabase;

    private function clearanceFor(int $studentId): void
    {
        StudentEnrollment::create(['student_id' => $studentId, 'school_year_id' => $this->sy()->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => '2026-07-06']);
        $period = StudentClearancePeriod::firstOrCreate(
            ['school_year_id' => $this->sy()->id, 'title' => 'Year-end'],
            ['status' => 'open', 'target_grade_levels' => [8], 'created_by' => $this->staff()->id],
        );
        app(StudentClearanceService::class)->generateForPeriod($period, $this->staff());
    }

    private function item(int $studentId, string $code = 'office:ala_club'): StudentClearanceItem
    {
        return StudentClearanceItem::where('requirement_code', $code)
            ->whereHas('clearance', fn ($q) => $q->where('student_id', $studentId))->firstOrFail();
    }

    public function test_opening_holds_the_club_item_and_answering_lifts_it(): void
    {
        $member = $this->member($this->club());
        $this->clearanceFor($member->student_id);
        $this->assertSame('pending', $this->item($member->student_id)->status);
        $canteen = $this->item($member->student_id, 'office:canteen');

        $period = $this->opened();

        $held = $this->item($member->student_id);
        $this->assertSame('hold', $held->status);
        $this->assertStringContainsString('evaluation of ALP adviser', $held->blocker_summary);
        $this->assertSame($canteen->updated_at->toIso8601String(), $canteen->fresh()->updated_at->toIso8601String());

        $this->answer($period, $member);

        $this->assertSame('pending', $this->item($member->student_id)->status);
        $this->assertNull($this->item($member->student_id)->blocker_summary);
    }

    public function test_the_hold_stays_after_closing_and_on_a_later_sync(): void
    {
        $member = $this->member($this->club());
        $period = $this->opened();
        app(PeriodService::class)->close($period, $this->staff());

        $this->clearanceFor($member->student_id);

        $this->assertSame('hold', $this->item($member->student_id)->status);
    }

    public function test_leaving_the_club_lifts_the_hold_on_the_next_roster_update(): void
    {
        $member = $this->member($this->club());
        $this->clearanceFor($member->student_id);
        $period = $this->opened();
        $member->update(['status' => 'withdrawn']);

        app(PeriodService::class)->sync($period);

        $this->assertSame('pending', $this->item($member->student_id)->status);
    }

    public function test_a_student_without_a_club_is_not_held(): void
    {
        $this->member($this->club());
        $outsider = (int) Student::query()->insertGetId(['lastname' => 'Out', 'firstname' => 'Sid', 'pisaysystemID' => 'OUT-1']);
        $this->opened();

        $this->clearanceFor($outsider);

        $this->assertSame('pending', $this->item($outsider)->status);
    }
}
