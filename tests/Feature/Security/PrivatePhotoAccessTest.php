<?php

namespace Tests\Feature\Security;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The photo proxy routes take the storage key from the URL, so each one must
 * serve only its own folder, and only to the owner or that module's monitors.
 */
class PrivatePhotoAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    /** @param list<string> $permissions */
    private function user(array $permissions, ?string $role = null, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $own = Role::create(['name' => 'PhotoTester_'.uniqid()]);
        foreach ($permissions as $name) {
            $own->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'Test', 'description' => $name])->id);
        }
        $user->roles()->attach($own->id);
        if ($role) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);
        }

        return $user->fresh();
    }

    private function storePhoto(string $key): string
    {
        Storage::disk('s3')->put($key, 'bytes');

        return 's3.'.rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }

    private function wfhStaff(array $attributes = []): User
    {
        return $this->user(['wfh.view'], null, $attributes);
    }

    public function test_wfh_photo_opens_for_its_owner_but_not_for_a_colleague(): void
    {
        $owner = $this->wfhStaff();
        $id = $this->storePhoto("WFH/{$owner->id}/2026-12-01/time_in.jpg");

        $this->actingAs($owner)->get("/hr/wfh/photo/{$id}")->assertOk();
        $this->actingAs($this->wfhStaff())->get("/hr/wfh/photo/{$id}")->assertForbidden();
    }

    public function test_wfh_route_never_serves_files_outside_the_wfh_folder(): void
    {
        $admin = $this->user(['wfh.view'], 'Administrator');

        foreach (['ALP/12/minutes.pdf', "face_enrollments/{$admin->id}/1.jpg", 'WFH/../ALP/12/minutes.pdf'] as $key) {
            Storage::disk('s3')->put('ALP/12/minutes.pdf', 'bytes');
            $id = 's3.'.rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
            $this->actingAs($admin)->get("/hr/wfh/photo/{$id}")->assertNotFound();
        }
    }

    public function test_wfh_photo_opens_for_the_people_who_already_monitor_that_employee(): void
    {
        $divisionId = Division::create(['division_name' => 'CID', 'status' => 'active'])->id;
        $otherId = Division::create(['division_name' => 'FAD', 'status' => 'active'])->id;
        $owner = $this->wfhStaff(['division_id' => $divisionId]);
        $id = $this->storePhoto("WFH/{$owner->id}/2026-12-01/time_in.jpg");

        $hr = $this->user(['wfh.view', 'wfh.monitor'], 'HR');
        $chief = $this->user(['wfh.view', 'wfh.monitor'], 'DivisionChief', ['division_id' => $divisionId]);
        $otherChief = $this->user(['wfh.view', 'wfh.monitor'], 'DivisionChief', ['division_id' => $otherId]);

        $this->actingAs($hr)->get("/hr/wfh/photo/{$id}")->assertOk();
        $this->actingAs($chief)->get("/hr/wfh/photo/{$id}")->assertOk();
        $this->actingAs($otherChief)->get("/hr/wfh/photo/{$id}")->assertForbidden();
    }

    public function test_old_drive_photos_are_limited_to_recorded_wfh_files(): void
    {
        $owner = $this->wfhStaff();
        WFHAttendance::create(['user_id' => $owner->id, 'date' => '2026-05-01', 'time_in_photo_file_id' => 'drivePhotoId_123456']);
        $this->mock(GoogleDriveService::class, fn ($m) => $m->shouldReceive('download')
            ->andReturn(['content' => 'bytes', 'mimeType' => 'image/jpeg']));

        $this->actingAs($owner)->get('/hr/wfh/photo/drivePhotoId_123456')->assertOk();
        $this->actingAs($this->wfhStaff())->get('/hr/wfh/photo/drivePhotoId_123456')->assertForbidden();
        // Any other Drive file, such as a database backup, is not a WFH photo.
        $this->actingAs($this->user(['wfh.view'], 'Administrator'))->get('/hr/wfh/photo/someBackupFileId_999')->assertNotFound();
    }

    public function test_online_punch_photo_is_limited_to_owner_and_monitors(): void
    {
        $owner = $this->user(['hr.online-punch.record']);
        $id = $this->storePhoto("online_punches/{$owner->id}/2026-12-01/time_in_frame0.jpg");
        $outside = $this->storePhoto('ALP/12/minutes.pdf');

        $this->actingAs($owner)->get("/hr/online-punch/photo/{$id}")->assertOk();
        $this->actingAs($this->user(['hr.online-punch.record']))->get("/hr/online-punch/photo/{$id}")->assertForbidden();
        $this->actingAs($this->user(['hr.online-punch.record', 'hr.online-punch.monitor'], 'HR'))->get("/hr/online-punch/photo/{$id}")->assertOk();
        $this->actingAs($owner)->get("/hr/online-punch/photo/{$outside}")->assertNotFound();
    }

    public function test_face_photo_is_limited_to_owner_and_enrollment_managers(): void
    {
        $owner = $this->user([]);
        $id = $this->storePhoto("face_enrollments/{$owner->id}/1.jpg");
        $outside = $this->storePhoto('ALP/12/minutes.pdf');

        $this->actingAs($owner)->get("/hr/face-enrollment/photo/{$id}")->assertOk();
        $this->actingAs($this->user([]))->get("/hr/face-enrollment/photo/{$id}")->assertForbidden();
        $this->actingAs($this->user(['hr.face-enrollment.manage']))->get("/hr/face-enrollment/photo/{$id}")->assertOk();
        $this->actingAs($owner)->get("/hr/face-enrollment/photo/{$outside}")->assertNotFound();
    }
}
