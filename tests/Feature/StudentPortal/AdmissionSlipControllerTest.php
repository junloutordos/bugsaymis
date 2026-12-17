<?php

namespace Tests\Feature\StudentPortal;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Student;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipControllerTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
        $this->mock(StudentPushService::class, fn ($m) => $m->shouldIgnoreMissing());
    }

    /** @return array{0: Student, 1: string} student signed in to the portal + the item key of one absence */
    private function portalStudent(string $date = '2026-08-12'): array
    {
        $s = $this->makeStudent();
        DB::table('students')->where('id', $s->id)->update(['pisaysystemID' => 'PS'.$s->id]);
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, $date, 'absent');
        session(['student_pisaysystemID' => 'PS'.$s->id]);

        return [$s, 'homeroom:'.$rec->id];
    }

    public function test_requires_a_student_portal_session(): void
    {
        $this->get(route('student-portal.admission-slips.index'))
            ->assertRedirect(route('student-portal.login'));
    }

    public function test_index_lists_the_items_that_need_a_slip(): void
    {
        [, $key] = $this->portalStudent();

        $this->get(route('student-portal.admission-slips.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('StudentPortal/AdmissionSlips')
                ->where('needs_slip.0.item_key', $key)
                ->where('needs_slip.0.label', 'Absence'));
    }

    public function test_student_can_file_a_request_with_a_base64_attachment(): void
    {
        [$s, $key] = $this->portalStudent();

        $this->postJson(route('student-portal.admission-slips.store'), [
            'item_keys' => [$key],
            'reason' => 'Fever',
            'attachment_type' => 'medical_certificate',
            'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->assertCreated()->assertJsonPath('status', 'pending');

        $req = AdmissionSlipRequest::where('student_id', $s->id)->firstOrFail();
        Storage::disk('s3')->assertExists($req->supporting_document_path);
    }

    public function test_the_same_item_cannot_be_requested_twice(): void
    {
        [, $key] = $this->portalStudent();
        $payload = ['item_keys' => [$key], 'reason' => 'Fever'];

        $this->postJson(route('student-portal.admission-slips.store'), $payload)->assertCreated();
        $this->postJson(route('student-portal.admission-slips.store'), $payload)->assertStatus(422);
    }

    public function test_student_can_cancel_their_pending_request_but_not_someone_elses(): void
    {
        [$s, $key] = $this->portalStudent();
        $mine = $this->postJson(route('student-portal.admission-slips.store'), ['item_keys' => [$key], 'reason' => 'Fever'])->json('id');

        $other = $this->makeStudent();
        $this->enrollInHomeroom($other);
        $theirs = AdmissionSlipRequest::create([
            'student_id' => $other->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'items' => [], 'reason' => 'x', 'status' => 'pending',
        ]);

        $this->deleteJson(route('student-portal.admission-slips.destroy', $theirs->id))->assertNotFound();
        $this->deleteJson(route('student-portal.admission-slips.destroy', $mine))->assertOk();
        $this->assertSame('cancelled', AdmissionSlipRequest::find($mine)->status);
    }

    public function test_attachment_and_slip_pdf_are_private_to_the_owner(): void
    {
        [$s, $key] = $this->portalStudent();
        $this->postJson(route('student-portal.admission-slips.store'), [
            'item_keys' => [$key], 'reason' => 'Fever', 'attachment_type' => 'parent_letter',
            'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->assertCreated();
        $req = AdmissionSlipRequest::where('student_id', $s->id)->firstOrFail();
        $this->get(route('student-portal.admission-slips.document', $req->id))->assertOk();

        $other = $this->makeStudent();
        $this->enrollInHomeroom($other);
        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $other->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'unexcused',
        ], $this->makeRegistrar()->id, $this->term->id);

        $this->get(route('student-portal.admission-slips.pdf', $slip->id))->assertNotFound();

        $otherReq = AdmissionSlipRequest::create([
            'student_id' => $other->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'items' => [], 'reason' => 'x', 'status' => 'pending', 'supporting_document_path' => $req->supporting_document_path,
        ]);
        $this->get(route('student-portal.admission-slips.document', $otherReq->id))->assertNotFound();
    }

    public function test_student_can_file_a_request_with_the_others_attachment_type(): void
    {
        [$s, $key] = $this->portalStudent();

        $this->postJson(route('student-portal.admission-slips.store'), [
            'item_keys' => [$key], 'reason' => 'Special Order attached',
            'attachment_type' => 'bogus',
        ])->assertStatus(422);

        $this->postJson(route('student-portal.admission-slips.store'), [
            'item_keys' => [$key], 'reason' => 'Special Order attached',
            'attachment_type' => 'other', 'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->assertCreated();

        $req = AdmissionSlipRequest::where('student_id', $s->id)->firstOrFail();
        $this->assertSame('other', $req->attachment_type);
        Storage::disk('s3')->assertExists($req->supporting_document_path);
    }
}
