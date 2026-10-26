<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\DigitalSignature;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\Office;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/** The Registrar's digital signature must reach the printed slip: signed as it is issued, or queued for signing later. */
class AdmissionSlipSignAtIssueTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');

        $this->registrar = $this->makeRegistrar();
        $key = 'signatures/registrar.png';
        Storage::disk('s3')->put($key, base64_decode(self::PNG));
        $this->registrar->forceFill(['electronic_signature' => $key, 'signature_pin' => Hash::make('123456')])->save();
        Office::create(['name' => 'Registrar Unit', 'unit_head' => $this->registrar->id]);
    }

    private function payload(Student $student, array $extra = []): array
    {
        return $extra + [
            'student_id' => $student->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'excused',
        ];
    }

    private function student(): Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        return $s;
    }

    private function printedSignatureCount(AdmissionSlip $slip): int
    {
        return substr_count(app(AdmissionSlipPdfService::class)->renderHtml($slip->fresh()), 'alt="Signature"');
    }

    public function test_issuing_with_sign_now_signs_the_slip_and_the_print_shows_the_signature(): void
    {
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.store'), $this->payload($this->student(), ['sign_now' => true, 'pin' => '123456']))
            ->assertRedirect();

        $slip = AdmissionSlip::sole();
        $sig = DigitalSignature::sole();
        $this->assertSame($this->registrar->id, $sig->signer_id);
        $this->assertSame($slip->id, $sig->signable_id);
        $this->assertSame(1, $this->printedSignatureCount($slip));
    }

    public function test_a_wrong_pin_refuses_before_anything_is_issued(): void
    {
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.store'), $this->payload($this->student(), ['sign_now' => true, 'pin' => '000000']))
            ->assertStatus(422)->assertJsonValidationErrors('pin');

        $this->assertSame(0, AdmissionSlip::count());
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_only_the_registrar_unit_head_can_sign_at_issue(): void
    {
        $other = $this->makeRegistrar();
        $other->forceFill(['electronic_signature' => 'signatures/registrar.png', 'signature_pin' => Hash::make('123456')])->save();

        $this->actingAs($other)
            ->postJson(route('homeroom-attendance.admission-slips.store'), $this->payload($this->student(), ['sign_now' => true, 'pin' => '123456']))
            ->assertStatus(422)->assertJsonValidationErrors('sign_now');

        $this->assertSame(0, AdmissionSlip::count());
    }

    public function test_issuing_without_sign_now_leaves_the_slip_awaiting_the_registrar(): void
    {
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.store'), $this->payload($this->student()))
            ->assertRedirect();

        $slip = AdmissionSlip::sole();
        $this->assertSame(0, DigitalSignature::count());
        $this->assertSame(0, $this->printedSignatureCount($slip));

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertInertia(fn ($p) => $p->where('issued.0.registrar_signature', 'awaiting')->where('issued.0.can_sign', true)
                ->where('registrarSigner.isMe', true)->where('registrarSigner.hasPin', true));

        // The Sign button on the Issued list uses the same endpoint as For Signatures.
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$slip->id], 'pin' => '123456'])->assertOk();

        $this->assertSame(1, $this->printedSignatureCount($slip));
        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertInertia(fn ($p) => $p->where('issued.0.registrar_signature', 'signed')->where('issued.0.can_sign', false));
    }

    public function test_approving_a_student_request_with_sign_now_signs_every_issued_slip(): void
    {
        $s = $this->student();
        $req = app(AdmissionSlipRequestService::class)->submit($s->id, ['homeroom:'.\App\Models\HomeroomAttendance\AttendanceRecord::sole()->id], 'Fever', null, null);

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused', 'sign_now' => true, 'pin' => '123456'])
            ->assertRedirect();

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertSame(1, DigitalSignature::count());
        $this->assertSame(1, $this->printedSignatureCount(AdmissionSlip::sole()));
    }

    public function test_approving_with_a_wrong_pin_leaves_the_request_pending(): void
    {
        $s = $this->student();
        $req = app(AdmissionSlipRequestService::class)->submit($s->id, ['homeroom:'.\App\Models\HomeroomAttendance\AttendanceRecord::sole()->id], 'Fever', null, null);

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused', 'sign_now' => true, 'pin' => '000000'])
            ->assertSessionHasErrors('pin');

        $this->assertSame('pending', $req->fresh()->status);
        $this->assertSame(0, AdmissionSlip::count());
    }

    public function test_backfill_queues_legacy_slips_for_the_registrar_and_is_a_dry_run_by_default(): void
    {
        $s = $this->student();
        $slip = AdmissionSlip::create([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'excused', 'offense_count' => 1,
            'issued_by' => $this->registrar->id, 'issued_at' => now(),
        ]);
        $this->assertNull($slip->signer_ids);

        $this->artisan('admission-slips:backfill-signers')->assertSuccessful();
        $this->assertNull($slip->fresh()->signer_ids);

        $this->artisan('admission-slips:backfill-signers', ['--apply' => true])->assertSuccessful();
        $slip = $slip->fresh();
        $this->assertSame([$this->registrar->id], $slip->signer_ids);
        $this->assertSame(['registrar'], $slip->signers[0]['roles']);
        $this->assertContains($this->registrar->id, $slip->notified_user_ids);

        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$slip->id], 'pin' => '123456'])
            ->assertOk()->assertJson(['signed' => [$slip->id]]);
        $this->assertSame(1, $this->printedSignatureCount($slip));
    }

    public function test_a_legacy_slip_is_flagged_on_the_issued_list(): void
    {
        $s = $this->student();
        AdmissionSlip::create([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'excused', 'offense_count' => 1,
            'issued_by' => $this->registrar->id, 'issued_at' => now(),
        ]);

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertInertia(fn ($p) => $p->where('issued.0.registrar_signature', 'legacy')->where('issued.0.can_sign', false));
    }
}
