<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestWebTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function pendingRequest(): array
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

        return [$s, app(AdmissionSlipRequestService::class)->submit($s->id, ['homeroom:'.$rec->id], 'Fever', 'medical_certificate', 'data:image/png;base64,'.$png)];
    }

    public function test_index_exposes_pending_requests_for_the_section(): void
    {
        [, $req] = $this->pendingRequest();

        $this->actingAs($this->makeRegistrar())
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('requests', 1)->where('requests.0.id', $req->id));
    }

    public function test_registrar_can_approve_and_reject(): void
    {
        [, $req] = $this->pendingRequest();
        $registrar = $this->makeRegistrar();

        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused'])
            ->assertRedirect();

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertSame(1, AdmissionSlip::count());

        [, $req2] = $this->pendingRequest();
        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.reject', $req2), ['note' => ''])
            ->assertSessionHasErrors('note');
        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.reject', $req2), ['note' => 'Need certificate'])
            ->assertRedirect();
        $this->assertSame('rejected', $req2->fresh()->status);
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        [, $req] = $this->pendingRequest();
        $plain = User::factory()->create();

        $this->actingAs($plain)->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused'])->assertForbidden();
        $this->actingAs($plain)->get(route('homeroom-attendance.admission-slip-requests.document', $req))->assertForbidden();
    }

    public function test_document_downloads_with_safe_headers(): void
    {
        [, $req] = $this->pendingRequest();

        $this->actingAs($this->makeRegistrar())
            ->get(route('homeroom-attendance.admission-slip-requests.document', $req))
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'image/png');
    }

    public function test_registrar_can_approve_a_request_as_the_others_attachment_type(): void
    {
        [, $req] = $this->pendingRequest();
        $registrar = $this->makeRegistrar();

        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused', 'attachment_type' => 'bogus'])
            ->assertSessionHasErrors('attachment_type');

        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused', 'attachment_type' => 'other'])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('other', AdmissionSlip::firstOrFail()->attachment_type);
    }
}
