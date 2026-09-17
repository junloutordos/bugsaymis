<?php

namespace Tests\Feature\Guidance;

use App\Models\GuidanceConsultation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Adviser feedback loop for the Referral form: a persistent reference number
 * as the submission receipt, and a GCU acknowledge-receipt step that notifies
 * the referring adviser back. See CLAUDE.md-adjacent design discussion for
 * why "received" is tracked as its own timestamp instead of overloading the
 * free-text `status` column.
 */
class ReferralReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission): User
    {
        $perm = Permission::firstOrCreate(
            ['name' => $permission],
            ['module' => 'Guidance', 'description' => $permission],
        );
        $role = Role::create(['name' => 'Role_'.uniqid()]);
        $role->permissions()->attach($perm->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function makeStudent(): int
    {
        return DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F',
            'batch' => '2026', 'pisaysystemID' => 'P'.substr(uniqid(), -9),
        ]);
    }

    public function test_storing_a_referral_generates_a_unique_reference_number_returned_to_the_adviser(): void
    {
        $adviser = $this->userWithPermission('guidance.refer');
        $studentId = $this->makeStudent();

        $response = $this->actingAs($adviser)->postJson(route('guidance.referrals.store'), [
            'requestor_id' => $studentId,
            'referral_category' => ['Academic'],
            'behavior_spotted' => ['Tardiness'],
            'brief_description' => 'Repeated tardiness in first period.',
        ]);

        $response->assertOk();
        $referenceNo = $response->json('consultation.reference_no');

        $this->assertNotNull($referenceNo);
        $this->assertMatchesRegularExpression('/^REF-\d{4}-\d{2}-\d{3}$/', $referenceNo);
        $this->assertDatabaseHas('guidance_consultations', [
            'requestor_id' => $studentId,
            'reference_no' => $referenceNo,
        ]);
    }

    public function test_two_referrals_submitted_the_same_month_get_sequential_reference_numbers(): void
    {
        $adviser = $this->userWithPermission('guidance.refer');
        $studentId = $this->makeStudent();

        $payload = [
            'requestor_id' => $studentId,
            'referral_category' => ['Academic'],
            'behavior_spotted' => ['Tardiness'],
            'brief_description' => 'Repeated tardiness.',
        ];

        $first = $this->actingAs($adviser)->postJson(route('guidance.referrals.store'), $payload)
            ->json('consultation.reference_no');
        $second = $this->actingAs($adviser)->postJson(route('guidance.referrals.store'), $payload)
            ->json('consultation.reference_no');

        $this->assertNotEquals($first, $second);
        $this->assertSame(
            ((int) substr($first, -3)) + 1,
            (int) substr($second, -3)
        );
    }

    public function test_gcu_staff_can_acknowledge_receipt_of_a_referral_and_the_adviser_is_notified(): void
    {
        Notification::fake();
        Event::fake();

        $adviser = $this->userWithPermission('guidance.refer');
        $gcuStaff = $this->userWithPermission('guidance.manage');
        $studentId = $this->makeStudent();

        $consultation = GuidanceConsultation::create([
            'requestor_id' => $studentId,
            'referred_by' => (string) $adviser->id,
            'consultation_type' => 'referred',
            'referral_category' => 'Academic',
            'behavior_spotted' => 'Tardiness',
            'brief_description' => 'Repeated tardiness.',
            'concern' => 'Academic',
            'description' => 'Repeated tardiness.',
            'status' => 'pending',
            'reference_no' => 'REF-2026-09-001',
        ]);

        $response = $this->actingAs($gcuStaff)
            ->postJson(route('guidance.consultations.receive', $consultation->id));

        $response->assertOk();

        $consultation->refresh();
        $this->assertNotNull($consultation->received_at);
        $this->assertSame($gcuStaff->id, $consultation->received_by);

        Notification::assertSentTo(
            $adviser,
            \App\Notifications\RequestStatusNotification::class,
            fn ($notification) => $notification->referenceNo === 'REF-2026-09-001'
        );
    }

    public function test_acknowledging_receipt_twice_does_not_change_the_original_received_at(): void
    {
        $gcuStaff = $this->userWithPermission('guidance.manage');
        $studentId = $this->makeStudent();

        $consultation = GuidanceConsultation::create([
            'requestor_id' => $studentId,
            'referred_by' => '1',
            'consultation_type' => 'referred',
            'referral_category' => 'Academic',
            'behavior_spotted' => 'Tardiness',
            'brief_description' => 'Repeated tardiness.',
            'concern' => 'Academic',
            'description' => 'Repeated tardiness.',
            'status' => 'pending',
            'reference_no' => 'REF-2026-09-002',
        ]);

        $this->actingAs($gcuStaff)->postJson(route('guidance.consultations.receive', $consultation->id))->assertOk();
        $firstReceivedAt = $consultation->refresh()->received_at;

        $second = $this->actingAs($gcuStaff)->postJson(route('guidance.consultations.receive', $consultation->id));

        $second->assertStatus(422);
        $this->assertEquals($firstReceivedAt, $consultation->refresh()->received_at);
    }

    public function test_users_without_guidance_manage_permission_cannot_acknowledge_receipt(): void
    {
        $adviser = $this->userWithPermission('guidance.refer');
        $studentId = $this->makeStudent();

        $consultation = GuidanceConsultation::create([
            'requestor_id' => $studentId,
            'referred_by' => (string) $adviser->id,
            'consultation_type' => 'referred',
            'status' => 'pending',
            'reference_no' => 'REF-2026-09-003',
            'concern' => 'Academic',
        ]);

        $response = $this->actingAs($adviser)
            ->postJson(route('guidance.consultations.receive', $consultation->id));

        $response->assertForbidden();
    }

    public function test_my_referrals_lists_only_the_authenticated_advisers_own_referrals(): void
    {
        $adviser = $this->userWithPermission('guidance.refer');
        $otherAdviser = $this->userWithPermission('guidance.refer');
        $studentId = $this->makeStudent();

        $own = GuidanceConsultation::create([
            'requestor_id' => $studentId,
            'referred_by' => (string) $adviser->id,
            'consultation_type' => 'referred',
            'status' => 'pending',
            'reference_no' => 'REF-2026-09-010',
            'concern' => 'Academic',
        ]);

        GuidanceConsultation::create([
            'requestor_id' => $studentId,
            'referred_by' => (string) $otherAdviser->id,
            'consultation_type' => 'referred',
            'status' => 'pending',
            'reference_no' => 'REF-2026-09-011',
            'concern' => 'Academic',
        ]);

        $response = $this->actingAs($adviser)->get(route('guidance.my-referrals'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Guidance/MyReferrals')
            ->has('referrals', 1)
            ->where('referrals.0.id', $own->id)
            ->where('referrals.0.reference_no', 'REF-2026-09-010')
        );
    }

    public function test_users_without_guidance_refer_permission_cannot_view_my_referrals(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('guidance.my-referrals'));

        $response->assertForbidden();
    }
}
