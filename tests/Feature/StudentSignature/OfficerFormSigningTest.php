<?php

namespace Tests\Feature\StudentSignature;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\StudentSignatureEvent;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\StudentSignature\FormContentSnapshot;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class OfficerFormSigningTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private OfficerFormSigningService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        $this->svc = app(OfficerFormSigningService::class);
    }

    /** An enlisted student (optionally an officer) with a saved signature and PIN 123456. */
    private function member(AlpProgramCycle $cycle, string $last, ?string $position = null, bool $president = false, string $status = 'active', bool $ready = true): array
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Off', 'student_email' => strtolower($last).'@crc.pshs.edu.ph']);
        if ($ready) {
            app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
            app(StudentSignatureCredentialService::class)->setPin($student, '123456');
            RateLimiter::clear('student-signature-pin:'.$student->id);
        }
        $membership = $this->alpMember($cycle, $student, $status);
        $officer = $position ? AlpOfficer::create([
            'alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id,
            'position' => $position, 'is_president' => $president, 'sort_order' => 0,
        ]) : null;

        return [$student, $officer];
    }

    private function doc(AlpProgramCycle $cycle, string $type): AlpDocument
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);

        return AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', $type)->firstOrFail();
    }

    private function report(AlpProgramCycle $cycle, array $data = ['total_income' => 500]): AlpReport
    {
        return AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'financial', 'period' => 'Q1',
            'form_code' => 'PSHS-00-F-DSA-34', 'version_no' => 2, 'revision_no' => 0, 'data' => $data, 'status' => 'draft',
        ]);
    }

    private function assertValidation(callable $fn, string $key): void
    {
        try {
            $fn();
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    public function test_the_president_signs_a_letter_bound_to_its_content(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');

        $sig = $this->svc->sign($pres, $doc, 'president', '123456');

        $this->assertTrue($sig->isStudentSigned());
        $this->assertSame(AlpDocument::class, $sig->signable_type);
        $this->assertSame($doc->id, (int) $sig->signable_id);
        $this->assertSame('alp_president', $sig->metadata['stage']);
        $this->assertSame('president', $sig->metadata['slot']);
        $this->assertSame(app(FormContentSnapshot::class)->hash($doc), $sig->document_hash);
        $this->assertTrue(StudentSignatureEvent::where('student_id', $pres->id)->where('action', 'alp.officer_form_signed')->exists());
    }

    public function test_the_treasurer_signs_prepared_by_and_cannot_take_the_president_slot(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        [$treas] = $this->member($cycle, 'Money', 'Treasurer');
        $report = $this->report($cycle);

        $this->svc->sign($treas, $report, 'treasurer', '123456');
        try {
            $this->svc->sign($treas, $report, 'president', '123456');
            $this->fail('Expected a 403');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        // the President signing does not satisfy the Treasurer slot, and the two are independent rows
        $this->svc->sign($pres, $report, 'president', '123456');
        $sigs = $this->svc->signaturesFor($cycle->fresh())['report:'.$report->id];
        $this->assertTrue($sigs['treasurer']['valid']);
        $this->assertTrue($sigs['president']['valid']);
        $this->assertSame(2, DigitalSignature::count());
    }

    public function test_a_president_cannot_sign_a_form_that_has_no_president_slot_or_the_treasurer_slot_on_a_letter(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);

        foreach ([[$this->doc($cycle, 'class_list'), 'president'], [$this->doc($cycle, 'application'), 'treasurer']] as [$form, $slot]) {
            try {
                $this->svc->sign($pres, $form, $slot, '123456');
                $this->fail('Expected a 403');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_non_officers_vice_presidents_and_withdrawn_presidents_cannot_sign(): void
    {
        $cycle = $this->alpCycle();
        [$plain] = $this->member($cycle, 'Plain');
        [$vice] = $this->member($cycle, 'Vice', 'Vice President');
        $doc = $this->doc($cycle, 'application');
        foreach ([$plain, $vice] as $student) {
            try {
                $this->svc->sign($student, $doc, 'president', '123456');
                $this->fail('Expected a 403');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        $cycle2 = $this->alpCycle('Math Club');
        [$gone] = $this->member($cycle2, 'Gone', 'President', true, 'withdrawn');
        try {
            $this->svc->sign($gone, $this->doc($cycle2, 'application'), 'president', '123456');
            $this->fail('Expected a 403');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_a_replaced_president_signature_never_prints_for_the_new_president(): void
    {
        $cycle = $this->alpCycle();
        [$old, $oldOfficer] = $this->member($cycle, 'Old', 'President', true);
        [$new] = $this->member($cycle, 'New');
        $doc = $this->doc($cycle, 'application');
        $this->svc->sign($old, $doc, 'president', '123456');

        $oldOfficer->update(['is_president' => false, 'position' => 'Auditor']);
        AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => \App\Models\ALP\AlpMembership::where('student_id', $new->id)->value('id'), 'position' => 'President', 'is_president' => true, 'sort_order' => 0]);

        $entry = $this->svc->signaturesFor($cycle->fresh())['document:'.$doc->id]['president'] ?? null;
        $this->assertFalse($entry['valid'] ?? false);
        $this->assertNull($entry['image'] ?? null);
    }

    public function test_editing_the_form_makes_the_signature_stale_and_signing_again_replaces_it(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');
        $first = $this->svc->sign($pres, $doc, 'president', '123456');
        $this->assertTrue($this->svc->signaturesFor($cycle->fresh())['document:'.$doc->id]['president']['valid']);

        $doc->content = ['a2_active_members' => 'Edited after signing'];
        $doc->save();

        $entry = $this->svc->signaturesFor($cycle->fresh())['document:'.$doc->id]['president'];
        $this->assertFalse($entry['valid']);
        $this->assertNull($entry['image']);
        $row = collect($this->svc->formsFor($pres))->firstWhere('key', 'document:'.$doc->id);
        $this->assertSame('stale', $row['status']);
        $this->assertTrue($row['can_sign']);

        $second = $this->svc->sign($pres, $doc->fresh(), 'president', '123456');
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, DigitalSignature::count());
        $this->assertTrue($this->svc->signaturesFor($cycle->fresh())['document:'.$doc->id]['president']['valid']);
    }

    public function test_pin_rules_failed_attempts_passkey_lock_and_setup(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');

        $this->assertValidation(fn () => $this->svc->sign($pres, $doc, 'president', 'passkey'), 'pin');
        for ($i = 0; $i < 5; $i++) {
            $this->assertValidation(fn () => $this->svc->sign($pres, $doc, 'president', '000000'), 'pin');
        }
        $this->assertValidation(fn () => $this->svc->sign($pres, $doc, 'president', '123456'), 'pin'); // window spent
        $this->assertTrue(StudentSignatureEvent::where('student_id', $pres->id)->where('action', 'alp.officer_form_sign_failed')->exists());
        $this->assertSame(0, DigitalSignature::count());

        $cycle2 = $this->alpCycle('Math Club');
        [$bare] = $this->member($cycle2, 'Bare', 'President', true, 'active', false);
        $this->assertValidation(fn () => $this->svc->sign($bare, $this->doc($cycle2, 'application'), 'president', '123456'), 'signature');
    }

    public function test_signing_twice_without_changes_returns_the_same_single_row(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'adviser_acceptance');

        $first = $this->svc->sign($pres, $doc, 'president', '123456');
        $second = $this->svc->sign($pres, $doc, 'president', 'ignored-when-already-signed');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, DigitalSignature::count());
    }

    public function test_a_closed_cycle_cannot_be_signed(): void
    {
        $cycle = $this->alpCycle('Old Club', 'closed');
        [$pres] = $this->member($cycle, 'Prez', 'President', true);

        $this->assertValidation(fn () => $this->svc->sign($pres, $this->doc($cycle, 'application'), 'president', '123456'), 'status');
        $this->assertSame([], $this->svc->formsFor($pres));
    }

    public function test_forms_for_lists_the_right_forms_per_slot(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        [$treas] = $this->member($cycle, 'Money', 'Treasurer');
        [$plain] = $this->member($cycle, 'Plain');
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $report = $this->report($cycle);

        $president = collect($this->svc->formsFor($pres));
        $treasurer = collect($this->svc->formsFor($treas));

        $this->assertEqualsCanonicalizing(
            ['application', 'constitution', 'adviser_acceptance', 'calendar'],
            $president->where('type', 'document')->map(fn ($r) => AlpDocument::find($r['id'])->document_type)->all(),
        );
        $this->assertTrue($president->contains('key', 'report:'.$report->id));
        $this->assertSame(['report:'.$report->id], $treasurer->pluck('key')->all());
        $this->assertSame('treasurer', $treasurer->first()['slot']);
        $this->assertSame('awaiting', $treasurer->first()['status']);
        $this->assertSame([], $this->svc->formsFor($plain));
    }

    public function test_signatures_for_uses_one_signature_query_and_ignores_same_numbered_employees(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');
        $this->doc($cycle, 'constitution');
        $this->report($cycle);
        $this->svc->sign($pres, $doc, 'president', '123456');
        $user = User::factory()->create(['id' => $pres->id + 500000]);
        DigitalSignature::create([
            'signable_type' => AlpDocument::class, 'signable_id' => $doc->id, 'signer_id' => $user->id,
            'document_hash' => str_repeat('a', 64), 'signature' => 'x', 'signature_type' => 'hmac',
            'verification_token' => (string) Str::uuid(), 'document_title' => 'employee row',
            'metadata' => ['stage' => 'alp_president', 'slot' => 'president'], 'signed_at' => now(),
        ]);

        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'from `digital_signatures`')) {
                $queries++;
            }
        });
        $map = $this->svc->signaturesFor($cycle->fresh());

        $this->assertSame(1, $queries);
        $this->assertSame(['document:'.$doc->id], array_keys($map));
        $this->assertSame($pres->id, (int) DigitalSignature::where('verification_token', $map['document:'.$doc->id]['president']['token'])->value('signer_id'));
    }

    public function test_signing_again_after_the_content_flips_back_writes_a_new_valid_signature(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->member($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');
        $doc->content = ['a2_active_members' => 'X'];
        $doc->save();
        $this->svc->sign($pres, $doc->fresh(), 'president', '123456');       // row 1 (X)
        $doc->content = ['a2_active_members' => 'Y'];
        $doc->save();
        $this->svc->sign($pres, $doc->fresh(), 'president', '123456');       // row 2 (Y)
        $doc->content = ['a2_active_members' => 'X'];                        // edit undone
        $doc->save();
        $this->assertFalse($this->svc->signaturesFor($cycle->fresh())['document:'.$doc->id]['president']['valid']);

        $this->svc->sign($pres, $doc->fresh(), 'president', '123456');

        $this->assertTrue($this->svc->signaturesFor($cycle->fresh())['document:'.$doc->id]['president']['valid']);
        $this->assertSame(3, DigitalSignature::count());
    }

    public function test_a_replaced_officers_row_leaves_the_new_officer_awaiting_not_stale(): void
    {
        $cycle = $this->alpCycle();
        [$old, $oldOfficer] = $this->member($cycle, 'Old', 'President', true);
        [$new] = $this->member($cycle, 'New');
        $doc = $this->doc($cycle, 'application');
        $this->svc->sign($old, $doc, 'president', '123456');
        $oldOfficer->update(['is_president' => false, 'position' => 'Auditor']);
        AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => \App\Models\ALP\AlpMembership::where('student_id', $new->id)->value('id'), 'position' => 'President', 'is_president' => true, 'sort_order' => 0]);

        $row = collect($this->svc->formsFor($new))->firstWhere('key', 'document:'.$doc->id);

        $this->assertSame('awaiting', $row['status']);
        $this->assertSame('awaiting', collect($this->svc->statusFor($cycle->fresh())['forms'])->firstWhere('key', 'document:'.$doc->id)['president']);
    }

    public function test_an_inactive_officer_is_not_counted_in_the_coordinator_status(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Gone', 'President', true, 'withdrawn');
        $this->doc($cycle, 'application');

        $status = $this->svc->statusFor($cycle->fresh());

        $this->assertSame(['signed' => 0, 'total' => 0], $status['summary']);
    }
}
