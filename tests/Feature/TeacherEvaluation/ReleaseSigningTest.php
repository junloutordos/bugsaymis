<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\DigitalSignature;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseSigningService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ClassRecord\Concerns\ReadiesSigner;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReleaseSigningTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers, ReadiesSigner;

    protected Period $period;
    protected $chief;

    protected function setUp(): void
    {
        parent::setUp();
        [$ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5);
        $this->finalizePeriod($this->period);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
    }

    private function svc(): ReleaseSigningService
    {
        return app(ReleaseSigningService::class);
    }

    public function test_chief_with_pin_and_image_is_ready(): void
    {
        $pin = $this->readyToSign($this->chief);

        $this->svc()->assertCanSign($this->chief, $pin);

        $this->addToAssertionCount(1);
    }

    public function test_secretary_cannot_sign_even_with_a_pin(): void
    {
        $sec = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);
        $pin = $this->readyToSign($sec);

        $this->expectException(AuthorizationException::class);
        $this->svc()->assertCanSign($sec, $pin);
    }

    public function test_missing_pin_is_a_validation_error_on_pin(): void
    {
        $this->expectException(ValidationException::class);
        try {
            $this->svc()->assertCanSign($this->chief, '123456');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
            $this->assertStringContainsString('PIN', $e->errors()['pin'][0]);
            throw $e;
        }
    }

    public function test_missing_image_is_a_validation_error_on_pin(): void
    {
        app(\App\Services\DigitalSignatureService::class)->setPin($this->chief, '123456');

        $this->expectException(ValidationException::class);
        try {
            $this->svc()->assertCanSign($this->chief, '123456');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('signature image', $e->errors()['pin'][0]);
            throw $e;
        }
    }

    public function test_wrong_pin_is_a_validation_error(): void
    {
        $this->readyToSign($this->chief);

        $this->expectException(ValidationException::class);
        $this->svc()->assertCanSign($this->chief, '000000');
    }

    public function test_sign_returns_a_stored_signature_covering_the_result_ids(): void
    {
        $this->readyToSign($this->chief);
        Result::query()->update(['released_at' => now(), 'release_version' => 1, 'released_snapshot' => ['gwa' => 5]]);
        $results = Result::all();

        $sig = $this->svc()->sign($this->period, $results, $this->chief);

        $this->assertInstanceOf(DigitalSignature::class, $sig);
        $this->assertSame($this->chief->id, (int) $sig->signer_id);
        $this->assertSame($results->pluck('id')->all(), $sig->metadata['result_ids']);
        $this->assertSame(1, DigitalSignature::count());
    }

    public function test_readiness_reports_pin_and_image(): void
    {
        $this->assertSame(['can_sign' => true, 'has_pin' => false, 'signature_uri' => null], $this->svc()->readiness($this->chief));

        $this->readyToSign($this->chief);
        $r = $this->svc()->readiness($this->chief);

        $this->assertTrue($r['has_pin']);
        $this->assertStringStartsWith('data:image/png;base64,', $r['signature_uri']);
    }
}
