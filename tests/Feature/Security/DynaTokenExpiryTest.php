<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\DynaAuthController;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class DynaTokenExpiryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_dyna_sign_in_expires_after_ninety_days(): void
    {
        $user = User::factory()->create();
        $issue = new ReflectionMethod(DynaAuthController::class, 'issueToken');
        $issue->setAccessible(true);
        $issue->invoke(app(DynaAuthController::class), $user, 'Mac');

        $expires = $user->tokens()->first()->expires_at;
        $this->assertNotNull($expires);
        $this->assertEqualsWithDelta(90, now()->diffInDays($expires), 1);
    }

    private function token(string $type, string $abilities, array $over = []): int
    {
        return DB::table('personal_access_tokens')->insertGetId($over + [
            'tokenable_type' => $type, 'tokenable_id' => 1, 'name' => 'Mac', 'token' => bin2hex(random_bytes(32)),
            'abilities' => $abilities, 'created_at' => now()->subDays(200), 'updated_at' => now(), 'expires_at' => null,
        ]);
    }

    public function test_existing_dyna_sign_ins_get_thirty_days_and_other_tokens_are_untouched(): void
    {
        $dyna = $this->token(User::class, '["dyna"]');
        $bounded = $this->token(User::class, '["dyna"]', ['expires_at' => now()->addDays(3)]);
        $agent = $this->token(User::class, '["ict-agent"]');
        $mobile = $this->token(Student::class, '["mobile"]');

        (require base_path('database/migrations/2026_12_03_130000_expire_legacy_dyna_tokens.php'))->up();

        $at = fn (int $id) => DB::table('personal_access_tokens')->where('id', $id)->value('expires_at');
        $this->assertEqualsWithDelta(30, now()->diffInDays($at($dyna)), 1);
        $this->assertEqualsWithDelta(3, now()->diffInDays($at($bounded)), 1);
        $this->assertNull($at($agent));
        $this->assertNull($at($mobile));
    }
}
