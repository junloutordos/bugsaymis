<?php

namespace Tests\Feature\StudentAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\StudentAttendance\ParentContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipApiTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const BASE = '/api/mobile/student/portal/admission-slips';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function actingStudent(): \App\Models\Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        Sanctum::actingAs($s, ['*']);

        return $s;
    }

    public function test_index_lists_needs_slip_items_and_badge(): void
    {
        $s = $this->actingStudent();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $this->makeHomeroomRecord($s, '2026-08-11', 'present');
        $this->makeCutClass($s, '2026-08-11', 'absent'); // suspected cutting

        $json = $this->getJson(self::BASE)->assertOk()->json();

        $this->assertSame(2, $json['badge']);
        $labels = collect($json['needs_slip'])->pluck('label')->all();
        $this->assertContains('Absence', $labels);
        $this->assertContains('Cut Class — for verification', $labels);
        $this->assertArrayNotHasKey('reference_id', $json['needs_slip'][0]);
        $this->assertArrayNotHasKey('student_id', $json['needs_slip'][0]);
    }

    public function test_student_never_sees_another_students_data(): void
    {
        $other = $this->makeStudent();
        $this->enrollInHomeroom($other);
        $this->makeHomeroomRecord($other, '2026-08-12', 'absent');
        $this->actingStudent();

        $this->getJson(self::BASE)->assertOk()->assertJsonPath('badge', 0);
    }

    public function test_parent_token_is_forbidden(): void
    {
        $parent = ParentContact::create(['name' => 'Parent', 'email' => 'p@example.com', 'status' => 'active']);
        Sanctum::actingAs($parent, ['*']);

        $this->getJson(self::BASE)->assertForbidden();
        $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:1'], 'reason' => 'x'])->assertForbidden();
    }

    public function test_store_creates_request_with_base64_document_and_flags_item(): void
    {
        $s = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->postJson(self::BASE.'/requests', [
            'item_keys' => ['homeroom:'.$rec->id], 'reason' => 'Fever',
            'attachment_type' => 'medical_certificate', 'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('has_document', true);

        $json = $this->getJson(self::BASE)->json();
        $this->assertSame('pending', $json['needs_slip'][0]['request_status']);
        $this->assertSame(0, $json['badge']);
        $this->assertCount(1, $json['requests']);
    }

    public function test_store_validation_errors(): void
    {
        $s = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->postJson(self::BASE.'/requests', ['item_keys' => [], 'reason' => ''])->assertStatus(422);
        $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x', 'attachment_type' => 'bogus'])->assertStatus(422);
        $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x', 'document_base64' => 'data:text/html;base64,'.base64_encode('<b>x</b>')])->assertStatus(422);
        $this->assertSame(0, AdmissionSlipRequest::count());
    }

    public function test_cancel_only_own_request(): void
    {
        $owner = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($owner, '2026-08-12', 'absent');
        $id = $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x'])->json('id');

        $stranger = $this->makeStudent();
        Sanctum::actingAs($stranger, ['*']);
        $this->deleteJson(self::BASE.'/requests/'.$id)->assertNotFound();

        Sanctum::actingAs($owner, ['*']);
        $this->deleteJson(self::BASE.'/requests/'.$id)->assertOk();
        $this->assertSame('cancelled', AdmissionSlipRequest::find($id)->status);
    }

    public function test_request_document_and_slip_pdf_are_owner_only(): void
    {
        $owner = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($owner, '2026-08-12', 'absent');
        $id = $this->postJson(self::BASE.'/requests', [
            'item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x', 'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->json('id');
        $slip = AdmissionSlip::create([
            'student_id' => $owner->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'excused',
            'issued_by' => \App\Models\User::factory()->create()->id, 'issued_at' => now(),
        ]);

        $this->get(self::BASE."/requests/{$id}/document")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(self::BASE."/{$slip->id}/pdf")->assertOk();

        Sanctum::actingAs($this->makeStudent(), ['*']);
        $this->get(self::BASE."/requests/{$id}/document")->assertNotFound();
        $this->get(self::BASE."/{$slip->id}/pdf")->assertNotFound();
    }

    public function test_dashboard_carries_badge(): void
    {
        $s = $this->actingStudent();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->getJson('/api/mobile/student/portal/dashboard')->assertOk()->assertJsonPath('admission_slip_badge', 1);
    }

    public function test_store_accepts_the_others_attachment_type(): void
    {
        $s = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->postJson(self::BASE.'/requests', [
            'item_keys' => ['homeroom:'.$rec->id], 'reason' => 'Clinic slip',
            'attachment_type' => 'other', 'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->assertCreated()->assertJsonPath('has_document', true);

        $this->assertSame('other', AdmissionSlipRequest::firstOrFail()->attachment_type);
    }
}
