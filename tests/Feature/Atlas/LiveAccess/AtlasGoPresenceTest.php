<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\IctEquipmentDevice;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Atlas\LiveAccess\PresenceRecorder;
use App\Services\Atlas\LiveAccess\PresenceStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AtlasGoPresenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Route::middleware(['api', 'auth:sanctum'])->group(function () {
            Route::get('/api/_presence', fn () => response()->json(['ok' => true]))->name('mobile.presence-test');
        });
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access_collect'], ['value' => true, 'group' => 'atlas']);
    }

    private function student(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Aguilera', 'firstname' => 'Nico', 'middlename' => '', 'sex' => 'M', 'batch' => 2029,
            'pisaysystemID' => '13-2023-031', 'student_email' => 'naguilera2029@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);

        return Student::find($id);
    }

    private function parent(): ParentContact
    {
        return ParentContact::create(['name' => 'Maria Santos', 'email' => 'maria@example.com', 'password' => Hash::make('password123'), 'status' => 'active']);
    }

    private function call_(object $principal, array $abilities = ['mobile'], string $agent = 'okhttp/4.12.0'): void
    {
        $token = $principal->createToken('device', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/_presence', ['User-Agent' => $agent])->assertOk();
    }

    private function entries(): array
    {
        return array_values(app(PresenceStore::class)->since(0));
    }

    public function test_student_app_session_is_recorded_like_the_portal(): void
    {
        $this->call_($this->student());

        $entry = $this->entries()[0];
        $this->assertSame(['s:13-2023-031', null, 'student', 'atlasgo', 'phone', 'Android', 'AtlasGo'],
            [$entry['subject'], $entry['user_id'], $entry['audience'], $entry['app'], $entry['device'], $entry['os'], $entry['browser']]);
    }

    public function test_parent_app_session_is_recorded(): void
    {
        $parent = $this->parent();
        $this->call_($parent, agent: 'AtlasGo/15 CFNetwork/1568 Darwin/24.0.0');

        $entry = $this->entries()[0];
        $this->assertSame(['p:'.$parent->id, 'parent', 'iOS'], [$entry['subject'], $entry['audience'], $entry['os']]);
    }

    public function test_ict_agent_and_dyna_tokens_are_never_recorded(): void
    {
        $this->call_(User::factory()->create(['account_type' => 'employee', 'status' => 'active']), ['dyna']);
        $device = new IctEquipmentDevice;
        $device->forceFill(['id' => 1])->exists = true;
        $request = Request::create('/api/x');
        $request->setUserResolver(fn () => $device);
        $request->setRouteResolver(fn () => (new RoutingRoute('GET', '/api/x', []))->name('api.ict-agent.me'));
        app(PresenceRecorder::class)->recordApi($request, new Response('ok'));

        $this->assertSame([], $this->entries());
    }

    public function test_staff_token_request_is_not_double_counted_with_web(): void
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        app(PresenceStore::class)->put('web', ['subject' => 'u:'.$user->id, 'at' => now()->timestamp]);
        $this->call_($user);

        $this->assertSame(['u:'.$user->id, 'u:'.$user->id], array_column($this->entries(), 'subject'));
    }

    public function test_signing_out_of_the_app_removes_the_entry(): void
    {
        Route::middleware(['api', 'auth:sanctum'])->delete('/api/_presence/logout', fn () => response()->json(['ok' => true]))->name('mobile.presence-test.logout');
        $token = $this->student()->createToken('device', ['mobile'])->plainTextToken;
        $this->withToken($token)->getJson('/api/_presence')->assertOk();
        $this->assertCount(1, $this->entries());

        $this->withToken($token)->deleteJson('/api/_presence/logout')->assertOk();

        $this->assertSame([], $this->entries());
    }
}
