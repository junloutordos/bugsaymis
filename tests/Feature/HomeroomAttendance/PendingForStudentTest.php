<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class PendingForStudentTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
    }

    public function test_returns_only_this_students_items_with_item_keys(): void
    {
        $a = $this->makeStudent();
        $b = $this->makeStudent();
        $this->enrollInHomeroom($a);
        $this->enrollInHomeroom($b);
        $recA = $this->makeHomeroomRecord($a, '2026-08-12', 'absent');
        $this->makeHomeroomRecord($b, '2026-08-12', 'tardy');

        $items = app(AdmissionSlipService::class)->pendingForStudent($a->id);

        $this->assertCount(1, $items);
        $this->assertSame('homeroom:'.$recA->id, $items[0]['item_key']);
        $this->assertSame('absence', $items[0]['infraction_type']);
        $this->assertNull($items[0]['request_status']);
    }

    public function test_pending_for_section_also_carries_item_key(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $item = app(AdmissionSlipService::class)->pending($this->section->id)->first();

        $this->assertSame('homeroom:'.$rec->id, $item['item_key']);
    }

    public function test_teacher_marked_cut_class_in_a_synthetic_section_is_included(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $sci = $this->makeSection('SCI-'.uniqid());
        $car = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);

        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);

        $this->assertCount(1, $items);
        $this->assertSame('subject_cutting:'.$car->id, $items[0]['item_key']);
        $this->assertSame('cut_class', $items[0]['infraction_type']);
        // The section-wide Registrar queue sees it too, attributed to the student's home section.
        $section = app(AdmissionSlipService::class)->pending($this->section->id);
        $this->assertCount(1, $section);
        $this->assertSame($this->section->id, $section[0]['section_id']);
    }

    public function test_suspected_cutting_is_included(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $this->makeHomeroomRecord($s, '2026-08-14', 'present');
        $this->makeCutClass($s, '2026-08-14', 'absent');

        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);

        $this->assertSame(['cutting_suspected'], $items->pluck('infraction_type')->all());
    }

    public function test_suspected_cutting_on_an_activity_day_is_not_offered_but_the_next_day_is(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        foreach (['2026-08-14', '2026-08-17'] as $date) {
            $this->makeHomeroomRecord($s, $date, 'present');
            $this->makeCutClass($s, $date, 'absent');
        }
        AttendanceCutExemption::create(['date' => '2026-08-14', 'grade_level' => null, 'reason' => 'Activity day', 'created_by' => User::factory()->create()->id]);

        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);

        $this->assertSame(['2026-08-17'], $items->map(fn ($i) => substr((string) $i['date'], 0, 10))->all());
    }

    public function test_resolved_items_are_excluded(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $rec->update(['excused_status' => 'excused']);

        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));
    }

    public function test_items_covered_by_a_pending_request_are_flagged(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        AdmissionSlipRequest::create([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'items' => [['type' => 'homeroom', 'reference_id' => $rec->id, 'date' => '2026-08-12', 'infraction_type' => 'absence']],
            'reason' => 'Fever',
        ]);

        $this->assertSame('pending', app(AdmissionSlipService::class)->pendingForStudent($s->id)[0]['request_status']);
    }

    public function test_unenrolled_student_or_missing_school_year_yields_empty(): void
    {
        $s = $this->makeStudent();
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));

        $this->enrollInHomeroom($s);
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $this->sy->update(['is_current' => false]);
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));
    }
}
