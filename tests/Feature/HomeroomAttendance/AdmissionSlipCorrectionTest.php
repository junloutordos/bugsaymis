<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\DigitalSignature;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Office;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\AdmissionSlipSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/** The Registrar can correct or void an ISSUED Class Admission Slip. */
class AdmissionSlipCorrectionTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $registrar;
    private User $nurse;
    private AttendanceRecord $record;
    private AdmissionSlip $slip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');

        $this->registrar = $this->makeRegistrar();
        Storage::disk('s3')->put('signatures/registrar.png', base64_decode(self::PNG));
        $this->registrar->forceFill(['electronic_signature' => 'signatures/registrar.png', 'signature_pin' => Hash::make('123456')])->save();
        Office::create(['name' => 'Registrar Unit', 'unit_head' => $this->registrar->id]);

        $this->nurse = User::factory()->create();
        Office::create(['name' => 'Health Services Unit', 'unit_head' => $this->nurse->id]);

        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);
        $this->record = $this->makeHomeroomRecord($student, '2026-08-12', 'absent');

        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.store'), [
                'student_id' => $student->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
                'infraction_type' => 'absence', 'excused_status' => 'excused', 'offense_count' => 1,
            ])->assertRedirect();

        $this->slip = AdmissionSlip::sole();
    }

    private function sign(): void
    {
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$this->slip->id], 'pin' => '123456'])
            ->assertOk();
    }

    private function correct(array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->registrar)
            ->patchJson(route('homeroom-attendance.admission-slips.update', $this->slip), $payload + [
                'excused_status' => 'excused',
                'correction_reason' => 'Corrected after checking the documents',
            ]);
    }

    public function test_changing_the_determination_updates_the_slip_and_its_attendance_rows(): void
    {
        $this->assertSame('excused', $this->record->fresh()->excused_status);

        $this->correct(['excused_status' => 'unexcused', 'unexcused_reason' => 'late_filing'])->assertOk();

        $slip = $this->slip->fresh();
        $this->assertSame('unexcused', $slip->excused_status);
        $this->assertSame('late_filing', $slip->unexcused_reason);
        $this->assertNotNull($slip->corrected_at);
        $this->assertSame($this->registrar->id, $slip->corrected_by);
        $this->assertSame('unexcused', $this->record->fresh()->excused_status, 'Reports read the attendance row, so it must follow the slip.');

        $correction = $slip->corrections()->sole();
        $this->assertSame('correct', $correction->action);
        $this->assertSame('Corrected after checking the documents', $correction->reason);
        $this->assertSame('excused', $correction->changes['fields']['excused_status']['from']);
        $this->assertSame('unexcused', $correction->changes['fields']['excused_status']['to']);
        $this->assertSame(1, $correction->changes['attendance_rows_updated']);
    }

    public function test_a_material_correction_invalidates_signatures_and_requeues_the_signers(): void
    {
        $this->sign();
        $this->assertSame(1, DigitalSignature::count());
        $signing = app(AdmissionSlipSigningService::class);
        $this->assertCount(0, $signing->queueFor($this->registrar->id)['pending']);
        $before = $this->nurse->notifications()->count();

        $this->correct(['offense_count' => 3])->assertOk();

        $this->assertSame(0, DigitalSignature::count());
        $this->assertCount(1, $signing->queueFor($this->registrar->id)['pending']);
        $this->assertSame(1, $signing->pendingCount($this->registrar->id));
        $this->assertSame($before + 1, $this->nurse->notifications()->count(), 'A signer is told the slip was corrected and needs a new signature.');
    }

    public function test_a_non_material_correction_keeps_the_signatures(): void
    {
        $this->sign();

        $this->correct(['reason' => 'EA - DSPC Training', 'attachment_type' => 'parent_letter'])->assertOk();

        $this->assertSame(1, DigitalSignature::count());
        $this->assertSame('EA - DSPC Training', $this->slip->fresh()->reason);
        $this->assertSame('parent_letter', $this->slip->fresh()->attachment_type);
    }

    public function test_the_registrar_head_can_sign_again_as_part_of_the_correction(): void
    {
        $this->sign();

        $this->correct(['offense_count' => 2, 'sign_now' => true, 'pin' => '123456'])->assertOk();

        $this->assertSame(1, DigitalSignature::count());
        $this->assertSame($this->registrar->id, DigitalSignature::sole()->signer_id);
    }

    public function test_a_wrong_pin_refuses_the_whole_correction(): void
    {
        $this->correct(['offense_count' => 2, 'sign_now' => true, 'pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');

        $this->assertNull($this->slip->fresh()->corrected_at);
        $this->assertSame(1, $this->slip->fresh()->offense_count);
    }

    public function test_a_reason_for_the_correction_is_required_and_a_no_op_is_refused(): void
    {
        $this->correct(['offense_count' => 2, 'correction_reason' => 'short'])->assertStatus(422)->assertJsonValidationErrors('correction_reason');
        $this->correct(['excused_status' => 'unexcused'])->assertStatus(422)->assertJsonValidationErrors('unexcused_reason');
        $this->correct([])->assertStatus(422);

        $this->assertNull($this->slip->fresh()->corrected_at);
        $this->assertSame(0, $this->slip->corrections()->count());
    }

    public function test_student_section_date_and_type_cannot_be_changed(): void
    {
        $this->correct(['offense_count' => 2, 'infraction_date' => '2026-09-01', 'infraction_type' => 'tardy', 'student_id' => 999, 'section_id' => 999])
            ->assertOk();

        $slip = $this->slip->fresh();
        $this->assertSame('2026-08-12', $slip->infraction_date->toDateString());
        $this->assertSame('absence', $slip->infraction_type);
        $this->assertSame($this->section->id, $slip->section_id);
        $this->assertSame(2, $slip->offense_count);
    }

    public function test_the_supporting_document_can_be_replaced_and_removed(): void
    {
        $this->correct(['document_base64' => 'data:image/png;base64,'.self::PNG])->assertOk();
        $path = $this->slip->fresh()->supporting_document_path;
        $this->assertNotNull($path);
        Storage::disk('s3')->assertExists($path);

        $this->correct(['remove_document' => true])->assertOk();
        $this->assertNull($this->slip->fresh()->supporting_document_path);
    }

    public function test_only_the_registrar_can_correct_or_void(): void
    {
        $stranger = User::factory()->create();

        $this->correct(['offense_count' => 2], $stranger)->assertForbidden();
        $this->actingAs($stranger)
            ->postJson(route('homeroom-attendance.admission-slips.void', $this->slip), ['reason' => 'Trying to void it'])
            ->assertForbidden();

        $this->assertNull($this->slip->fresh()->corrected_at);
        $this->assertNull($this->slip->fresh()->voided_at);
    }

    public function test_the_printed_slip_shows_when_it_was_corrected(): void
    {
        $pdf = app(AdmissionSlipPdfService::class);
        $this->assertStringNotContainsString('Corrected:', $pdf->renderHtml($this->slip->fresh()));

        $this->correct(['offense_count' => 2])->assertOk();

        $this->assertStringContainsString('Corrected:', $pdf->renderHtml($this->slip->fresh()));
    }

    public function test_voiding_returns_the_items_to_pending_and_hides_the_slip(): void
    {
        $this->sign();
        $student = Student::find($this->slip->student_id);
        $before = $this->nurse->notifications()->count();

        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.void', $this->slip), ['reason' => 'Issued to the wrong date'])
            ->assertOk();

        $record = $this->record->fresh();
        $this->assertSame('n_a', $record->excused_status);
        $this->assertNull($record->admission_slip_id);

        $this->assertSame(0, AdmissionSlip::count(), 'A voided slip disappears from every query.');
        $voided = AdmissionSlip::withoutGlobalScope('notVoided')->sole();
        $this->assertSame($this->registrar->id, $voided->voided_by);
        $this->assertSame('Issued to the wrong date', $voided->void_reason);
        $this->assertSame('void', $voided->corrections()->sole()->action);

        $this->assertCount(1, app(AdmissionSlipService::class)->pendingForStudent($student->id), 'The item is waiting for a new slip.');
        $this->assertCount(0, app(AdmissionSlipSigningService::class)->queueFor($this->registrar->id)['pending']);
        $this->assertSame($before + 1, $this->nurse->notifications()->count());

        $this->actingAs($this->registrar)->get(route('homeroom-attendance.admission-slips.print', $voided->id))->assertNotFound();
        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertInertia(fn ($p) => $p->has('issued', 0)->has('pending', 1));
    }

    public function test_a_voided_slip_cannot_be_voided_or_corrected_again(): void
    {
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.void', $this->slip), ['reason' => 'Issued to the wrong date'])
            ->assertOk();

        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.void', $this->slip->id), ['reason' => 'Voiding it again please'])
            ->assertNotFound();
        $this->correct(['offense_count' => 2])->assertNotFound();
    }

    public function test_voiding_needs_a_reason(): void
    {
        $this->actingAs($this->registrar)
            ->postJson(route('homeroom-attendance.admission-slips.void', $this->slip), ['reason' => 'no'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->assertNull($this->slip->fresh()->voided_at);
    }

    public function test_the_issued_list_carries_the_values_the_correction_form_needs(): void
    {
        $this->correct(['reason' => 'Fever', 'offense_count' => 2])->assertOk();

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertInertia(fn ($p) => $p
                ->where('issued.0.offense_count', 2)
                ->where('issued.0.reason', 'Fever')
                ->where('issued.0.inclusive_start_date', '2026-08-12')
                ->where('issued.0.corrected_by', $this->registrar->name)
                ->where('issued.0.signer_count', 2)
                ->where('issued.0.signed_count', 0));
    }

    public function test_a_correction_can_set_the_others_attachment_type(): void
    {
        $this->correct(['attachment_type' => 'bogus'])->assertStatus(422);

        $this->correct(['reason' => 'Special Order on file', 'attachment_type' => 'other'])->assertOk();

        $this->assertSame('other', $this->slip->fresh()->attachment_type);
    }
}
