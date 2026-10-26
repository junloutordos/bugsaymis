<?php

namespace Tests\Feature\Atlas;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AtlasWatchTowerAtlasGoUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_requires_the_watchtower_permission(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
            ->getJson(route('atlas.watchtower.atlasgo-users'))
            ->assertForbidden();
    }

    public function test_students_are_classified_by_sign_in_and_last_activity(): void
    {
        // students is a legacy MyISAM table that RefreshDatabase can't roll back, so every
        // name here is unique to this run and assertions look rows up by name, not by count.
        $tag = strtoupper(uniqid());

        $online = $this->student("Online{$tag}");
        $recent = $this->student("Recent{$tag}");
        $stale = $this->student("Stale{$tag}");
        $never = $this->student("Never{$tag}");

        $this->signIn($online, now()->subMinutes(2));
        $this->signIn($recent, now()->subHours(3));
        $this->signIn($stale, now()->subDays(4));

        $students = $this->fetch()['students'];

        $this->assertSame('online', $this->findByName($students, "ONLINE{$tag}")['status']);
        $this->assertSame('recent', $this->findByName($students, "RECENT{$tag}")['status']);
        $this->assertSame('signed_in', $this->findByName($students, "STALE{$tag}")['status']);
        $this->assertSame('never', $this->findByName($students, "NEVER{$tag}")['status']);

        $this->assertGreaterThanOrEqual(3, $students['counts']['signed_in']);
        $this->assertGreaterThanOrEqual(1, $students['counts']['online']);
        $this->assertGreaterThanOrEqual(2, $students['counts']['active_24h']);
    }

    public function test_withdrawn_students_are_left_out(): void
    {
        $tag = strtoupper(uniqid());
        $this->student("Gone{$tag}", 'Withdrawn');

        $students = $this->fetch()['students'];

        $this->assertNull(collect($students['users'])->firstWhere('name', "GONE{$tag}, TEST"));
    }

    public function test_push_flag_follows_the_device_token(): void
    {
        $tag = strtoupper(uniqid());
        $withPush = $this->student("Push{$tag}");
        $withoutPush = $this->student("Quiet{$tag}");

        DB::table('student_device_tokens')->insert([
            'student_id' => $withPush->id,
            'fcm_token' => 'token-'.$tag,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $students = $this->fetch()['students'];

        $this->assertTrue($this->findByName($students, "PUSH{$tag}")['push']);
        $this->assertFalse($this->findByName($students, "QUIET{$tag}")['push']);
    }

    public function test_parents_show_their_children_and_sign_in_state(): void
    {
        $tag = strtoupper(uniqid());
        $child = $this->student("Child{$tag}");

        $signedIn = ParentContact::create([
            'name' => "Parent Active {$tag}",
            'email' => "active-{$tag}@example.test",
            'password' => 'secret-pass-1',
            'status' => 'active',
        ]);
        $signedIn->students()->attach($child->id, ['relationship' => 'Mother']);
        $this->signIn($signedIn, now()->subMinute());

        ParentContact::create([
            'name' => "Parent Idle {$tag}",
            'email' => "idle-{$tag}@example.test",
            'password' => 'secret-pass-1',
            'status' => 'active',
        ]);

        ParentContact::create([
            'name' => "Parent Closed {$tag}",
            'email' => "closed-{$tag}@example.test",
            'password' => 'secret-pass-1',
            'status' => 'inactive',
        ]);

        $parents = $this->fetch()['parents'];

        $active = $this->findByName($parents, "Parent Active {$tag}");
        $this->assertSame('online', $active['status']);
        $this->assertSame(["CHILD{$tag}, TEST"], $active['children']);

        $this->assertSame('never', $this->findByName($parents, "Parent Idle {$tag}")['status']);
        $this->assertNull(collect($parents['users'])->firstWhere('name', "Parent Closed {$tag}"));
    }

    public function test_response_carries_no_ip_addresses_or_tokens(): void
    {
        $tag = strtoupper(uniqid());
        $student = $this->student("Private{$tag}");
        $this->signIn($student, now());

        $row = $this->findByName($this->fetch()['students'], "PRIVATE{$tag}");

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'initials', 'status', 'last_seen_at', 'push'],
            array_keys($row),
        );
    }

    public function test_the_employee_active_users_card_leaves_out_student_and_parent_accounts(): void
    {
        Cache::forget('atlas.active_users');

        $employee = User::factory()->create(['email_verified_at' => now(), 'name' => 'Zed Employee '.uniqid()]);
        $student = User::factory()->create(['email_verified_at' => now(), 'name' => 'Zed Student '.uniqid()]);
        $parent = User::factory()->create(['email_verified_at' => now(), 'name' => 'Zed Parent '.uniqid()]);
        $student->roles()->attach(Role::firstOrCreate(['name' => 'Student']));
        $parent->roles()->attach(Role::firstOrCreate(['name' => 'Parent']));

        foreach ([$employee, $student, $parent] as $user) {
            DB::table('sessions')->insert([
                'id' => uniqid('sess', true),
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ]);
        }

        $names = collect(
            $this->actingAs($this->watchtowerUser())
                ->getJson(route('atlas.watchtower.active-users'))
                ->assertOk()
                ->json('users')
        )->pluck('name');

        $this->assertTrue($names->contains($employee->name));
        $this->assertFalse($names->contains($student->name));
        $this->assertFalse($names->contains($parent->name));
    }

    private function fetch(): array
    {
        Cache::forget('atlas.atlasgo_users');

        return $this->actingAs($this->watchtowerUser())
            ->getJson(route('atlas.watchtower.atlasgo-users'))
            ->assertOk()
            ->json();
    }

    private function findByName(array $group, string $name): array
    {
        $row = collect($group['users'])->first(fn ($u) => str_starts_with($u['name'], $name));
        $this->assertNotNull($row, "Row for {$name} was not returned");

        return $row;
    }

    private function student(string $firstname, string $status = 'Enrolled'): Student
    {
        $id = DB::table('students')->insertGetId([
            'firstname' => 'Test',
            'lastname' => $firstname,
            'status' => $status,
        ]);

        return Student::find($id);
    }

    /** Create a Sanctum token for the person and stamp its last use. */
    private function signIn($tokenable, $lastUsedAt): void
    {
        $token = $tokenable->createToken('AtlasGo Mobile App', ['mobile'])->accessToken;
        $token->forceFill(['last_used_at' => $lastUsedAt, 'created_at' => $lastUsedAt])->save();
    }

    private function watchtowerUser(): User
    {
        $role = Role::create(['name' => 'WatchTower Test '.uniqid()]);
        $permission = Permission::firstOrCreate(
            ['name' => 'atlas.watchtower.view'],
            ['module' => 'Atlas', 'description' => 'atlas.watchtower.view'],
        );
        $role->permissions()->attach($permission);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
