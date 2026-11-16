<?php

namespace Tests\Feature\Security;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Security audit 2026-11-15: student/parent tokens issued before the 90-day expiry existed must get a bound too. */
class ExpireLegacyMobileTokensMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function token(string $type, int $id, array $attrs = []): int
    {
        return DB::table('personal_access_tokens')->insertGetId($attrs + [
            'tokenable_type' => $type, 'tokenable_id' => $id, 'name' => 'Pixel', 'token' => bin2hex(random_bytes(32)),
            'abilities' => '["mobile"]', 'created_at' => now(), 'updated_at' => now(), 'last_used_at' => now(), 'expires_at' => null,
        ]);
    }

    private function runMigration(): void
    {
        (require base_path('database/migrations/2026_11_16_100000_expire_legacy_mobile_tokens.php'))->up();
    }

    private function expiry(int $id): ?\Carbon\Carbon
    {
        $v = DB::table('personal_access_tokens')->where('id', $id)->value('expires_at');

        return $v ? \Carbon\Carbon::parse($v) : null;
    }

    public function test_abandoned_tokens_die_immediately_and_active_old_ones_get_a_grace_then_a_bound(): void
    {
        $abandoned = $this->token(Student::class, 1, ['created_at' => now()->subDays(200), 'last_used_at' => now()->subDays(120)]);
        $neverUsed = $this->token(ParentContact::class, 1, ['created_at' => now()->subDays(150), 'last_used_at' => null]);
        $activeOld = $this->token(ParentContact::class, 2, ['created_at' => now()->subDays(300), 'last_used_at' => now()->subDays(2)]);
        $activeNew = $this->token(Student::class, 2, ['created_at' => now()->subDays(10), 'last_used_at' => now()->subDay()]);

        $this->runMigration();

        $this->assertTrue($this->expiry($abandoned)->lte(now()->addMinute()), 'abandoned token must be dead now');
        $this->assertTrue($this->expiry($neverUsed)->lte(now()->addMinute()), 'never-used old token must be dead now');
        $this->assertEqualsWithDelta(14, now()->diffInDays($this->expiry($activeOld)), 1, 'active old token gets a 14-day grace');
        $this->assertEqualsWithDelta(80, now()->diffInDays($this->expiry($activeNew)), 1, 'recent token keeps created_at + 90 days');
    }

    public function test_it_never_touches_employee_tokens_or_tokens_that_already_have_an_expiry(): void
    {
        $employee = $this->token(User::class, 1, ['created_at' => now()->subDays(400), 'last_used_at' => now()->subDays(300)]);
        $already = $this->token(Student::class, 3, ['expires_at' => now()->addDays(5)]);

        $this->runMigration();

        $this->assertNull($this->expiry($employee));
        $this->assertEqualsWithDelta(5, now()->diffInDays($this->expiry($already)), 1);
    }
}
