<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\DigitalSignature;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\Office;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdmissionSlipSigningTest extends TestCase
{
    use RefreshDatabase;

    protected Section $section;
    protected User $registrar;
    protected User $nurse;
    protected User $counselor;
    protected User $adviser;
    protected User $teacher;
    protected AdmissionSlip $slip;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');

        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $this->section = Section::create(['levelid' => 8, 'sectionname' => 'S-'.uniqid(), 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);

        $this->registrar = $this->person('Mallonga, Marife D.');
        $this->nurse = $this->person('Lapitan, Loredy D.');
        $this->counselor = $this->person('Secaluya, Joanne N.');
        $this->adviser = $this->person('Jenisan, Armari Eljen E.');
        $this->teacher = $this->person('Bernales, Sidney Marie S.');

        foreach (['Registrar Unit' => $this->registrar, 'Health Services Unit' => $this->nurse, 'Guidance Unit' => $this->counselor] as $name => $head) {
            Office::create(['name' => $name, 'unit_head' => $head->id]);
        }

        $svc = app(AdmissionSlipSigningService::class);
        $subjects = [['subject_name' => 'Math', 'teacher_id' => $this->teacher->id], ['subject_name' => 'Filipino', 'teacher_id' => $this->teacher->id]];
        $signers = $svc->resolveSigners($this->adviser->id, $subjects);

        $studentId = \Illuminate\Support\Facades\DB::table('students')->insertGetId(['lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026']);
        $this->slip = AdmissionSlip::create([
            'student_id' => $studentId, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-10',
            'infraction_type' => 'absence', 'excused_status' => 'excused', 'offense_count' => 1,
            'subjects_snapshot' => $subjects, 'adviser_id' => $this->adviser->id,
            'notified_user_ids' => array_column($signers, 'user_id'),
            'signers' => $signers, 'signer_ids' => array_column($signers, 'user_id'),
            'issued_by' => $this->registrar->id, 'issued_at' => now(),
        ]);
    }

    private function person(string $name, bool $withSignature = true, ?string $pin = '123456'): User
    {
        $user = User::factory()->create(['name' => $name, 'signature_pin' => $pin ? Hash::make($pin) : null]);
        if ($withSignature) {
            $key = 'signatures/u'.$user->id.'.png';
            Storage::disk('s3')->put($key, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
            $user->forceFill(['electronic_signature' => $key])->save();
        }

        return $user;
    }

    public function test_signers_are_the_three_office_heads_adviser_and_each_teacher_once(): void
    {
        $byUser = collect($this->slip->signers)->keyBy('user_id');

        $this->assertCount(5, $byUser);
        $this->assertSame(['registrar'], $byUser[$this->registrar->id]['roles']);
        $this->assertSame(['health'], $byUser[$this->nurse->id]['roles']);
        $this->assertSame(['guidance'], $byUser[$this->counselor->id]['roles']);
        $this->assertSame(['adviser'], $byUser[$this->adviser->id]['roles']);
        $this->assertSame(['Math', 'Filipino'], $byUser[$this->teacher->id]['subjects']);
    }

    public function test_a_person_holding_two_roles_signs_once(): void
    {
        $signers = app(AdmissionSlipSigningService::class)->resolveSigners($this->registrar->id, [['subject_name' => 'Math', 'teacher_id' => $this->registrar->id]]);

        $mine = collect($signers)->firstWhere('user_id', $this->registrar->id);
        $this->assertEqualsCanonicalizing(['registrar', 'adviser', 'teacher'], $mine['roles']);
        $this->assertCount(1, array_filter($signers, fn ($e) => $e['user_id'] === $this->registrar->id));
    }

    public function test_signing_needs_the_right_pin_and_creates_a_digital_signature(): void
    {
        $this->actingAs($this->teacher)->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$this->slip->id], 'pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(0, DigitalSignature::count());

        $this->actingAs($this->teacher)->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$this->slip->id], 'pin' => '123456'])
            ->assertOk()->assertJson(['signed' => [$this->slip->id]]);

        $sig = DigitalSignature::first();
        $this->assertSame($this->teacher->id, $sig->signer_id);
        $this->assertSame(AdmissionSlip::class, $sig->signable_type);
        $this->assertSame(['teacher'], $sig->metadata['roles']);
    }

    public function test_signing_twice_does_not_duplicate_and_a_non_signer_is_refused(): void
    {
        $payload = ['slip_ids' => [$this->slip->id], 'pin' => '123456'];
        $this->actingAs($this->nurse)->postJson(route('homeroom-attendance.signatures.sign'), $payload)->assertOk();
        $this->actingAs($this->nurse)->postJson(route('homeroom-attendance.signatures.sign'), $payload)->assertOk()->assertJson(['signed' => []]);
        $this->assertSame(1, DigitalSignature::count());

        $outsider = $this->person('Someone Else');
        $this->actingAs($outsider)->postJson(route('homeroom-attendance.signatures.sign'), $payload)->assertForbidden();
        $this->actingAs($outsider)->get(route('homeroom-attendance.signatures.index'))->assertForbidden();
    }

    public function test_a_signer_without_a_signature_image_is_told_to_set_one_first(): void
    {
        $noImage = $this->person('No Image', withSignature: false);
        $this->slip->update(['signer_ids' => [$noImage->id], 'signers' => [['user_id' => $noImage->id, 'roles' => ['teacher'], 'subjects' => []]]]);

        $this->actingAs($noImage)->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$this->slip->id], 'pin' => '123456'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_the_for_signatures_page_lists_pending_then_signed(): void
    {
        $this->actingAs($this->adviser)->get(route('homeroom-attendance.signatures.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('pending', 1)->has('signed', 0)->where('pending.0.id', $this->slip->id));

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$this->slip->id], 'pin' => '123456'])->assertOk();

        $this->actingAs($this->adviser)->get(route('homeroom-attendance.signatures.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('pending', 0)->has('signed', 1));
    }

    public function test_a_legacy_slip_without_signers_is_never_queued(): void
    {
        $this->slip->update(['signers' => null, 'signer_ids' => null]);

        $this->assertFalse(app(AdmissionSlipSigningService::class)->isSignerAnywhere($this->teacher->id));
        $this->assertSame(0, app(AdmissionSlipSigningService::class)->queueFor($this->teacher->id)['pending']->count());
    }

    public function test_printout_names_the_office_heads_and_shows_signatures_once_signed(): void
    {
        $before = app(AdmissionSlipPdfService::class)->renderHtml($this->slip->fresh());
        $this->assertStringContainsString('Lapitan, Loredy D.', $before);
        $this->assertStringContainsString('Secaluya, Joanne N.', $before);
        $this->assertStringNotContainsString('Digitally Signed Document', $before);

        $this->actingAs($this->nurse)->postJson(route('homeroom-attendance.signatures.sign'), ['slip_ids' => [$this->slip->id], 'pin' => '123456'])->assertOk();

        $slip = $this->slip->fresh();
        $after = app(AdmissionSlipPdfService::class)->renderHtml($slip);
        $this->assertStringContainsString('Digitally signed', $after);
        $this->assertStringContainsString('Digitally Signed Document', $after);
        $this->assertSame(1, substr_count($after, 'alt="Signature"'));
    }

    public function test_a_large_selection_is_signed_in_chunks_and_an_oversize_request_is_refused(): void
    {
        $ids = [$this->slip->id];
        for ($n = 1; $n < 120; $n++) {
            $copy = $this->slip->replicate()->fill(['infraction_date' => now()->subDays($n)->toDateString()]);
            $copy->save();
            $ids[] = $copy->id;
        }

        $url = route('homeroom-attendance.signatures.sign');
        $this->actingAs($this->nurse)->postJson($url, ['slip_ids' => $ids, 'pin' => '123456'])
            ->assertStatus(422)->assertJsonValidationErrors('slip_ids');
        $this->assertSame(0, DigitalSignature::count());

        foreach (array_chunk($ids, 50) as $chunk) {
            $this->actingAs($this->nurse)->postJson($url, ['slip_ids' => $chunk, 'pin' => '123456'])
                ->assertOk()->assertJsonCount(count($chunk), 'signed');
        }

        $this->assertSame(120, DigitalSignature::where('signer_id', $this->nurse->id)->count());
        $this->actingAs($this->nurse)->get(route('homeroom-attendance.signatures.index'))
            ->assertInertia(fn ($p) => $p->has('pending', 0)->has('signed', 120));
    }
}
