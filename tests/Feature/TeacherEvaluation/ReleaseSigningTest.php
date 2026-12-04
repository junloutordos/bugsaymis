<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\DigitalSignature;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseService;
use App\Services\TeacherEvaluation\ReleaseSigningService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ClassRecord\Concerns\ReadiesSigner;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReleaseSigningTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers, ReadiesSigner;

    protected Period $period;
    protected $chief;
    protected $ganzon;
    protected $abando;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny', null], ['Clear', null]]); // visible comments => remarks must be approved first
        $this->respondAll($a, 3);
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

    private function release(array $ids, $by = null, string $pin = '123456'): array
    {
        return app(ReleaseService::class)->release($this->period, $ids, $by ?? $this->chief, $pin);
    }

    private function allIds(): array
    {
        return Result::pluck('id')->all();
    }

    private function approveGanzon(): void
    {
        Result::where('teacher_id', $this->ganzon->id)->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
    }

    public function test_wrong_pin_releases_nothing(): void
    {
        Bus::fake();
        $this->readyToSign($this->chief);
        $this->approveGanzon();

        try {
            $this->release($this->allIds(), null, '000000');
            $this->fail('expected a validation error');
        } catch (ValidationException) {
        }

        $this->assertSame(0, Result::whereNotNull('released_at')->count());
        $this->assertSame(0, DigitalSignature::count());
        Bus::assertNothingDispatched();
    }

    public function test_chief_release_signs_once_and_links_every_released_result(): void
    {
        Bus::fake();
        $this->readyToSign($this->chief);
        $this->approveGanzon();

        $out = $this->release($this->allIds());

        $this->assertSame(2, $out['released']);
        $this->assertSame(1, DigitalSignature::count());
        $sig = DigitalSignature::first();
        $this->assertSame([$sig->id], Result::pluck('release_signature_id')->unique()->all());
    }

    public function test_blocked_results_are_not_linked_and_no_signature_when_none_released(): void
    {
        Bus::fake();
        $this->readyToSign($this->chief);
        $ganzon = Result::where('teacher_id', $this->ganzon->id)->first();
        $abando = Result::where('teacher_id', $this->abando->id)->first();

        $out = $this->release([$ganzon->id, $abando->id]);
        $this->assertSame(1, $out['released']);
        $this->assertNull($ganzon->fresh()->release_signature_id);
        $this->assertNotNull($abando->fresh()->release_signature_id);

        DigitalSignature::query()->delete();
        $out = $this->release([$ganzon->id]);
        $this->assertSame(0, $out['released']);
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_secretary_release_endpoint_is_403_and_releases_nothing(): void
    {
        Bus::fake();
        $sec = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);
        $pin = $this->readyToSign($sec);

        $this->actingAs($sec)->postJson(route('cid.teacher-evaluations.release', $this->period->id), ['all' => true, 'pin' => $pin])->assertForbidden();

        $this->assertSame(0, Result::whereNotNull('released_at')->count());
        Bus::assertNothingDispatched();
    }

    public function test_release_endpoint_requires_a_pin(): void
    {
        $this->readyToSign($this->chief);

        $this->actingAs($this->chief)->postJson(route('cid.teacher-evaluations.release', $this->period->id), ['all' => true])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_re_release_creates_a_new_signature_and_keeps_the_old_one(): void
    {
        Bus::fake();
        $this->readyToSign($this->chief);
        $abando = Result::where('teacher_id', $this->abando->id)->first();

        $this->release([$abando->id]);
        $first = $abando->fresh()->release_signature_id;
        $this->release([$abando->id]);

        $this->assertSame(2, DigitalSignature::count());
        $this->assertNotSame($first, $abando->fresh()->release_signature_id);
        $this->assertTrue(DigitalSignature::whereKey($first)->exists());
    }

    public function test_results_index_exposes_signing_readiness_and_can_release(): void
    {
        $this->readyToSign($this->chief);
        $sec = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $this->actingAs($this->chief)->getJson(route('cid.teacher-evaluations.results', $this->period->id))
            ->assertOk()->assertJsonPath('signing.can_sign', true)->assertJsonPath('signing.has_pin', true)->assertJsonPath('can_release', true);
        $this->actingAs($sec)->getJson(route('cid.teacher-evaluations.results', $this->period->id))
            ->assertJsonPath('can_release', false)->assertJsonPath('signing.can_sign', false);
    }

    public function test_sixth_wrong_pin_is_locked_out_and_releases_nothing(): void
    {
        Bus::fake();
        $pin = $this->readyToSign($this->chief);
        $this->approveGanzon();

        foreach (range(1, 6) as $i) {
            try {
                $this->release($this->allIds(), null, '000000');
            } catch (ValidationException) {
            }
        }
        try {
            $this->release($this->allIds(), null, $pin); // even the right PIN is refused while locked
            $this->fail('expected a lockout');
        } catch (ValidationException) {
        }

        $this->assertSame(0, Result::whereNotNull('released_at')->count());
    }

    public function test_the_signature_covers_the_scores_not_just_the_snapshot(): void
    {
        $this->readyToSign($this->chief);
        Result::query()->update(['released_at' => now(), 'release_version' => 1, 'released_snapshot' => ['gwa' => 5]]);
        $one = $this->svc()->sign($this->period, Result::all(), $this->chief);

        Result::query()->update(['gwa' => 1.0]);
        $two = $this->svc()->sign($this->period, Result::all(), $this->chief);

        $this->assertNotSame($one->document_hash, $two->document_hash);
    }
}
