<?php

namespace Tests\Feature\Admin;

use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\Admin\UserIdRenumberService;
use App\Services\DigitalSignatureService;
use App\Support\RenumberedUsers;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class UserIdRenumberTest extends TestCase
{
    use DatabaseTransactions;

    private const OLD = 888001;
    private const NEW = 777001;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->user = User::factory()->create(['id' => self::OLD, 'name' => 'Drifted, Person']);
    }

    private function sign(): DigitalSignature
    {
        request()->attributes->set('signature.verified.'.self::OLD, true);

        return app(DigitalSignatureService::class)->sign($this->user, User::class, 1, 'Doc', 'content', ['stage' => 'teacher:'.self::OLD]);
    }

    private function run_(bool $apply, string $name = 'Drifted, Person'): array
    {
        return app(UserIdRenumberService::class)->run([self::OLD => [self::NEW, $name]], $apply, 888000);
    }

    public function test_apply_moves_the_account_and_keeps_the_signature_valid_and_unchanged(): void
    {
        $sig = $this->sign();
        $before = $sig->only(['signature', 'document_hash', 'verification_token']);

        $this->run_(true);

        $this->assertDatabaseMissing('users', ['id' => self::OLD]);
        $this->assertDatabaseHas('users', ['id' => self::NEW, 'name' => 'Drifted, Person']);
        $after = DigitalSignature::findOrFail($sig->id);
        $this->assertSame(self::NEW, (int) $after->signer_id);
        $this->assertSame(self::OLD, (int) $after->signed_as_id);
        $this->assertSame($before, $after->only(array_keys($before)));
        $this->assertSame('teacher:'.self::NEW, $after->metadata['stage']);
        $this->assertNotNull(app(DigitalSignatureService::class)->verify($sig->verification_token));
        $this->assertSame(self::NEW, RenumberedUsers::current(self::OLD));
        $this->assertDatabaseHas('signature_events', ['digital_signature_id' => $sig->id, 'user_id' => self::NEW]);
    }

    public function test_a_tampered_original_signer_id_fails_verification(): void
    {
        $sig = $this->sign();
        $this->run_(true);
        DB::table('digital_signatures')->where('id', $sig->id)->update(['signed_as_id' => self::OLD + 1]);

        $this->assertNull(app(DigitalSignatureService::class)->verify($sig->verification_token));
    }

    public function test_dry_run_reports_but_changes_nothing(): void
    {
        $this->sign();
        $report = $this->run_(false);

        $this->assertSame(1, $report['changed']['digital_signatures.signer_id']);
        $this->assertSame(1, $report['signatures_verified']);
        $this->assertDatabaseHas('users', ['id' => self::OLD]);
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => self::OLD, 'signed_as_id' => null]);
        $this->assertDatabaseMissing('user_id_renumberings', ['old_id' => self::OLD]);
    }

    public function test_it_refuses_when_the_name_does_not_match(): void
    {
        $this->expectException(RuntimeException::class);
        $this->run_(true, 'Someone, Else');
    }

    public function test_it_refuses_when_an_unlisted_account_is_above_the_threshold(): void
    {
        User::factory()->create(['id' => self::OLD + 5]);
        $this->expectException(RuntimeException::class);
        $this->run_(true);
    }
}
