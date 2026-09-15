<?php

namespace Tests\Feature\AMS;

use App\Models\AMS\Activity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AMS\ActivityFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ActivityFileUploadTest extends TestCase
{
    use RefreshDatabase;

    // A 1x1 transparent PNG, matches how the frontend sends FileReader.readAsDataURL() output.
    private const PNG_DATA_URI = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    public function test_special_order_upload_falls_back_to_local_disk_when_no_bucket_configured(): void
    {
        config(['filesystems.disks.s3.bucket' => null]);
        Storage::fake('local');

        $owner = $this->userWithPermission('activities.manage');

        $this->actingAs($owner)
            ->post(route('ams.activities.store'), $this->payload([
                'special_order' => self::PNG_DATA_URI,
            ]))
            ->assertRedirect(route('ams.activities.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $activity = Activity::where('title', 'New Activity')->firstOrFail();
        $this->assertNotNull($activity->special_order);
        $this->assertStringStartsWith('s3.', $activity->special_order);

        $service = app(ActivityFileService::class);
        $key = $service->decodeS3Key($activity->special_order);
        Storage::disk('local')->assertExists($key);
    }

    public function test_special_order_upload_uses_s3_disk_when_bucket_configured(): void
    {
        config(['filesystems.disks.s3.bucket' => 'crcmis-mis-storage']);
        Storage::fake('s3');

        $owner = $this->userWithPermission('activities.manage');

        $this->actingAs($owner)
            ->post(route('ams.activities.store'), $this->payload([
                'special_order' => self::PNG_DATA_URI,
            ]))
            ->assertRedirect(route('ams.activities.index'))
            ->assertSessionHasNoErrors();

        $activity = Activity::where('title', 'New Activity')->firstOrFail();
        $service  = app(ActivityFileService::class);
        $key      = $service->decodeS3Key($activity->special_order);
        Storage::disk('s3')->assertExists($key);
    }

    public function test_upload_failure_surfaces_field_error_and_does_not_create_activity(): void
    {
        config(['filesystems.disks.s3.bucket' => null]);

        // Simulate a disk that can never persist anything (write always silently fails,
        // matching the s3 disk's throw=>false behavior when AWS creds are missing/invalid).
        Storage::fake('local');
        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn(new class {
                public function put($path, $contents) { return false; }
                public function exists($path) { return false; }
                public function get($path) { return null; }
                public function delete($path) { return true; }
            });

        $owner = $this->userWithPermission('activities.manage');

        $this->actingAs($owner)
            ->post(route('ams.activities.store'), $this->payload([
                'special_order' => self::PNG_DATA_URI,
            ]))
            ->assertSessionHasErrors('special_order');

        $this->assertDatabaseCount('ams_activities', 0);
    }

    public function test_upload_failure_on_update_leaves_existing_file_and_activity_untouched(): void
    {
        config(['filesystems.disks.s3.bucket' => null]);
        Storage::fake('local');

        $owner = $this->userWithPermission('activities.manage');
        $activity = Activity::create([
            'user_id' => $owner->id,
            'title' => 'Original Activity',
            'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => '2026-08-10',
            'end_date' => '2026-08-10',
            'special_order' => 's3.existing-key',
        ]);

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn(new class {
                public function put($path, $contents) { return false; }
                public function exists($path) { return false; }
                public function get($path) { return null; }
                public function delete($path) { return true; }
            });

        $this->actingAs($owner)
            ->post(route('ams.activities.update', $activity), $this->payload([
                'title' => 'Attempted Update',
                'special_order' => self::PNG_DATA_URI,
            ]))
            ->assertSessionHasErrors('special_order');

        $activity->refresh();
        $this->assertSame('Original Activity', $activity->title);
        $this->assertSame('s3.existing-key', $activity->special_order);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'New Activity',
            'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => '2026-08-10',
            'start_time' => '08:00',
            'end_date' => '2026-08-10',
            'end_time' => '17:00',
            'total_hours' => '8 hours',
            'venue' => 'Training Hall',
            'resource_person' => 'Facilitator',
            'what_to_bring' => 'Laptop',
            'meal_plans' => [],
            'banner' => null,
            'special_order' => null,
            'activity_report' => null,
            'official_documentation' => null,
        ], $overrides);
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Activities', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'AMS Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}
