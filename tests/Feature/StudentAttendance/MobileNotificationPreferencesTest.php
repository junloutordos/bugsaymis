<?php

namespace Tests\Feature\StudentAttendance;

use App\Models\StudentAttendance\ParentContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class MobileNotificationPreferencesTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    public function test_a_parent_saves_their_notification_settings(): void
    {
        $parent = ParentContact::create(['name' => 'Sample Parent', 'email' => 'sample-parent@example.com', 'status' => 'active']);
        Sanctum::actingAs($parent, ['*']);

        $this->putJson(route('mobile.notification-preferences.update'), ['notify_push' => false, 'notify_email' => true])->assertOk();

        $this->assertFalse((bool) $parent->fresh()->notify_push);
    }

    public function test_a_student_gets_a_clear_refusal_instead_of_a_server_error(): void
    {
        $this->setUpHomeroom();
        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);
        Sanctum::actingAs($student, ['*']);

        $this->putJson(route('mobile.notification-preferences.update'), ['notify_push' => false, 'notify_email' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Notification settings are not available for student accounts.');
    }
}
