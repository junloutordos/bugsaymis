<?php

namespace Tests\Feature\StudentSignature;

use App\Models\StudentSignatureCredential;
use App\Models\StudentSignatureEvent;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class CredentialServiceTest extends TestCase
{
    use MakesStudentSignatureFixtures, RefreshDatabase;

    private StudentSignatureCredentialService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        $this->svc = app(StudentSignatureCredentialService::class);
    }

    private function key(int $studentId): string
    {
        return 'student-signature-pin:'.$studentId;
    }

    public function test_set_pin_hashes_and_verify_accepts_it(): void
    {
        $s = $this->makeSigStudent();
        RateLimiter::clear($this->key($s->id));

        $this->assertFalse($this->svc->hasPin($s));
        $this->svc->setPin($s, '123456');

        $this->assertTrue($this->svc->hasPin($s));
        $this->assertTrue($this->svc->verifyPin($s, '123456'));
        $this->assertFalse($this->svc->verifyPin($s, '654321'));
    }

    public function test_pin_is_not_stored_in_plain_text(): void
    {
        $s = $this->makeSigStudent();
        $this->svc->setPin($s, '123456');

        $stored = StudentSignatureCredential::where('student_id', $s->id)->value('pin_hash');
        $this->assertNotSame('123456', $stored);
        $this->assertTrue(Hash::check('123456', $stored));
    }

    public function test_sixth_wrong_attempt_in_window_is_refused_even_if_correct(): void
    {
        $s = $this->makeSigStudent();
        RateLimiter::clear($this->key($s->id));
        $this->svc->setPin($s, '123456');

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->svc->verifyPin($s, '000000'));
        }
        $this->assertFalse($this->svc->verifyPin($s, '123456'), 'the correct PIN is refused once the window is spent');

        RateLimiter::clear($this->key($s->id));
        $this->assertTrue($this->svc->verifyPin($s, '123456'));
    }

    public function test_success_clears_the_counter(): void
    {
        $s = $this->makeSigStudent();
        RateLimiter::clear($this->key($s->id));
        $this->svc->setPin($s, '123456');

        $this->svc->verifyPin($s, '000000');
        $this->svc->verifyPin($s, '000000');
        $this->assertTrue($this->svc->verifyPin($s, '123456'));

        $this->assertSame(0, RateLimiter::attempts($this->key($s->id)));
    }

    public function test_locked_student_cannot_verify_a_correct_pin(): void
    {
        $s = $this->makeSigStudent();
        RateLimiter::clear($this->key($s->id));
        $this->svc->setPin($s, '123456');

        $this->svc->lock($s);

        $this->assertTrue($this->svc->isLocked($s));
        $this->assertFalse($this->svc->verifyPin($s, '123456'));
    }

    public function test_lock_and_unlock_record_events_and_activity_lists_them_newest_first(): void
    {
        $s = $this->makeSigStudent();

        $this->svc->lock($s);
        $this->svc->lock($s); // already locked: no second event
        $this->svc->unlock($s);

        $this->assertSame(2, StudentSignatureEvent::where('student_id', $s->id)->count());
        $this->assertFalse($this->svc->isLocked($s));
        $labels = array_column($this->svc->activityFor($s), 'label');
        $this->assertSame(['Signing unlocked', 'Signing locked'], $labels);
        $this->assertArrayHasKey('at', $this->svc->activityFor($s)[0]);
        $this->assertArrayHasKey('device', $this->svc->activityFor($s)[0]);
    }

    public function test_assert_current_pin_is_a_noop_without_a_pin_and_throws_with_a_wrong_one(): void
    {
        $s = $this->makeSigStudent();
        RateLimiter::clear($this->key($s->id));

        $this->svc->assertCurrentPin($s, null); // no PIN yet: nothing to check
        $this->svc->setPin($s, '123456');
        $this->svc->assertCurrentPin($s, '123456');

        $this->expectException(ValidationException::class);
        $this->svc->assertCurrentPin($s, '000000');
    }

    public function test_record_event_stamps_credentials_changed_at_only_for_credential_changes(): void
    {
        $s = $this->makeSigStudent();

        $this->svc->recordEvent($s, 'signature.locked');
        $this->assertNull(StudentSignatureCredential::where('student_id', $s->id)->value('credentials_changed_at'));

        $this->svc->recordEvent($s, 'signature.pin_set');
        $this->assertNotNull(StudentSignatureCredential::where('student_id', $s->id)->value('credentials_changed_at'));
    }
}
